<?php

declare(strict_types=1);

namespace CraftCms\Cms\Canary;

use Composer\InstalledVersions;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Console\SchedulerHeartbeat;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Support\Composer;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\PHP;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\View\CompiledViews;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

use function Illuminate\Filesystem\join_paths;
use function Illuminate\Support\artisan_binary;

/**
 * Updates Craft CMS Canary to its newest build, for the scheduler and the control panel.
 *
 * Canary isn't tagged. Sites install its build branch, such as `dev-6.x-canary`, and a build is newer whenever
 * Packagist lists a different commit for that branch than the installed one.
 *
 * The scheduler and the control panel check every five minutes, but only install a build on their own once an hour,
 * so a busy day's builds don't keep the site in maintenance mode. Someone can install one from About Craft at any time.
 *
 * Every trigger shares one cache lock, so only one update runs at a time. Setting the `CRAFT_CANARY_AUTO_UPDATES`
 * environment variable to `false` turns auto-updates off. It isn't a config setting, because `craftcms/cms` would
 * reject a config file that sets it after a site switches back.
 *
 * @internal
 *
 * @since 6.0.0
 */
class AutoUpdater
{
    public const string PACKAGIST_URL = 'https://repo.packagist.org/p2/craftcms/cms~dev.json';

    /**
     * Where a build's `Cms.php` is read from, for its Canary version.
     */
    public const string SOURCE_URL = 'https://raw.githubusercontent.com/craftcms/cms/%s/src/Cms.php';

    private const string PACKAGE = 'craftcms/cms';

    private const string ADAPTER_PACKAGE = 'craftcms/yii2-adapter';

    private const string LOCK_KEY = 'craft.canary.update';

    private const string LATEST_KEY = 'craft.canary.latest';

    private const string CHECKED_KEY = 'craft.canary.checked';

    private const string CHECK_FAILED_KEY = 'craft.canary.checkFailed';

    private const string FAILED_KEY = 'craft.canary.failed';

    private const string LAST_UPDATE_KEY = 'craft.canary.lastUpdate';

    private const string BACKUPS_KEY = 'craft.canary.backups';

    private const string LAST_INSTALL_KEY = 'craft.canary.lastInstall';

    private const string PACKAGIST_KEY = 'craft.canary.packagist';

    private const string VERSION_KEY_PREFIX = 'craft.canary.version.';

    private const string UPDATING_KEY = 'craft.canary.updating';

    private const string LATEST_BUILD_KEY = 'craft.canary.latestBuild';

    /**
     * How long Packagist's newest build is cached, so triggers that check at once share one request. The
     * scheduler and the control panel each check every five minutes.
     */
    private const int CACHE_SECONDS = 60;

    /**
     * How long after an install starts before another can start on its own.
     */
    public const int AUTO_UPDATE_SECONDS = 3600;

    /**
     * How long Composer and migrations get, together, before the update stops them and rolls back. It's well short of
     * the lock, so a rollback finishes while the lock is still held.
     */
    private const int UPDATE_SECONDS = 7200;

    /**
     * How long the update lock lasts: the update, and an hour for the backup and a rollback.
     */
    private const int LOCK_SECONDS = 10800;

    /**
     * How many auto-update database backups are kept.
     */
    private const int KEEP_BACKUPS = 3;

    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly Composer $composer,
        private readonly Backups $backups,
        private readonly Maintenance $maintenance,
        private readonly SchedulerHeartbeat $schedulerHeartbeat,
    ) {}

    /**
     * Whether this install updates itself: `CRAFT_CANARY_AUTO_UPDATES` isn't `false`, admin changes and updates are
     * allowed, and Canary was installed by Composer from a Canary build branch.
     *
     * It doesn't check for Composer, which takes a process, so the control panel can call it on every page.
     * {@see update()} checks for it.
     */
    public function isEnabled(): bool
    {
        if (
            Env::parseBoolean(Env::get('CRAFT_CANARY_AUTO_UPDATES')) === false
            || ! $this->generalConfig->allowAdminChanges
            || ! $this->generalConfig->allowUpdates
            || ! Cms::isInstalled()
        ) {
            return false;
        }

        return $this->installedBuild() !== null;
    }

    /**
     * The Canary version of the newest build, if it isn't installed and hasn't failed to install.
     *
     * @param  bool  $refresh  Whether to ask Packagist again, rather than use its cached answer, as when someone checks
     *                         for updates
     */
    public function availableUpdate(bool $refresh = false): ?string
    {
        return $this->availableBuild($refresh)['version'] ?? null;
    }

    /**
     * Updates to the newest Canary build, unless Composer isn't available, another update is running, or there's
     * nothing to install.
     *
     * @param  bool  $automatic  Whether no one asked for it, so it waits until an hour after the last install started
     * @return string|null The version it updated to
     *
     * @throws Throwable if the update fails. Composer files and the database are restored first.
     */
    public function update(bool $automatic = false): ?string
    {
        if ($automatic && ! $this->canAutoUpdate()) {
            return null;
        }

        // Not a failure of the build, so it isn't recorded as one
        if ($reason = $this->composer->getUnavailableReason()) {
            Log::warning("Couldn’t update Craft CMS Canary: $reason", [__METHOD__]);

            return null;
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            // Another trigger can finish an install between the first check and getting the lock
            if ($automatic && ! $this->canAutoUpdate()) {
                return null;
            }

            $build = $this->availableBuild();

            if ($build === null) {
                return null;
            }

            return $this->install($build);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether an hour has passed since the last install started, so the scheduler or a tab can install a build.
     */
    public function canAutoUpdate(): bool
    {
        $lastInstall = Cache::get(self::LAST_INSTALL_KEY);

        return $lastInstall === null || now()->getTimestamp() - $lastInstall >= self::AUTO_UPDATE_SECONDS;
    }

    /**
     * What the control panel shows about updates: the version being installed, the last update, a build that failed
     * to install unless another build has been installed since, the newest build the last check found, the installed
     * commit, and whether a page should check for updates itself, which it only does while the scheduler isn't
     * running.
     *
     * @return array{
     *     updating: string|null,
     *     lastUpdate: array{from: string, to: string, reference: string, time: float}|null,
     *     failed: array{version: string, reference: string, error: string, time: float, recovered?: bool}|null,
     *     checkedAt: float|null,
     *     checkFailed: bool,
     *     available: string|null,
     *     reference: string|null,
     *     poll: bool,
     * }
     */
    public function status(): array
    {
        $installed = $this->installedBuild();
        $failed = Cache::get(self::FAILED_KEY);
        $latest = Cache::get(self::LATEST_BUILD_KEY);

        return [
            'updating' => Cache::get(self::UPDATING_KEY),
            'lastUpdate' => Cache::get(self::LAST_UPDATE_KEY),
            'failed' => $failed !== null && (
                // Shown until the failed build is replaced, or, when it couldn't roll back, until the site is back up
                $failed['reference'] !== ($installed['reference'] ?? null)
                || (! ($failed['recovered'] ?? true) && $this->maintenance->isEnabled())
            ) ? $failed : null,
            'checkedAt' => $this->checkedAt(),
            'checkFailed' => $this->checkFailed(),
            'available' => $installed !== null && ($latest['branch'] ?? null) === $installed['branch']
                ? $this->newerThan($installed, $latest)['version'] ?? null
                : null,
            'reference' => $installed['reference'] ?? null,
            'poll' => ! $this->schedulerHeartbeat->isRunning(),
        ];
    }

    /**
     * The control panel's page data for an admin, while auto-updates are on.
     *
     * @return array{updating: string|null, lastUpdate: array{from: string, to: string, reference: string, time: float}|null, failed: array{version: string, reference: string, error: string, time: float, recovered?: bool}|null, checkedAt: float|null, checkFailed: bool, available: string|null, reference: string|null, poll: bool}|null
     */
    public function pageData(): ?array
    {
        return $this->isEnabled() ? $this->status() : null;
    }

    /**
     * @param  array{branch: string, reference: string, version: string}  $build
     * @return string The version Composer installed, which can be newer than `$build`
     */
    private function install(array $build): string
    {
        $from = Cms::CANARY_VERSION;
        $startedAt = now()->getTimestamp();
        $deadline = $startedAt + self::UPDATE_SECONDS;
        // What Composer installed, which can be a newer build than the check found
        $installed = $build;
        $composerChanged = false;
        $migrating = false;

        Cache::put(self::UPDATING_KEY, $build['version'], self::LOCK_SECONDS);
        Cache::forever(self::LAST_INSTALL_KEY, $startedAt);
        // Before the backup, so changes saved while it's taken can't be lost to a restore. Admins and requests already
        // under way can still write, which Craft's own updater allows too.
        $this->maintenance->startUpdate();

        try {
            $backup = $this->generalConfig->backups->shouldBackUpOnUpdate() ? $this->backup() : null;
            // A restore only replaces the tables in the backup, and migrations can write project config YAML, so a
            // rollback needs both as they were
            $tables = $this->tableNames();
            $this->snapshotProjectConfig();
        } catch (Throwable $e) {
            // Not a failure of the build, so it isn't recorded as one
            $this->finish();

            throw $e;
        }

        try {
            $composerChanged = true;
            $this->composer->install($this->requirements($build['branch']), function () use ($deadline): void {
                if (now()->getTimestamp() >= $deadline) {
                    throw new RuntimeException('Composer didn’t finish in time.');
                }
            });
            $installed = $this->resolvedBuild($build);
            $migrating = true;
            $this->migrate($deadline);
        } catch (Throwable $e) {
            Log::error("Couldn’t update Craft CMS Canary to {$installed['version']}: {$e->getMessage()}", [__METHOD__]);

            // Until migrations run, the database is as it was. Restoring it would only log everyone out, as backups leave
            // out the sessions table.
            $recoveryError = $this->recover($migrating, $backup, $tables, $composerChanged);

            if ($recoveryError !== null) {
                $e = new RuntimeException(sprintf(
                    'Couldn’t update Craft CMS Canary to %s: %s It couldn’t roll back either: %s The site stays in maintenance mode until the update is finished with `php artisan craft:up` or the backup is restored, and `php artisan up` is run.',
                    $installed['version'],
                    rtrim($e->getMessage(), '.').'.',
                    rtrim($recoveryError->getMessage(), '.').'.',
                ), previous: $e);
                Log::error($e->getMessage(), [__METHOD__]);
                // So a later update's cleanup can't bring the inconsistent site back up
                $this->maintenance->set(true, $this->maintenance->retryDuration());
            }

            // After the restore, which replaces the cache table's rows when the cache is in the database
            Cache::forever(self::LAST_INSTALL_KEY, $startedAt);
            Cache::forever(self::FAILED_KEY, [
                'version' => $installed['version'],
                'reference' => $installed['reference'],
                'error' => $e->getMessage(),
                'time' => microtime(true),
                // Without a rollback, the failed build stays installed, so it can't be told apart by its commit
                'recovered' => $recoveryError === null,
            ]);
            $this->finish();

            throw $e;
        }

        $this->finish();
        Cache::forever(self::LAST_UPDATE_KEY, [
            'from' => $from,
            'to' => $installed['version'],
            'reference' => $installed['reference'],
            'time' => microtime(true),
        ]);
        Cache::forget(self::LATEST_KEY);
        Cache::forget(self::FAILED_KEY);

        // Composer installs files with their commit's mtime, so compiled views can be newer than their updated sources
        try {
            CompiledViews::clear();
        } catch (Throwable $e) {
            report($e);
        }

        return $installed['version'];
    }

    private function finish(): void
    {
        $this->maintenance->finishUpdate();
        Cache::forget(self::UPDATING_KEY);
    }

    /**
     * The build Composer installed, read from the project's `installed.json`, since this process still has the old
     * package list. It's the checked build, unless a newer one was published before Composer resolved the branch.
     *
     * @param  array{branch: string, reference: string, version: string}  $build
     * @return array{branch: string, reference: string, version: string}
     */
    private function resolvedBuild(array $build): array
    {
        try {
            $installed = Json::decodeFromFile(join_paths(
                dirname($this->composer->getJsonPath()),
                $this->composer->getConfig()['config']['vendor-dir'] ?? 'vendor',
                'composer',
                'installed.json',
            ));
        } catch (Throwable $e) {
            report($e);

            return $build;
        }

        foreach ($installed['packages'] ?? $installed as $package) {
            if (($package['name'] ?? null) === self::PACKAGE) {
                $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;

                return is_string($reference) && $reference !== $build['reference']
                    ? [...$build, 'reference' => $reference, 'version' => $this->canaryVersionAt($reference)]
                    : $build;
            }
        }

        return $build;
    }

    /**
     * The Canary packages the project requires, with their current constraints, for `composer update` to move to the
     * branch's newest commit. The adapter follows its own Canary branch, when the project requires it.
     *
     * @return array<string, string>
     */
    private function requirements(string $branch): array
    {
        $require = $this->composer->getConfig()['require'] ?? [];
        $requirements = [self::PACKAGE => $require[self::PACKAGE] ?? $branch];

        if (isset($require[self::ADAPTER_PACKAGE])) {
            $requirements[self::ADAPTER_PACKAGE] = $require[self::ADAPTER_PACKAGE];
        }

        return $requirements;
    }

    /**
     * Runs pending migrations in a fresh process, so they run against the newly installed code.
     */
    private function migrate(int $deadline): void
    {
        Process::timeout(max(60, $deadline - now()->getTimestamp()))->run([
            PHP::executable() ?? 'php',
            base_path(artisan_binary()),
            'craft:migrate:all',
            '--force',
            '--no-backup',
            '--no-content',
            '--no-interaction',
        ])->throw();
    }

    /**
     * Backs up the database, keeping only the newest few auto-update backups.
     */
    private function backup(): string
    {
        $file = $this->backups->backup();

        $files = [...Cache::get(self::BACKUPS_KEY, []), $file];

        foreach (array_slice($files, 0, -self::KEEP_BACKUPS) as $oldFile) {
            File::delete($oldFile);
        }

        Cache::forever(self::BACKUPS_KEY, array_slice($files, -self::KEEP_BACKUPS));

        return $file;
    }

    /**
     * Rolls back a failed update: the database first, if migrations started, then the Composer files, which only go
     * back once the database matches them.
     *
     * @return Throwable|null Why it couldn't roll back
     */
    /**
     * @param  list<string>  $tables  The tables that existed before the update
     */
    private function recover(bool $migrating, ?string $backup, array $tables, bool $composerChanged): ?Throwable
    {
        if ($migrating) {
            if ($backup === null) {
                return new RuntimeException('Backups on update are turned off, so there’s no backup to restore.');
            }

            try {
                // First, as PostgreSQL can't drop a backed-up table that a new one references
                $this->dropTablesExcept($tables);
                // In the format it was backed up in, such as PostgreSQL's custom format
                $this->backups->restore($backup, restoreFormat: $this->generalConfig->backups->commandFormat);
                $this->restoreProjectConfig();
            } catch (Throwable $e) {
                report($e);

                return $e;
            }
        }

        if ($composerChanged) {
            try {
                $this->revertComposerChanges();
            } catch (Throwable $e) {
                report($e);

                return $e;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $schemas = Schema::getCurrentSchemaListing() ?: Schema::getCurrentSchemaName();

        return array_values(array_column(Schema::getTables($schemas), 'name'));
    }

    /**
     * Drops the tables a failed update created, which restoring the backup would leave behind.
     *
     * @param  list<string>  $keep
     */
    private function dropTablesExcept(array $keep): void
    {
        $new = array_diff($this->tableNames(), $keep);

        if ($new === []) {
            return;
        }

        Schema::withoutForeignKeyConstraints(function () use ($new): void {
            foreach ($new as $table) {
                DB::statement(sprintf(
                    'DROP TABLE IF EXISTS %s%s',
                    DB::getQueryGrammar()->wrap($table),
                    DB::connection()->getDriverName() === 'pgsql' ? ' CASCADE' : '',
                ));
            }
        });
    }

    /**
     * Copies the project config folder, including any YAML changes that were pending before the update.
     */
    private function snapshotProjectConfig(): void
    {
        $snapshot = $this->projectConfigSnapshotPath();
        File::deleteDirectory($snapshot);

        if (is_dir($source = Path::projectConfig(create: false)) && ! File::copyDirectory($source, $snapshot)) {
            throw new RuntimeException("Couldn’t copy the project config files in $source.");
        }
    }

    private function restoreProjectConfig(): void
    {
        $snapshot = $this->projectConfigSnapshotPath();
        $target = Path::projectConfig(create: false);

        File::deleteDirectory($target);

        if (is_dir($snapshot) && ! File::copyDirectory($snapshot, $target)) {
            throw new RuntimeException("Couldn’t restore the project config files in $target.");
        }
    }

    private function projectConfigSnapshotPath(): string
    {
        return Path::storage('runtime/canary-project-config', create: false);
    }

    /**
     * Puts back the `composer.json` and `composer.lock` that {@see Composer::install()} backed up, and installs them.
     */
    protected function revertComposerChanges(): void
    {
        $backupsDir = Path::composerBackups();
        $jsonBackup = join_paths($backupsDir, 'composer.json');
        $lockBackup = join_paths($backupsDir, 'composer.lock');

        if (! is_file($jsonBackup) || ! is_file($lockBackup)) {
            throw new RuntimeException("No composer.json and composer.lock backups exist in $backupsDir.");
        }

        $lockContents = File::get($lockBackup);

        // The composer.lock backup could be just a placeholder
        if (! array_key_exists('packages', Json::decode($lockContents))) {
            throw new RuntimeException('No composer.lock file existed before the update.');
        }

        File::put($this->composer->getJsonPath(), File::get($jsonBackup));
        File::put($this->composer->getLockPath(), $lockContents);
        $this->composer->install();
    }

    /**
     * The newest build of the installed branch, unless it's installed or failed to install.
     *
     * @return array{branch: string, reference: string, version: string}|null
     */
    private function availableBuild(bool $refresh = false): ?array
    {
        $installed = $this->installedBuild();

        if ($installed === null) {
            return null;
        }

        if ($refresh) {
            Cache::forget(self::LATEST_KEY);
        }

        return $this->newerThan($installed, $this->latestBuild($installed['branch']));
    }

    /**
     * A build, unless it's the installed one or failed to install.
     *
     * @param  array{branch: string, reference: string}  $installed
     * @param  array{reference: string, version: string}|null  $latest
     * @return array{branch: string, reference: string, version: string}|null
     */
    private function newerThan(array $installed, ?array $latest): ?array
    {
        if (
            $latest === null
            || $latest['reference'] === $installed['reference']
            || $latest['reference'] === (Cache::get(self::FAILED_KEY)['reference'] ?? null)
        ) {
            return null;
        }

        return ['branch' => $installed['branch'], 'reference' => $latest['reference'], 'version' => $latest['version']];
    }

    /**
     * The newest build of a Canary branch on Packagist, cached so every trigger shares one request.
     *
     * Packagist answers a request with `If-Modified-Since` with an empty `304 Not Modified` while no branch or release
     * has changed, so it only sends the whole file after a push.
     *
     * @return array{reference: string, version: string}|null
     */
    private function latestBuild(string $branch): ?array
    {
        return Cache::remember(self::LATEST_KEY, self::CACHE_SECONDS, function () use ($branch): ?array {
            $previous = Cache::get(self::PACKAGIST_KEY);

            if (($previous['branch'] ?? null) !== $branch) {
                $previous = null;
            }

            try {
                $response = Http::timeout(10)
                    ->withHeaders($previous !== null ? ['If-Modified-Since' => $previous['lastModified']] : [])
                    ->get(self::PACKAGIST_URL)
                    ->throw();

                if ($previous !== null && $response->status() === 304) {
                    $reference = $previous['reference'];
                } else {
                    $reference = $this->packagistReference($response->json('packages.'.self::PACKAGE, []), $branch);
                    $lastModified = $response->header('Last-Modified');

                    if ($lastModified !== '') {
                        Cache::forever(self::PACKAGIST_KEY, [
                            'branch' => $branch,
                            'lastModified' => $lastModified,
                            'reference' => $reference,
                        ]);
                    }
                }
            } catch (Throwable $e) {
                Log::warning("Couldn’t check Packagist for Craft CMS Canary updates: {$e->getMessage()}", [__METHOD__]);
                Cache::forever(self::CHECK_FAILED_KEY, true);

                return null;
            }

            Cache::forever(self::CHECKED_KEY, microtime(true));
            Cache::forget(self::CHECK_FAILED_KEY);

            $latest = $reference !== null
                ? ['reference' => $reference, 'version' => $this->canaryVersionAt($reference)]
                : null;

            // For pages to show, without checking again
            Cache::forever(self::LATEST_BUILD_KEY, $latest !== null ? ['branch' => $branch, ...$latest] : null);

            return $latest;
        });
    }

    /**
     * Finds a branch's commit in Packagist's minified metadata, where each entry lists only the keys that differ from
     * the entry before it, and `__unset` removes one.
     *
     * @param  array<array-key, mixed>  $versions
     */
    private function packagistReference(array $versions, string $branch): ?string
    {
        $expanded = [];

        foreach ($versions as $version) {
            if (! is_array($version)) {
                continue;
            }

            foreach ($version as $key => $value) {
                if ($value === '__unset') {
                    unset($expanded[$key]);
                } else {
                    $expanded[$key] = $value;
                }
            }

            if (($expanded['version'] ?? null) === $branch) {
                $reference = $expanded['source']['reference'] ?? $expanded['dist']['reference'] ?? null;

                return is_string($reference) && $reference !== '' ? $reference : null;
            }
        }

        return null;
    }

    /**
     * The Canary version a build sets in its `Cms.php`, or its short commit hash if GitHub doesn't say. A build's
     * version never changes, so it's cached for a day once GitHub says it.
     */
    private function canaryVersionAt(string $reference): string
    {
        $key = self::VERSION_KEY_PREFIX.$reference;

        if (is_string($version = Cache::get($key))) {
            return $version;
        }

        try {
            $source = Http::timeout(10)->get(sprintf(self::SOURCE_URL, $reference))->throw()->body();

            if (preg_match("/const string CANARY_VERSION = '([^']+)'/", $source, $match)) {
                Cache::put($key, $match[1], 86400);

                return $match[1];
            }
        } catch (Throwable $e) {
            Log::warning("Couldn’t read the Craft CMS Canary version of $reference: {$e->getMessage()}", [__METHOD__]);
        }

        return substr($reference, 0, 7);
    }

    /**
     * When Packagist last answered a check for a newer build, as a Unix timestamp.
     */
    public function checkedAt(): ?float
    {
        return Cache::get(self::CHECKED_KEY);
    }

    /**
     * Whether Packagist didn't answer the last check, so there's no telling whether a newer build is out.
     */
    public function checkFailed(): bool
    {
        return Cache::get(self::CHECK_FAILED_KEY, false);
    }

    /**
     * The Canary branch Composer installed Craft from, such as `dev-6.x-canary`, and its commit. A checkout of Craft
     * itself, such as its workbench, isn't an installed build, even when its root version names a Canary branch, as
     * there's no project for Composer to update.
     *
     * @return array{branch: string, reference: string}|null
     */
    protected function installedBuild(): ?array
    {
        try {
            if (InstalledVersions::getRootPackage()['name'] === self::PACKAGE) {
                return null;
            }

            $branch = InstalledVersions::getPrettyVersion(self::PACKAGE);
            $reference = InstalledVersions::getReference(self::PACKAGE);
        } catch (Throwable) {
            return null;
        }

        if ($branch === null || ! preg_match('/^dev-\d+\.x-canary$/', $branch) || ! $reference) {
            return null;
        }

        return ['branch' => $branch, 'reference' => $reference];
    }
}
