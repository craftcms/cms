<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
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
 *         feedbackUrl: 'https://github.com/craftcms/cms/discussions/12345',
 *         migrationsPath: __DIR__.'/migrations',
 *     ));
 * }
 * ```
 *
 * Installed experiments are recorded in the `experiments` table, next to the database changes their migrations make,
 * so each environment installs its own and a project config deploy never installs one elsewhere.
 *
 * @since 6.0.0
 */
#[Singleton]
class Experiments
{
    /** @var array<string, Experiment> */
    private array $experiments = [];

    private bool $tableExists = false;

    public function register(Experiment $experiment): void
    {
        if (isset($this->experiments[$experiment->handle])) {
            throw new InvalidArgumentException("Experiment [$experiment->handle] is already registered.");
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
        if ($this->experiments === [] || ! $this->tableExists()) {
            return [];
        }

        $handles = DB::table(Table::EXPERIMENTS)->pluck('handle')->all();

        return array_intersect_key($this->experiments, array_flip($handles));
    }

    /**
     * Installs an experiment, running its migrations.
     */
    public function install(string $handle): void
    {
        $experiment = $this->require($handle);

        if ($this->isInstalled($handle)) {
            return;
        }

        try {
            $this->runMigrations($experiment);
        } catch (Throwable $e) {
            $this->rollBack($experiment);

            throw $e;
        }

        DB::table(Table::EXPERIMENTS)->insert([
            'handle' => $handle,
            'dateInstalled' => Query::prepareDateForDb(now()),
        ]);
    }

    /**
     * Uninstalls an experiment, rolling back its migrations.
     */
    public function uninstall(string $handle): void
    {
        $experiment = $this->require($handle);

        $this->rollBack($experiment);

        DB::table(Table::EXPERIMENTS)->where('handle', $handle)->delete();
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
     * Runs an experiment’s pending migrations.
     */
    public function runMigrations(Experiment $experiment): void
    {
        $this->migrator($experiment)?->run();
    }

    private function rollBack(Experiment $experiment): void
    {
        $migrator = $this->migrator($experiment);

        if ($migrator === null || ! $migrator->repositoryExists()) {
            return;
        }

        $migrator->reset([$experiment->migrationsPath]);
    }

    private function require(string $handle): Experiment
    {
        return $this->experiments[$handle] ?? throw new InvalidArgumentException("No experiment exists with the handle [$handle].");
    }

    /**
     * Craft’s own migrations create the table, so it can be missing until they run.
     */
    private function tableExists(): bool
    {
        return $this->tableExists = $this->tableExists || Schema::hasTable(Table::EXPERIMENTS);
    }
}
