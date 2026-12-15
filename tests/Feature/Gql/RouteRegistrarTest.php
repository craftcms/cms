<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\RouteRegistrar;
use CraftCms\Cms\Gql\Settings;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\postJson;

it('follows the project config’s status and endpoint between operations', function () {
    $projectConfig = app(ProjectConfig::class);
    $graphqlRoutes = fn (): array => collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->getName() === 'craft.graphql.api')
        ->map(fn ($route) => $route->uri())
        ->values()
        ->all();

    // Saved, since each operation starts by loading the project config again
    $projectConfig->saveModifiedConfigData();
    expect($graphqlRoutes())->toBe(['graphql']);

    // Another worker or a command changes the endpoint, so the project config changes without this worker's routes
    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', '/api/graphql');
    $projectConfig->saveModifiedConfigData();
    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($graphqlRoutes())->toBe(['api/graphql'])
        ->and(route('craft.graphql.api', absolute: false))->toBe('/api/graphql')
        ->and(app(Settings::class)->route)->toBe('/api/graphql');
    postJson('/graphql', ['query' => '{ ping }'])->assertNotFound();

    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.enabled', false);
    $projectConfig->saveModifiedConfigData();
    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($graphqlRoutes())->toBe([])
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getName(), 'craft.graphql.')))->toBeEmpty();
});

it('moves the OAuth routes with the endpoint in an Octane sandbox', function () {
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->saveModifiedConfigData();
    $worker = app();

    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', '/api/graphql');
    $projectConfig->saveModifiedConfigData();

    // Octane handles each request in a clone of the worker's application, while service providers keep the worker's
    $sandbox = clone $worker;
    Container::setInstance($sandbox);

    try {
        app(PrepareCraftForNextOperation::class)->prepare($sandbox);
    } finally {
        Container::setInstance($worker);
    }

    expect(route('craft.graphql.api', absolute: false))->toBe('/api/graphql')
        ->and(route('craft.graphql.oauth.register', absolute: false))->toBe('/api/graphql/oauth/register');
});

it('leaves an existing route at its endpoint alone, whichever methods it takes', function (string $method) {
    Route::match([$method], 'custom-endpoint', fn () => 'custom')->name('custom-endpoint');
    enableGql(['route' => '/custom-endpoint']);

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(Route::getRoutes()->getByName('custom-endpoint'))->not->toBeNull()
        ->and(new Settings(['enabled' => true, 'route' => '/custom-endpoint'])->validate())->toBeFalse();
})->with(['PUT', 'PATCH']);

it('rejects an endpoint that a control panel route already handles', function () {
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

    expect($cpTrigger)->not->toBe('')
        ->and(new Settings(['enabled' => true, 'route' => "/$cpTrigger/graphql/api"])->validate())->toBeFalse()
        ->and(new Settings(['enabled' => true, 'route' => "/$cpTrigger/graphql/api-v2"])->validate())->toBeTrue();
});

it('accepts the endpoint of a custom route to the API, which keeps serving it', function () {
    Route::any('legacy-api', ApiController::class)->name('legacy-api');
    enableGql(['route' => '/legacy-api']);

    expect(new Settings(['enabled' => true, 'route' => '/legacy-api'])->validate())->toBeTrue()
        ->and(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(Route::getRoutes()->getByName('legacy-api'))->not->toBeNull();
});

it('only re-registers its routes when the settings change', function () {
    $registrar = app(RouteRegistrar::class);
    $route = Route::getRoutes()->getByName('craft.graphql.api');

    $registrar->refresh();

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBe($route);
});
