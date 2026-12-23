<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database;

use CraftCms\Aliases\Aliases;
use Override;

/**
 * @internal
 *
 * @since 6.0.0
 */
class Migrator extends \Illuminate\Database\Migrations\Migrator
{
    /** @var MigrationRepository */
    #[Override]
    protected $repository;

    public function track(string $track): self
    {
        if ($track === 'content') {
            $track = null;
        }

        $this->repository->track($track);

        if ($track === 'craft') {
            $this->setPaths(['@migrations']);
        }

        if (is_null($track)) {
            $this->setPaths([database_path('migrations')]);
        }

        return $this;
    }

    public function getTrack(): ?string
    {
        return $this->repository->getTrack();
    }

    /** @param list<string> $paths */
    public function setPaths(array $paths): self
    {
        $this->paths = $paths;

        return $this;
    }

    #[Override]
    public function run($paths = [], array $options = []): array
    {
        if (empty($paths)) {
            $paths = $this->paths;
        }

        $paths = array_map(Aliases::get(...), $paths);

        if (! $this->repository->repositoryExists()) {
            $this->repository->createRepository();
        }

        return parent::run($paths, $options);
    }

    /**
     * @param  object  $migration
     * @param  string  $method
     * @param  string|null  $name
     */
    #[Override]
    public function runMigration($migration, $method, $name = null): void
    {
        parent::runMigration($migration, $method, $name);
    }

    /**
     * @param  list<string>  $migrations
     * @param  list<string>  $paths
     * @return list<string>
     */
    #[Override]
    public function resetMigrations(array $migrations, array $paths, $pretend = false): array
    {
        return parent::resetMigrations($migrations, $paths, $pretend);
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function getPendingMigrations(array $paths = []): array
    {
        return $this->pendingMigrations(
            $this->migrationFiles($paths), $this->repository->getRan()
        );
    }

    /**
     * Returns the app’s migrations from Laravel’s skeleton, named `0001_01_01_*`, such as `create_users_table`.
     *
     * Installers run them before Craft’s Install migration, which adopts or replaces the tables they create,
     * and the app’s other migrations after it, so those can reference Craft’s tables.
     *
     * @return list<string> Migration file paths
     */
    public function getSkeletonMigrationFiles(): array
    {
        return array_values(array_filter(
            $this->getMigrationFiles([database_path('migrations')]),
            fn (string $name): bool => str_starts_with($name, '0001_01_01_'),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Returns a hash of the migration names in the migrator’s paths.
     *
     * Craft stores it after running migrations, so a different hash means migrations were added or removed since.
     *
     * @param  list<string>  $paths
     */
    public function getMigrationsHash(array $paths = []): string
    {
        return sha1(implode(',', array_keys($this->migrationFiles($paths))));
    }

    /**
     * Returns the name of the newest migration in the migrator’s paths, if there are any.
     *
     * @param  list<string>  $paths
     */
    public function getNewestMigration(array $paths = []): ?string
    {
        return array_key_last($this->migrationFiles($paths));
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, string> Migration file paths, indexed and sorted by migration name
     */
    private function migrationFiles(array $paths): array
    {
        if (empty($paths)) {
            $paths = $this->paths;
        }

        return $this->getMigrationFiles(array_map(Aliases::get(...), $paths));
    }
}
