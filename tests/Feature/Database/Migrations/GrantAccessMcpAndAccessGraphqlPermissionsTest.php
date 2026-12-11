<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\UserPermissions;

beforeEach(function () {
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

function runGrantAccessMcpAndAccessGraphqlPermissionsMigration(string $schemaVersion): void
{
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->set(ProjectConfig::PATH_SCHEMA_VERSION, $schemaVersion);
    $projectConfig->muteEvents = false;

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_08_000000_grant_access_mcp_and_access_graphql_permissions.php';
    $migration->up();
}

function groupPermissionsConfig(UserGroup $group): array
{
    return app(ProjectConfig::class)->get(ProjectConfig::PATH_USER_GROUPS.".$group->uid.permissions");
}

it('grants existing user groups the MCP and GraphQL permissions', function (string $schemaVersion) {
    runGrantAccessMcpAndAccessGraphqlPermissionsMigration($schemaVersion);

    expect(groupPermissionsConfig($this->editors))->toBe(['accessCp', 'accessGraphql', 'accessMcp'])
        ->and(groupPermissionsConfig($this->legacy))->toBe(['accessGraphql', 'accesscp', 'accessmcp'])
        ->and(app(UserPermissions::class)->doesGroupHavePermission($this->editors->id, 'accessMcp'))->toBeTrue()
        ->and(app(UserPermissions::class)->doesGroupHavePermission($this->editors->id, 'accessGraphql'))->toBeTrue();
})->with(['Craft 5.12' => '5.12.0.0', 'Craft 6 beta' => '6.0.0.48']);

it('doesn’t grant them again when the project config already has them', function (string $schemaVersion) {
    runGrantAccessMcpAndAccessGraphqlPermissionsMigration($schemaVersion);

    expect(groupPermissionsConfig($this->editors))->toBe(['accessCp'])
        ->and(groupPermissionsConfig($this->legacy))->toBe(['accesscp', 'accessmcp']);
})->with(['Craft 5.13' => '5.13.0.3', 'Craft 6' => '6.0.0.49']);
