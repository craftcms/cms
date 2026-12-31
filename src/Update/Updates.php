<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Exceptions\MigrateException;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\License\License;
use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Support\Api;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Update\Data\Updates as UpdatesData;
use CraftCms\Cms\View\CompiledViews;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
class Updates
{
    private ?UpdatesData $updates = null;

    /** @see isCraftUpdatePending() */
    private ?bool $isCraftUpdatePending = null;

    private ?string $craftMigrationsHash = null;

    public function __construct(
        private readonly Api $api,
        private readonly Migrator $migrator,
        private readonly Plugins $plugins,
        private readonly ProjectConfig $projectConfig,
    ) {}

    public function isUpdateInfoCached(): bool
    {
        return isset($this->updates) || Cache::has(self::class);
    }

    /**
     * @param  bool  $check  Whether to check for updates if they aren't cached already
     */
    public function totalAvailableUpdates(bool $check = false): int
    {
        if (! $check && ! $this->isUpdateInfoCached()) {
            return 0;
        }

        return $this->getUpdates()->getTotal();
    }

    /**
     * Returns whether a critical update is available.
     *
     * @param  bool  $check  Whether to check for updates if they aren't cached already
     */
    public function isCriticalUpdateAvailable(bool $check = false): bool
    {
        if (! $check && ! $this->isUpdateInfoCached()) {
            return false;
        }

        return $this->getUpdates()->hasCritical();
    }

    public function getUpdates(bool $refresh = false): UpdatesData
    {
        if (! $refresh) {
            if (isset($this->updates)) {
                return $this->updates;
            }

            if ($cached = Cache::get(self::class)) {
                return $this->updates = $cached;
            }
        }

        try {
            $updatesData = UpdatesData::fromArray($this->api->getUpdates(), now());
        } catch (Throwable $e) {
            Log::warning("Couldn't get updates: {$e->getMessage()}", [__METHOD__]);

            $updatesData = new UpdatesData;
        }

        return $this->cacheUpdates($updatesData);
    }

    public function cacheUpdates(UpdatesData $updatesData): UpdatesData
    {
        // Instantiate the Updates model first so we don't chance caching bad data
        // Cache for 5 minutes or 24 hours depending on whether we actually have results
        $cacheDuration = $updatesData->getTotal() > 0 ? now()->addDay() : now()->addMinutes(5);

        Cache::put(self::class, $updatesData, $cacheDuration);

        return $this->updates = $updatesData;
    }

    /**
     * Returns whether there are any pending migrations.
     *
     * @param  bool  $includeContent  Whether pending content migrations should be considered
     */
    public function areMigrationsPending(bool $includeContent = false): bool
    {
        if ($this->isCraftUpdatePending()) {
            return true;
        }

        if (array_any(
            $this->plugins->getAllPlugins(),
            $this->plugins->isPluginUpdatePending(...)
        )) {
            return true;
        }

        if (app(Experiments::class)->withPendingMigrations() !== []) {
            return true;
        }

        return $includeContent && ! empty($this->migrator->track('content')->getPendingMigrations());
    }

    /**
     * Returns a list of things with migrations to run.
     *
     * Craft CMS will be represented as "craft", plugins will be represented by their handles, and content will be represented as "content".
     *
     * @param  bool  $includeContent  Whether pending content migrations should be considered
     * @return string[]
     *
     * @see runMigrations()
     */
    public function pendingMigrationHandles(bool $includeContent = false): array
    {
        $handles = [];

        if ($this->isCraftUpdatePending()) {
            $handles[] = 'craft';
        }

        foreach ($this->plugins->getAllPlugins() as $plugin) {
            if ($this->plugins->isPluginUpdatePending($plugin)) {
                $handles[] = $plugin->handle;
            }
        }

        foreach (app(Experiments::class)->withPendingMigrations() as $experiment) {
            $handles[] = $experiment->track();
        }

        if ($includeContent && ! empty($this->migrator->track('content')->getPendingMigrations())) {
            $handles[] = 'content';
        }

        return $handles;
    }

    /**
     * Runs the pending migrations for the given list of handles.
     *
     * @param  string[]  $handles  The list of handles to run migrations for
     *
     * @see getPendingMigrationHandles()
     */
    public function runMigrations(array $handles): void
    {
        // Make sure Craft is first
        if (Arr::pull($handles, 'craft') !== null) {
            array_unshift($handles, 'craft');
        }

        // Make sure content is last
        if (Arr::pull($handles, 'content') !== null) {
            $handles[] = 'content';
        }

        // Running the older codebase’s migrations would record its migration info, making the database look compatible
        if (! $this->isCraftDatabaseCompatible()) {
            throw new RuntimeException(t('Craft CMS does not support backtracking to this version. Please update to Craft CMS {version} or later.', [
                'version' => Info::fetch()->version,
            ]));
        }

        DB::beginTransaction();

        $handles = array_values($handles);
        $handle = 'craft';

        try {
            // Plugins can be added to the list while it runs
            for ($i = 0; $i < count($handles); $i++) {
                $handle = $handles[$i];

                if ($handle === 'craft') {
                    $this->migrator->track('craft')->run();

                    $this->updateCraftVersionInfo();
                    $this->plugins->recordMissingMigrationsHashes();

                    // Plugin migrations can’t be detected until Craft’s migrations add the column that records them
                    $pluginHandles = [];
                    foreach ($this->plugins->getAllPlugins() as $plugin) {
                        if (! in_array($plugin->handle, $handles, true) && $this->plugins->isPluginUpdatePending($plugin)) {
                            $pluginHandles[] = $plugin->handle;
                        }
                    }

                    $contentIndex = array_search('content', $handles, true);
                    array_splice($handles, $contentIndex === false ? count($handles) : $contentIndex, 0, $pluginHandles);
                } elseif ($handle === 'content') {
                    $this->migrator->track('content')->run();
                } elseif (str_starts_with($handle, 'experiment:')) {
                    $experiments = app(Experiments::class);

                    if ($experiment = $experiments->get(substr($handle, 11))) {
                        $name = $experiment->name;
                        $experiments->runMigrations($experiment);
                    }
                } else {
                    if (! $plugin = $this->plugins->getPlugin($handle)) {
                        continue;
                    }

                    $name = $plugin->name;
                    $plugin->getMigrator()->run();
                    $this->plugins->updatePluginVersionInfo($plugin);
                }
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw new MigrateException($name ?? 'Craft', $handle, null, 0, $e);
        }

        DB::commitSchemaChanges();

        app(LicenseInfoRefresh::class)->queue();

        // Delete all compiled templates
        try {
            File::cleanDirectory(Path::compiledTemplates(create: false));
        } catch (Throwable $e) {
            Log::error('Could not delete compiled templates: '.$e->getMessage());

            report($e);
        }

        // Delete all compiled Blade views, which can be newer than the updated views they were compiled from
        try {
            CompiledViews::clear();
        } catch (Throwable $e) {
            Log::error('Could not delete compiled views: '.$e->getMessage());

            report($e);
        }
    }

    /**
     * Returns whether any Craft or plugin updates are pending.
     */
    public function isUpdatePending(): bool
    {
        if ($this->isCraftUpdatePending()) {
            return true;
        }

        return $this->isPluginUpdatePending();
    }

    /**
     * Returns whether a plugin needs to run a database update.
     */
    public function isPluginUpdatePending(): bool
    {
        return array_any(
            $this->plugins->getAllPlugins(),
            $this->plugins->isPluginUpdatePending(...)
        );
    }

    /**
     * Returns whether a different Craft version has been uploaded, or Craft’s migrations changed since they last ran.
     */
    public function hasCraftVersionChanged(): bool
    {
        $info = Info::fetch();

        return $info->version != Cms::VERSION || $info->migrationsHash !== $this->craftMigrationsHash();
    }

    /**
     * Returns true if the version stored in craft_info is less than the minimum required version on the file system.
     * This effectively makes sure that a user cannot manually update past a manual breakpoint.
     */
    public function wasCraftBreakpointSkipped(): bool
    {
        return version_compare(Cms::MIN_VERSION_REQUIRED, Info::fetch()->version, '>');
    }

    /**
     * Returns whether the database is no newer than the codebase: it hasn’t run a migration that sorts after the
     * newest migration Craft has on the file system.
     */
    public function isCraftDatabaseCompatible(): bool
    {
        $info = Info::fetch();

        if ($info->newestMigration === null) {
            return true;
        }

        return $info->migrationsHash === $this->craftMigrationsHash()
            || strcmp($info->newestMigration, (string) $this->craftMigrator()->getNewestMigration()) <= 0;
    }

    /**
     * Returns whether Craft needs to run any database migrations.
     *
     * The migration table is only checked when the migrations on the file system changed since Craft last ran them.
     */
    public function isCraftUpdatePending(): bool
    {
        if (! isset($this->isCraftUpdatePending)) {
            $storedHash = Info::fetch()->migrationsHash;

            // Craft 5 and earlier Craft 6 versions didn’t store a hash, and have migrations to run
            $this->isCraftUpdatePending = $storedHash === null || (
                $storedHash !== $this->craftMigrationsHash() &&
                $this->craftMigrator()->getPendingMigrations() !== []
            );
        }

        return $this->isCraftUpdatePending;
    }

    /**
     * Forgets the update info and pending update this process found, as another process may have updated them since.
     */
    public function reset(): void
    {
        $this->updates = null;
        $this->isCraftUpdatePending = null;
        $this->craftMigrationsHash = null;
    }

    /**
     * Updates the Craft version and migration info in the craft_info table.
     */
    public function updateCraftVersionInfo(bool $updateProjectConfig = true): bool
    {
        $migrator = $this->craftMigrator();
        $info = Info::fetch();
        $info->update([
            'version' => Cms::VERSION,
            'migrationsHash' => $migrator->getMigrationsHash(),
            'newestMigration' => $migrator->getNewestMigration(),
        ]);

        // A read-only project config gets the hash from the environment it was exported from
        if ($updateProjectConfig && ! $this->projectConfig->readOnly) {
            $this->projectConfig->set(
                ProjectConfig::PATH_MIGRATIONS_HASH,
                $info->migrationsHash,
                'Update Craft migrations hash',
            );
        }

        $this->isCraftUpdatePending = null;
        $this->craftMigrationsHash = null;

        // Clear the license info cache, and report the new version to the Craft API
        Cache::forget(License::CACHE_KEY_LICENSE_INFO);
        app(LicenseInfoRefresh::class)->queue();

        return true;
    }

    private function craftMigrationsHash(): string
    {
        if (app()->runningInConsole()) {
            return $this->craftMigrator()->getMigrationsHash();
        }

        return $this->craftMigrationsHash ??= $this->craftMigrator()->getMigrationsHash();
    }

    private function craftMigrator(): Migrator
    {
        return $this->migrator->track('craft');
    }
}
