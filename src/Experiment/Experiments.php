<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use Closure;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Experiment\Exceptions\UninstallBlockedException;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Registers experiments, and installs and uninstalls them.
 *
 * ```php
 * public function boot(Experiments $experiments): void
 * {
 *     $experiments->register(new Experiment(
 *         handle: 'myFeature',
 *         name: 'My feature',
 *         description: 'What the feature does, and what to try.',
 *         links: [
 *             'Share feedback' => 'https://github.com/craftcms/cms/discussions/12345',
 *         ],
 *         migrationsPath: __DIR__.'/migrations',
 *     ));
 * }
 * ```
 *
 * Installed experiments are recorded in the `experiments` table, next to the database changes their migrations make,
 * so each environment installs its own and a project config deploy never installs one elsewhere. The table only exists
 * while an experiment is installed, and no Craft migration creates it, so a database with every experiment
 * uninstalled is one `craftcms/cms` can run on.
 *
 * @since 6.0.0
 */
#[Singleton]
class Experiments
{
    /** @var array<string, Experiment> */
    private array $experiments = [];

    public function register(Experiment $experiment): void
    {
        // MySQL compares the stored handles and migration tracks case-insensitively
        foreach (array_keys($this->experiments) as $handle) {
            if (strcasecmp($handle, $experiment->handle) === 0) {
                throw new InvalidArgumentException("Experiment [$experiment->handle] is already registered.");
            }
        }

        $this->experiments[$experiment->handle] = $experiment;
    }

    /**
     * @return array<string, Experiment> The registered experiments, by handle
     */
    public function all(): array
    {
        return $this->experiments;
    }

    public function get(string $handle): ?Experiment
    {
        return $this->experiments[$handle] ?? null;
    }

    /**
     * Returns whether a registered experiment is installed.
     */
    public function isInstalled(string $handle): bool
    {
        return isset($this->installed()[$handle]);
    }

    /**
     * @return array<string, Experiment> The installed experiments, by handle
     */
    public function installed(): array
    {
        if ($this->experiments === []) {
            return [];
        }

        return array_intersect_key($this->experiments, array_flip($this->installedHandles()));
    }

    /**
     * Returns the handles of every installed experiment, including ones that are no longer registered, such as when
     * the plugin that registers one is disabled.
     *
     * @return string[]
     */
    public function installedHandles(): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        try {
            // From the writer, as tableExists() checks, since a replica can lag behind an install
            return DB::table(Table::EXPERIMENTS)->useWritePdo()->pluck('handle')->all();
        } catch (QueryException $e) {
            // Uninstalling the last experiment can drop the table after it was found
            if (! $this->tableExists()) {
                return [];
            }

            throw $e;
        }
    }

    /**
     * Installs an experiment, running its migrations.
     */
    public function install(string $handle): void
    {
        $experiment = $this->require($handle);

        $this->exclusively(function () use ($experiment): void {
            if ($this->isInstalled($experiment->handle)) {
                return;
            }

            try {
                $this->migrator($experiment)?->run();
            } catch (Throwable $e) {
                $this->rollBack($experiment);

                throw $e;
            }

            if (! $this->tableExists()) {
                Schema::create(Table::EXPERIMENTS, function (Blueprint $table): void {
                    $table->string('handle')->primary();
                    $table->dateTime('dateInstalled');
                });
            }

            DB::table(Table::EXPERIMENTS)->insert([
                'handle' => $experiment->handle,
                'dateInstalled' => Query::prepareDateForDb(now()),
            ]);
        });
    }

    /**
     * Uninstalls an experiment, rolling back its migrations.
     */
    public function uninstall(string $handle): void
    {
        $experiment = $this->require($handle);

        $this->exclusively(function () use ($experiment): void {
            $reason = $experiment->uninstallBlocker !== null && $this->isInstalled($experiment->handle)
                ? ($experiment->uninstallBlocker)()
                : null;

            if ($reason !== null) {
                throw new UninstallBlockedException($reason);
            }

            $this->rollBack($experiment);

            if (! $this->tableExists()) {
                return;
            }

            DB::table(Table::EXPERIMENTS)->where('handle', $experiment->handle)->delete();

            if (! DB::table(Table::EXPERIMENTS)->exists()) {
                Schema::drop(Table::EXPERIMENTS);
            }
        });
    }

    /**
     * Returns a migrator for the experiment’s migration track, or `null` if it has no migrations.
     */
    public function migrator(Experiment $experiment): ?Migrator
    {
        if ($experiment->migrationsPath === null) {
            return null;
        }

        return app(Migrator::class)
            ->track($experiment->track())
            ->setPaths([$experiment->migrationsPath]);
    }

    /**
     * Returns the installed experiments that have migrations to run.
     *
     * @return array<string, Experiment>
     */
    public function withPendingMigrations(): array
    {
        return array_filter($this->installed(), fn (Experiment $experiment): bool => ($this->migrator($experiment)?->getPendingMigrations() ?? []) !== []);
    }

    /**
     * Runs an installed experiment’s pending migrations, unless it was uninstalled in the meantime.
     *
     * @param  array{step?: bool}  $options
     */
    public function runMigrations(Experiment $experiment, array $options = []): void
    {
        $this->exclusively(function () use ($experiment, $options): void {
            if ($this->isInstalled($experiment->handle)) {
                $this->migrator($experiment)?->run(options: $options);
            }
        });
    }

    private function rollBack(Experiment $experiment): void
    {
        $migrator = $this->migrator($experiment);

        if ($migrator === null || ! $migrator->repositoryExists()) {
            return;
        }

        $migrator->reset([Aliases::get($experiment->migrationsPath)]);
    }

    /**
     * Runs an install, uninstall, or update while no other request or process is changing an experiment, so two can’t
     * run the same migrations, or create and drop the table, at once.
     */
    private function exclusively(Closure $callback): void
    {
        $lock = Cache::lock('craft-experiments', 600);

        if (! $lock->get()) {
            throw new RuntimeException('Another experiment is being installed or uninstalled. Try again once it’s done.');
        }

        try {
            $callback();
        } finally {
            $lock->release();
        }
    }

    private function require(string $handle): Experiment
    {
        return $this->experiments[$handle] ?? throw new InvalidArgumentException("No experiment exists with the handle [$handle].");
    }

    /**
     * The table only exists while an experiment is installed. Other processes create and drop it, so it’s checked each
     * time rather than remembered.
     *
     * @phpstan-impure
     */
    private function tableExists(): bool
    {
        return Schema::hasTable(Table::EXPERIMENTS);
    }
}
