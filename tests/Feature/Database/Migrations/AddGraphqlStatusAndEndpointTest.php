<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->remove(ProjectConfig::PATH_GRAPHQL.'.enabled');
    $projectConfig->remove(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled');
    $projectConfig->remove(ProjectConfig::PATH_GRAPHQL.'.route');
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL_SCHEMAS, []);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.enabled', false);
    $projectConfig->set(ProjectConfig::PATH_CONFIG_MIGRATIONS, array_values(array_diff(
        (array) ($projectConfig->get(ProjectConfig::PATH_CONFIG_MIGRATIONS) ?? []),
        ['2026_12_14_000000_add_graphql_status_and_endpoint'],
    )));
    $projectConfig->muteEvents = false;
    $projectConfig->saveModifiedConfigData();
});

/** @param array<string, array<string, mixed>> $schemas */
function runAddGraphqlStatusAndEndpointMigration(array $schemas = [], bool $publicEnabled = false): array
{
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL_SCHEMAS, $schemas);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.enabled', $publicEnabled);
    $projectConfig->muteEvents = false;

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_14_000000_add_graphql_status_and_endpoint.php';
    $migration->up();

    return [
        $projectConfig->get(ProjectConfig::PATH_GRAPHQL.'.enabled'),
        $projectConfig->get(ProjectConfig::PATH_GRAPHQL.'.route'),
    ];
}

it('enables GraphQL only for sites that use it, unless the config setting disabled it', function (bool $configEnabled, array $schemas, bool $publicEnabled, bool $expected): void {
    Cms::config()->gql->enabled = $configEnabled;

    expect(runAddGraphqlStatusAndEndpointMigration($schemas, $publicEnabled)[0])->toBe($expected);
})->with([
    'no schemas' => [true, [], false, false],
    'only a disabled public schema' => [true, ['a' => ['name' => 'Public Schema', 'isPublic' => true]], false, false],
    'an enabled public schema' => [true, ['a' => ['name' => 'Public Schema', 'isPublic' => true]], true, true],
    'a private schema' => [true, ['b' => ['name' => 'Front end', 'isPublic' => false]], false, true],
    'a private schema with gql.enabled false' => [false, ['b' => ['name' => 'Front end', 'isPublic' => false]], true, false],
]);

it('enables authenticated access with the API if a user group has the GraphQL permission', function (array $permissions, bool $apiEnabled, bool $expected): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->muteEvents = true;
    $projectConfig->set(ProjectConfig::PATH_USER_GROUPS, [
        'g1' => ['name' => 'Writers', 'handle' => 'writers', 'permissions' => ['accesscp']],
        'g2' => ['name' => 'Apps', 'handle' => 'apps', 'permissions' => $permissions],
    ]);
    $projectConfig->muteEvents = false;
    Cms::config()->gql->enabled = true;

    runAddGraphqlStatusAndEndpointMigration($apiEnabled ? ['b' => ['name' => 'Front end', 'isPublic' => false]] : []);

    expect($projectConfig->get(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled'))->toBe($expected);
})->with([
    'a group with the permission' => [['accessGraphql'], true, true],
    // Project config permissions are stored lowercase
    'a group with the lowercase permission' => [['accessgraphql'], true, true],
    'no group with the permission' => [['accessmcp'], true, false],
    'the API disabled' => [['accessGraphql'], false, false],
]);

it('takes the endpoint from a custom route to the GraphQL API', function (): void {
    Route::any('api', ApiController::class);
    Route::any('api/{version}', ApiController::class);

    expect(runAddGraphqlStatusAndEndpointMigration()[1])->toBe('/api');
});

it('takes the endpoint from a Craft 5 route, without its HTTP methods', function (string $pattern): void {
    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_14_000000_add_graphql_status_and_endpoint.php';

    expect((fn () => $this->findCraft5Route([$pattern => ['route' => 'graphql/api']]))->call($migration))->toBe('api');
})->with(['api', 'POST api', 'GET,POST api']);

it('defaults the endpoint to /graphql without a custom route', function (): void {
    expect(runAddGraphqlStatusAndEndpointMigration()[1])->toBe('/graphql');
});

it('keeps settings that another environment already migrated', function (): void {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.enabled', false);
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', '/custom');
    $projectConfig->set(ProjectConfig::PATH_CONFIG_MIGRATIONS, ['2026_12_14_000000_add_graphql_status_and_endpoint']);
    $projectConfig->saveModifiedConfigData();

    expect(runAddGraphqlStatusAndEndpointMigration(['b' => ['name' => 'Front end', 'isPublic' => false]]))
        ->toBe([false, '/custom']);
});
