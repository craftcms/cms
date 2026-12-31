<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Commands;

use Closure;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Console\PromptTask;
use CraftCms\Cms\Database\Commands\Concerns\BackupTrait;
use CraftCms\Cms\Database\LaravelMigrations;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Update\Maintenance;
use CraftCms\Cms\Update\Updates;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Foundation\Console\DownCommand;
use Illuminate\Foundation\Console\UpCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Concerns\Colors;
use Laravel\Prompts\Support\Logger;
use Laravel\Prompts\Themes\Default\Concerns\DrawsBoxes;
use Override;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\t;
use function Laravel\Prompts\confirm;

/**
 * Runs Craft, plugin, content, and explicitly registered migration tracks.
 *
 * ```php
 * public function boot(): void
 * {
 *     MigrateCommand::registerMigrator(fn (Migrator $migrator) => $migrator
 *         ->track('my-plugin')
 *         ->setPaths([__DIR__.'/migrations']));
 * }
 * ```
 *
 * @since 6.0.0
 */
class MigrateCommand extends Command implements Isolatable
{
    use BackupTrait;
    use Colors;
    use ConfirmableTrait;
    use CraftCommand;
    use DrawsBoxes;

    #[Override]
    protected $signature = 'craft:migrate:all
        {--force : Force the operation to run when in production}
        {--pretend : Dump the SQL queries that would be run}
        {--step : Force the migrations to be run so they can be rolled back individually}
        {--no-backup : Skip backing up the database.}
        {--noBackup : Skip backing up the database. [DEPRECATED]}
        {--no-content : Exclude pending content migrations.}
        {--noContent : Exclude pending content migrations. [DEPRECATED]}
        {--track= : The migration track to work with (e.g. `craft`, `content`, `plugin:commerce`, etc.)}
        {--graceful : Return a successful exit code even if an error occurs}';

    #[Override]
    protected $description = 'Run the database migrations';

    #[Override]
    protected $aliases = ['migrate/all', 'migrate:up', 'migrate/up'];

    private Updates $updates;

    private Maintenance $maintenance;

    private Plugins $plugins;

    /**
     * @var array<string, Migrator>
     */
    private array $migrators = [];

    /** @var list<Closure(): Migrator> */
    private static array $migratorResolvers = [];

    /** @param Closure(): Migrator $resolver */
    public static function registerMigrator(Closure $resolver): void
    {
        self::$migratorResolvers[] = $resolver;
    }

    public static function flushState(): void
    {
        self::$migratorResolvers = [];
    }

    public function handle(
        Updates $updates,
        Plugins $plugins,
        ProjectConfig $projectConfig,
        Maintenance $maintenance,
    ): int {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->updates = $updates;
        $this->plugins = $plugins;
        $this->maintenance = $maintenance;

        try {
            if ($this->option('pretend')) {
                // Previews leave the project config as it was
                $succeeded = $projectConfig->withoutSaving(function () use ($projectConfig): bool {
                    $this->prepareProjectConfig($projectConfig);
                    // Load the config now, as reads on a pretending connection return nothing
                    $projectConfig->get();

                    return $this->runMigrations();
                });
            } else {
                $this->prepareProjectConfig($projectConfig);
                $succeeded = $this->runMigrations();
            }

            if (! $succeeded) {
                return $this->option('graceful') ? self::SUCCESS : self::FAILURE;
            }
        } catch (Throwable $e) {
            if ($this->option('graceful')) {
                $this->components->warn($e->getMessage());

                return self::SUCCESS;
            }

            throw $e;
        }

        return self::SUCCESS;
    }

    /**
     * Makes sure the project config YAML exists in case any migrations need to check incoming YAML values,
     * or allows project config changes without overwriting pending YAML changes.
     */
    private function prepareProjectConfig(ProjectConfig $projectConfig): void
    {
        if ($projectConfig->writeYamlAutomatically && ! $projectConfig->getDoesExternalConfigExist()) {
            $projectConfig->regenerateExternalConfig();
        } elseif ($projectConfig->areChangesPending(force: true)) {
            $projectConfig->readOnly = false;
            $projectConfig->writeYamlAutomatically(false);
        }
    }

    private function getMigrator(string $track): Migrator
    {
        if (str_starts_with($track, 'plugin')) {
            $handle = substr($track, 7);

            return $this->plugins->getPlugin($handle)
                ->getMigrator()
                ->setOutput($this->output);
        }

        return ($this->migrators[$track] ??= app(Migrator::class)->track($track))
            ->setOutput($this->output);
    }

    /**
     * Returns `false` if the database is newer than the codebase, or if the database backup failed, after bringing the
     * application back up.
     */
    private function runMigrations(): bool
    {
        $this->prepareDatabase();

        // Running the older codebase’s migrations would record its migration info, making the database look compatible
        if (! $this->updates->isCraftDatabaseCompatible()) {
            $this->components->error(t('Craft CMS does not support backtracking to this version. Please update to Craft CMS {version} or later.', [
                'version' => Info::fetch()->version,
            ]));

            return false;
        }

        $migrationsByTrack = [];
        $plugins = [];

        $message = match (true) {
            (bool) $this->option('track') => "Checking for pending {$this->option('track')} migrations",
            $this->excludesContent() => 'Checking for pending Craft and plugin migrations',
            default => 'Checking for pending migrations',
        };

        $this->components->task(
            $message,
            function () use (&$migrationsByTrack, &$plugins): void {
                $this->gatherMigrationsByTrack($migrationsByTrack, $plugins);
            },
        );

        // Craft’s migration files can change with nothing to migrate, such as when ones that already ran are removed
        if (
            ! isset($migrationsByTrack['craft']) &&
            in_array($this->option('track'), [null, 'craft'], true) &&
            ! $this->option('pretend') &&
            $this->updates->hasCraftVersionChanged()
        ) {
            $this->updates->updateCraftVersionInfo();
        }

        if ($migrationsByTrack === []) {
            $this->components->success('No new migrations found. Your system is up to date.');

            // A failed run may have left the site down; with nothing left to migrate on any track, bring it back up
            if (
                ! $this->option('pretend') &&
                $this->canEndMaintenance(checkPending: true)
            ) {
                $this->call(UpCommand::class);
            }

            return true;
        }

        $total = 0;
        foreach ($migrationsByTrack as $track => $migrations) {
            $n = count($migrations);

            $which = match (true) {
                $track === 'craft' => 'Craft',
                $track === 'content' => 'content',
                str_starts_with($track, 'plugin') => $plugins[substr($track, 7)]->name,
                str_starts_with($track, 'experiment:') => '“'.(app(Experiments::class)->get(substr($track, 11))->name ?? $track).'” experiment',
                default => $track,
            };

            $this->box(
                $this->cyan("Total $n new $which ".Str::plural('migration', $n).' to be applied:'),
                collect($migrations)
                    ->map(fn (string $migration) => $this->getMigrator($track)->getMigrationName($migration))
                    ->join("\n")
            );
            $this->newLine();

            $total += $n;
        }

        if ($this->input->isInteractive() && ! confirm('Apply the above '.Str::plural('migration', $total).'?', true)) {
            return true;
        }

        // Only print the SQL; leave maintenance mode and the stored versions alone
        if ($this->option('pretend')) {
            foreach ($migrationsByTrack as $track => $migrations) {
                $this->getMigrator($track)->run(options: ['pretend' => true]);
            }

            // Real runs save the project config changes migrations leave unsaved when the command finishes
            $queries = DB::pretend(fn () => app(ProjectConfig::class)->saveModifiedConfigData());

            if ($queries !== []) {
                $this->components->twoColumnDetail('Project config changes');
                $this->components->bulletList(array_column($queries, 'query'));
            }

            return true;
        }

        // A site that's already down, such as for an admin or an update, stays down for whoever took it down.
        // A site a failed migration run left down comes back up once no track has pending migrations.
        $wasDown = app()->isDownForMaintenance();

        if (! $wasDown) {
            // Mark it in the same write, so an admin can't turn maintenance mode on before it's marked
            $this->call(new class extends DownCommand
            {
                /** @return array<string, mixed> */
                #[Override]
                protected function getDownFilePayload(): array
                {
                    return [...parent::getDownFilePayload(), Maintenance::MIGRATE_KEY => true];
                }
            });
        }

        $noBackup = $this->option('no-backup') || $this->option('noBackup');
        if (! $noBackup && ! $this->backup()) {
            if (! $wasDown) {
                $this->call(UpCommand::class);
            }

            return false;
        }

        foreach ($migrationsByTrack as $track => $migrations) {
            $options = ['step' => $this->option('step')];

            // Experiments run theirs under the lock that keeps an uninstall from racing them
            if (
                str_starts_with($track, 'experiment:') &&
                $experiment = app(Experiments::class)->get(substr($track, 11))
            ) {
                app(Experiments::class)->runMigrations($experiment, $options);
            } else {
                $this->getMigrator($track)->run(options: $options);
            }

            // Update version info
            if ($track === 'craft') {
                $this->updates->updateCraftVersionInfo();
                $this->plugins->recordMissingMigrationsHashes();
            } elseif (str_starts_with($track, 'plugin')) {
                $this->plugins->updatePluginVersionInfo($plugins[substr($track, 7)]);
            }
        }

        // Check again, in case an admin turned maintenance mode on while the migrations ran
        if ($this->canEndMaintenance(checkPending: $wasDown)) {
            $this->call(UpCommand::class);
        }

        return true;
    }

    /**
     * Returns whether maintenance mode is still this command's to end, and with `$checkPending`, whether no track has
     * pending migrations.
     */
    private function canEndMaintenance(bool $checkPending): bool
    {
        if (! $this->maintenance->isDownForMigrations()) {
            return false;
        }

        // Read the marker again after the scan, in case an admin turned maintenance mode on during it
        return ! $checkPending || (! $this->hasPendingMigrations() && $this->maintenance->isDownForMigrations());
    }

    /**
     * Returns whether any track has pending migrations, regardless of the `--track` and `--no-content` options.
     */
    private function hasPendingMigrations(): bool
    {
        // Stored hashes can match while migrations are pending, such as after a rollback
        if (
            ! empty($this->updates->pendingMigrationHandles(true)) ||
            ! empty($this->getMigrator('craft')->getPendingMigrations())
        ) {
            return true;
        }

        foreach ($this->plugins->getAllPlugins() as $plugin) {
            if (! empty($plugin->getMigrator()->getPendingMigrations())) {
                return true;
            }
        }

        foreach (self::$migratorResolvers as $resolver) {
            $migrator = app()->call($resolver);

            if ($migrator instanceof Migrator && $migrator->getTrack() && ! empty($migrator->getPendingMigrations())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $migrationsByTrack
     * @param  array<string, PluginInterface>  $plugins
     */
    private function gatherMigrationsByTrack(array &$migrationsByTrack, array &$plugins): void
    {
        if (! $this->option('track') || $this->option('track') === 'craft') {
            $craftMigrations = $this->getMigrator('craft')->getPendingMigrations();
            if ($craftMigrations !== [] || $this->updates->isCraftUpdatePending()) {
                $migrationsByTrack['craft'] = $craftMigrations;
            }
        }

        foreach ($this->plugins->getAllPlugins() as $plugin) {
            $plugins[$plugin->handle] = $plugin;

            if ($this->option('track') && $this->option('track') !== "plugin:$plugin->handle") {
                continue;
            }

            $pluginMigrations = $plugin->getMigrator()->getPendingMigrations();
            if (! empty($pluginMigrations) || $this->plugins->isPluginUpdatePending($plugin)) {
                $migrationsByTrack["plugin:$plugin->handle"] = $pluginMigrations;
            }
        }

        $experiments = app(Experiments::class);

        foreach ($experiments->installed() as $experiment) {
            if ($this->option('track') && $this->option('track') !== $experiment->track()) {
                continue;
            }

            if (! $migrator = $experiments->migrator($experiment)) {
                continue;
            }

            $this->migrators[$experiment->track()] = $migrator;

            if (! empty($migrations = $migrator->getPendingMigrations())) {
                $migrationsByTrack[$experiment->track()] = $migrations;
            }
        }

        if (! $this->excludesContent() && (! $this->option('track') || $this->option('track') === 'content')) {
            $contentMigrations = $this->getMigrator('content')->getPendingMigrations();
            if ($contentMigrations !== []) {
                $migrationsByTrack['content'] = $contentMigrations;
            }
        }

        foreach (self::$migratorResolvers as $resolver) {
            $migrator = app()->call($resolver);

            if (! $migrator instanceof Migrator) {
                $this->components->warn(get_debug_type($migrator).' is not an instance of '.Migrator::class);

                continue;
            }

            if (! $track = $migrator->getTrack()) {
                $this->components->warn('A migrator was registered without a track.');

                continue;
            }

            if ($this->option('track') && $this->option('track') !== $track) {
                continue;
            }

            $this->migrators[$track] = $migrator;

            if (! empty($migrations = $migrator->getPendingMigrations())) {
                $migrationsByTrack[$track] = $migrations;
            }
        }
    }

    private function excludesContent(): bool
    {
        return $this->option('no-content') || $this->option('noContent');
    }

    /**
     * Prepare the migration database for running.
     */
    private function prepareDatabase(): void
    {
        // Previews can't create or convert the migrations table
        if ($this->option('pretend')) {
            if (! Schema::hasColumns(Table::MIGRATIONS, ['migration', 'track'])) {
                throw new RuntimeException('Migrations can’t be previewed until the migrations table is created or upgraded, which happens when migrations run without `--pretend`.');
            }

            return;
        }

        $laravelMigrations = app(LaravelMigrations::class);
        $laravelMigrations->ensureMigrationTableFormat();
        $laravelMigrations->ensureMigrationTableTrackColumn();

        if ($this->getMigrator('craft')->repositoryExists()) {
            return;
        }

        PromptTask::run('Preparing database', function (Logger $logger): void {
            $logger->subLabel('Creating migration table');

            // Use Craft's own repository, not `migrate:install`. They'er the same
            // only Craft's adds the `track` column.
            $this->getMigrator('craft')->getRepository()->createRepository();
        }, keepSummary: true, output: $this->output);
    }
}
