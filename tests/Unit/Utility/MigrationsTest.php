<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\Migrations;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Mockery\MockInterface;

use function Pest\Laravel\mock;

function fakeMigrations(array $pending, array $applied): void
{
    $repository = Mockery::mock(MigrationRepositoryInterface::class);
    $repository->allows('getMigrations')->andReturn($applied);

    mock(Migrator::class, function (MockInterface $migrator) use ($pending, $repository): void {
        $migrator->makePartial();
        $migrator->allows('track')->with('content')->andReturnSelf();
        $migrator->allows('getPendingMigrations')->andReturn(array_map(fn (string $name) => database_path("migrations/$name"), $pending));
        $migrator->allows('getRepository')->andReturn($repository);
    });
}

function migrationsPayload(): array
{
    return app(UiResolver::class)->resolve(Migrations::ui(), new UiContext)->jsonSerialize();
}

it('lists new migrations before applied ones, with a button to apply them', function (): void {
    fakeMigrations(['m2_new.php'], [(object) ['migration' => 'm1_old', 'batch' => 3]]);

    [$table] = migrationsPayload()['nodes'];

    expect(array_map(fn (array $row) => [$row['name'], $row['status'], $row['batch']], $table['props']['rows']))
        ->toBe([['m2_new', 'New', null], ['m1_old', 'Applied', 3]])
        ->and(Migrations::form()?->submitButtonLabel)->toBe('Apply new migrations');
});

it('says when nothing is pending, with no button', function (): void {
    fakeMigrations([], [(object) ['migration' => 'm1_old', 'batch' => 1]]);

    expect(array_column(migrationsPayload()['nodes'], 'uid'))->toBe(['no-pending', 'migrations'])
        ->and(Migrations::form())->toBeNull();
});
