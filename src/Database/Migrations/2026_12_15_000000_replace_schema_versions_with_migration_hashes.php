<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Craft detects pending migrations from its migration files instead of a schema version, so the `info` table stores a
 * hash of them and the newest one, and plugins store a hash of theirs. Plugins keep their schema versions.
 */
return new class extends Migration
{
    /**
     * Migrations that changed the project config before Craft recorded them in `system.configMigrations`.
     */
    private const array CONFIG_MIGRATIONS = [
        '2026_12_08_000000_grant_access_mcp_and_access_graphql_permissions',
    ];

    public function up(): void
    {
        Schema::table(Table::INFO, function (Blueprint $table): void {
            if (! Schema::hasColumn(Table::INFO, 'migrationsHash')) {
                $table->string('migrationsHash', 40)->nullable()->after('version');
            }

            if (! Schema::hasColumn(Table::INFO, 'newestMigration')) {
                $table->string('newestMigration')->nullable()->after('migrationsHash');
            }
        });

        if (Schema::hasColumn(Table::INFO, 'schemaVersion')) {
            Schema::table(Table::INFO, fn (Blueprint $table) => $table->dropColumn('schemaVersion'));
        }

        if (! Schema::hasColumn(Table::PLUGINS, 'migrationsHash')) {
            Schema::table(Table::PLUGINS, function (Blueprint $table): void {
                $table->string('migrationsHash', 40)->nullable()->after('schemaVersion');
            });
        }

        $projectConfig = app(ProjectConfig::class);
        $projectConfig->remove('system.schemaVersion', 'Remove the Craft schema version');

        $ran = DB::table(Table::MIGRATIONS)
            ->where('track', 'craft')
            ->whereIn('migration', self::CONFIG_MIGRATIONS)
            ->pluck('migration')
            ->all();
        $recorded = (array) ($projectConfig->get(ProjectConfig::PATH_CONFIG_MIGRATIONS) ?? []);
        $configMigrations = array_values(array_unique([...$recorded, ...$ran]));
        sort($configMigrations);

        if ($configMigrations !== $recorded) {
            $projectConfig->set(ProjectConfig::PATH_CONFIG_MIGRATIONS, $configMigrations, 'Record migrations that changed the project config');
        }

        $projectConfig->saveModifiedConfigData();
    }

    public function down(): void {}
};
