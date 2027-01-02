<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\UserPermissions;

beforeEach(function (): void {
    Edition::set(Edition::Pro);

    $this->editors = UserGroup::factory()->create();
    $this->legacy = UserGroup::factory()->create();
    app(UserPermissions::class)->saveGroupPermissions($this->editors->id, ['accessCp']);

    // Older project configs have permission names in lowercase.
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->set(ProjectConfig::PATH_USER_GROUPS.".{$this->legacy->uid}.permissions", ['accesscp', 'accessmcp']);
    $projectConfig->muteEvents = false;
});

const GRANT_ACCESS_MIGRATION = '2026_12_08_000000_grant_access_mcp_and_access_graphql_permissions';

/**
 * @param  array<string, mixed>  $system  The project config’s `system` values to run the migration with
 */
function runGrantAccessMcpAndAccessGraphqlPermissionsMigration(array $system): void
{
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;

    foreach ($system as $key => $value) {
        $projectConfig->set(ProjectConfig::PATH_SYSTEM.".$key", $value);
    }

    $projectConfig->muteEvents = false;

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/'.GRANT_ACCESS_MIGRATION.'.php';
    $migration->up();
}

function groupPermissionsConfig(UserGroup $group): array
{
    return app(ProjectConfig::class)->get(ProjectConfig::PATH_USER_GROUPS.".$group->uid.permissions");
}

it('grants existing user groups the MCP and GraphQL permissions', function (array $system): void {
    runGrantAccessMcpAndAccessGraphqlPermissionsMigration($system);

    expect(groupPermissionsConfig($this->editors))->toBe(['accessCp', 'accessGraphql', 'accessMcp'])
        ->and(groupPermissionsConfig($this->legacy))->toBe(['accessGraphql', 'accesscp', 'accessmcp'])
        ->and(app(UserPermissions::class)->doesGroupHavePermission($this->editors->id, 'accessMcp'))->toBeTrue()
        ->and(app(UserPermissions::class)->doesGroupHavePermission($this->editors->id, 'accessGraphql'))->toBeTrue()
        ->and(app(ProjectConfig::class)->get(ProjectConfig::PATH_CONFIG_MIGRATIONS))->toContain(GRANT_ACCESS_MIGRATION);
})->with([
    'Craft 5.12' => [['schemaVersion' => '5.12.0.0']],
    'Craft 6 beta' => [['schemaVersion' => '6.0.0.48']],
    'other migrations recorded' => [['configMigrations' => ['2026_01_01_000000_other_migration']]],
]);

it('doesn’t grant them again when the project config already has them', function (array $system): void {
    runGrantAccessMcpAndAccessGraphqlPermissionsMigration($system);

    expect(groupPermissionsConfig($this->editors))->toBe(['accessCp'])
        ->and(groupPermissionsConfig($this->legacy))->toBe(['accesscp', 'accessmcp'])
        ->and(app(ProjectConfig::class)->get(ProjectConfig::PATH_CONFIG_MIGRATIONS))->toContain(GRANT_ACCESS_MIGRATION);
})->with([
    'Craft 5.13' => [['schemaVersion' => '5.13.0.3']],
    'Craft 6 beta' => [['schemaVersion' => '6.0.0.49']],
    'migration recorded' => [['configMigrations' => [GRANT_ACCESS_MIGRATION]]],
]);
