<?php

declare(strict_types=1);

namespace CraftCms\Cms\Utility\Utilities;

use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Http\Controllers\Utilities\MigrationsController;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use CraftCms\Cms\Utility\UtilityForm;
use Override;

use function CraftCms\Cms\t;

/**
 * Migrations represents a Migrations utility.
 *
 * @since 6.0.0
 */
class Migrations extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Migrations');
    }

    #[Override]
    public static function id(): string
    {
        return 'migrations';
    }

    #[Override]
    public static function icon(): string
    {
        return 'up';
    }

    #[Override]
    public static function badgeCount(): int
    {
        return count(app(Migrator::class)
            ->track('content')
            ->getPendingMigrations());
    }

    #[Override]
    public static function ui(): Ui
    {
        $migrator = app(Migrator::class)->track('content');
        $pending = self::pendingMigrations($migrator);
        $applied = $migrator->getRepository()->getMigrations(1_000);

        $rows = [
            ...array_map(fn (string $name) => [
                'name' => $name,
                'status' => t('New'),
                'batch' => null,
            ], $pending),
            ...array_map(fn (object $migration) => [
                'name' => $migration->migration,
                'status' => t('Applied'),
                'batch' => $migration->batch,
            ], $applied),
        ];

        return Ui::make(array_values(array_filter([
            $pending === []
                ? MarkdownContent::make('no-pending', t('No pending content migrations.'))->displayInPane(false)
                : null,
            $rows === [] ? null : Table::make('migrations')
                ->columns([
                    ['key' => 'name', 'label' => t('Name'), 'wrap' => true],
                    ['key' => 'status', 'label' => t('Status'), 'thin' => true],
                    ['key' => 'batch', 'label' => t('Batch'), 'thin' => true],
                ])
                ->rows($rows)
                ->appearance(TableAppearance::Aligned),
        ])));
    }

    #[Override]
    public static function form(): ?UtilityForm
    {
        $pending = self::pendingMigrations(app(Migrator::class)->track('content'));

        return $pending === []
            ? null
            : UtilityForm::make(action(MigrationsController::class), t('Apply new migrations'));
    }

    /**
     * @return list<string>
     */
    private static function pendingMigrations(Migrator $migrator): array
    {
        return array_values(array_map(
            fn (string $migration) => Str::after($migration, database_path('migrations/')),
            $migrator->getPendingMigrations(),
        ));
    }
}
