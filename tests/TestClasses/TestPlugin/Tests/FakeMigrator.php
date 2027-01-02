<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\TestPlugin\Tests;

use CraftCms\Cms\Database\Migrator;
use Override;

class FakeMigrator extends Migrator
{
    public array $loggedMigrations = [];

    public array $deletedMigrations = [];

    public array $pendingMigrations = [];

    public array $resetArguments = [];

    public array $runArguments = [];

    public ?string $tracked = null;

    public array $configuredPaths = [];

    public mixed $runMigrationArgument = null;

    public ?string $runMigrationMethod = null;

    public function __construct() {}

    #[Override]
    public function track(string $track): self
    {
        $this->tracked = $track;

        return $this;
    }

    #[Override]
    public function getTrack(): ?string
    {
        return $this->tracked;
    }

    #[Override]
    public function setPaths(array $paths): self
    {
        $this->configuredPaths = $paths;
        $this->paths = $paths;

        return $this;
    }

    #[Override]
    public function runMigration($migration, $method, $name = null): void
    {
        $this->runMigrationArgument = $migration;
        $this->runMigrationMethod = $method;
    }

    #[Override]
    public function getRepository(): object
    {
        return new readonly class($this)
        {
            public function __construct(private FakeMigrator $migrator) {}

            public function getNextBatchNumber(): int
            {
                if ($this->migrator->loggedMigrations === []) {
                    return 1;
                }

                return max(array_column($this->migrator->loggedMigrations, 1)) + 1;
            }

            public function log(string $migration, int $batch): void
            {
                $this->migrator->loggedMigrations[] = [$migration, $batch];
            }

            public function delete(object $migration): void
            {
                $this->migrator->deletedMigrations[] = $migration->migration;
            }
        };
    }

    #[Override]
    public function run($paths = [], array $options = []): array
    {
        $this->runArguments = [$paths, $options];

        $paths = empty($paths) ? $this->pendingMigrations : $paths;
        $batch = $this->getRepository()->getNextBatchNumber();
        $loggedMigrations = [];

        foreach ($paths as $path) {
            $migrationName = $this->getMigrationName($path);

            if (in_array($migrationName, $loggedMigrations, true)) {
                continue;
            }

            $this->getRepository()->log($migrationName, $batch);
            $loggedMigrations[] = $migrationName;
        }

        return $paths;
    }

    #[Override]
    public function getPendingMigrations($paths = []): array
    {
        $loggedMigrations = array_map(fn (array $migration) => $migration[0], $this->loggedMigrations);

        if (empty($paths)) {
            return array_values(array_filter($this->pendingMigrations, fn (string $path): bool => ! in_array($this->getMigrationName($path), $loggedMigrations, true)));
        }

        return array_values(array_filter($paths, fn (string $path): bool => ! in_array($this->getMigrationName($path), $loggedMigrations, true)));
    }

    #[Override]
    public function getMigrationName($path): string
    {
        return pathinfo((string) $path, PATHINFO_FILENAME);
    }

    #[Override]
    public function resetMigrations(array $migrations, array $paths, $pretend = false): array
    {
        $this->resetArguments = [$migrations, $paths, $pretend];

        return [];
    }
}
