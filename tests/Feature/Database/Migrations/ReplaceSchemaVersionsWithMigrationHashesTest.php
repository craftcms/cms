<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Models\Info;
use CraftCms\Cms\Update\Updates;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->info = (array) DB::table(Table::INFO)->select(['migrationsHash', 'newestMigration'])->first();
    $this->pluginMigrationsHashes = DB::table(Table::PLUGINS)->pluck('migrationsHash', 'handle');
    $this->migrations = DB::table(Table::MIGRATIONS)->get()->map(fn (object $row) => (array) $row)->all();
});

afterEach(function (): void {
    // MySQL commits implicitly on DDL, so the changes made after the columns were dropped outlive the test's transaction
    DB::table(Table::INFO)->update($this->info);

    foreach ($this->pluginMigrationsHashes as $handle => $migrationsHash) {
        DB::table(Table::PLUGINS)->where('handle', $handle)->update(['migrationsHash' => $migrationsHash]);
    }

    DB::table(Table::MIGRATIONS)->insertOrIgnore($this->migrations);
    Context::forgetHidden('craft.info');
});

/**
 * Puts the database and project config back how Craft 6 betas left them, with schema versions instead of migration
 * hashes.
 */
function addSchemaVersions(): void
{
    Schema::table(Table::INFO, fn (Blueprint $table) => $table->dropColumn(['migrationsHash', 'newestMigration']));
    Schema::table(Table::INFO, fn (Blueprint $table) => $table->string('schemaVersion', 15)->default('6.0.0.51'));
    Schema::table(Table::PLUGINS, fn (Blueprint $table) => $table->dropColumn('migrationsHash'));
    Context::forgetHidden('craft.info');

    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->set('system.schemaVersion', '6.0.0.51');
    $projectConfig->remove(ProjectConfig::PATH_CONFIG_MIGRATIONS);
    $projectConfig->muteEvents = false;
}

function runReplaceSchemaVersionsWithMigrationHashesMigration(): void
{
    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_15_000000_replace_schema_versions_with_migration_hashes.php';
    $migration->up();
    Context::forgetHidden('craft.info');
    app()->forgetInstance(Updates::class);
}

it('replaces the schema versions with migration hashes, and records the migrations that changed the project config', function (): void {
    addSchemaVersions();

    runReplaceSchemaVersionsWithMigrationHashesMigration();

    $projectConfig = app(ProjectConfig::class);

    expect(Schema::hasColumn(Table::INFO, 'schemaVersion'))->toBeFalse()
        ->and(Schema::hasColumns(Table::INFO, ['migrationsHash', 'newestMigration']))->toBeTrue()
        ->and(Schema::hasColumns(Table::PLUGINS, ['schemaVersion', 'migrationsHash']))->toBeTrue()
        ->and($projectConfig->get('system.schemaVersion'))->toBeNull()
        ->and($projectConfig->get(ProjectConfig::PATH_CONFIG_MIGRATIONS))->toBe(['2026_12_08_000000_grant_access_mcp_and_access_graphql_permissions']);
});

it('leaves a Craft update pending until Craft records its migrations', function (): void {
    addSchemaVersions();
    runReplaceSchemaVersionsWithMigrationHashesMigration();

    expect(app(Updates::class)->isCraftUpdatePending())->toBeTrue();

    app(Updates::class)->updateCraftVersionInfo();
    Context::forgetHidden('craft.info');
    app()->forgetInstance(Updates::class);
    $migrator = app(Migrator::class)->track('craft');

    expect(app(Updates::class)->isCraftUpdatePending())->toBeFalse()
        ->and(Info::fetch()->migrationsHash)->toBe($migrator->getMigrationsHash())
        ->and(Info::fetch()->newestMigration)->toBe($migrator->getNewestMigration())
        ->and(app(ProjectConfig::class)->get(ProjectConfig::PATH_MIGRATIONS_HASH))->toBe($migrator->getMigrationsHash());
});

it('doesn’t record migrations that changed the project config when they haven’t run', function (): void {
    addSchemaVersions();
    DB::table(Table::MIGRATIONS)
        ->where('migration', '2026_12_08_000000_grant_access_mcp_and_access_graphql_permissions')
        ->delete();

    runReplaceSchemaVersionsWithMigrationHashesMigration();

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_CONFIG_MIGRATIONS))->toBeNull();
});
