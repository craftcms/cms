<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Container\Container;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

it('follows the project config’s servers and endpoints between operations', function () {
    enableMcp();
    $projectConfig = app(ProjectConfig::class);
    $mcpRoutes = fn (): array => collect(Route::getRoutes()->getRoutes())
        ->filter(fn (LaravelRoute $route): bool => ($route->defaults['mcp'] ?? false) === true)
        ->map(fn (LaravelRoute $route): string => implode('|', $route->methods()).' '.$route->uri())
        ->sort()
        ->values()
        ->all();

    // Saved, since each operation starts by loading the project config again
    $projectConfig->saveModifiedConfigData();
    expect($mcpRoutes())->toContain('POST|DELETE mcp', 'OPTIONS mcp');

    // Another worker or a command changes the endpoint, so the project config changes without this worker's routes
    $projectConfig->set('mcp.route', '/api/mcp');
    $projectConfig->set('mcp.publicEnabled', true);
    $projectConfig->set('mcp.publicRoute', '/public-mcp');
    $projectConfig->saveModifiedConfigData();
    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($mcpRoutes())->toContain('POST|DELETE api/mcp', 'OPTIONS api/mcp', 'POST|DELETE public-mcp', 'OPTIONS public-mcp')
        ->not->toContain('POST|DELETE mcp', 'OPTIONS mcp')
        ->and(route('craft.mcp.server', absolute: false))->toBe('/api/mcp')
        ->and(route('craft.mcp.public', absolute: false))->toBe('/public-mcp');

    $projectConfig->set('mcp.enabled', false);
    $projectConfig->set('mcp.publicEnabled', false);
    $projectConfig->saveModifiedConfigData();
    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($mcpRoutes())->toBe([])
        ->and(Route::getRoutes()->getByName('craft.mcp.server'))->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.mcp.oauth.register'))->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.mcp.stdio.uploads.status'))->not->toBeNull();
});

it('moves the OAuth routes with the authorization endpoint in an Octane sandbox', function () {
    enableMcp();
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->saveModifiedConfigData();
    $worker = app();

    $projectConfig->set('mcp.authorizationRoute', '/mcp/oauth-server');
    $projectConfig->saveModifiedConfigData();

    // Octane handles each request in a clone of the worker's application, while service providers keep the worker's
    $sandbox = clone $worker;
    Container::setInstance($sandbox);

    try {
        app(PrepareCraftForNextOperation::class)->prepare($sandbox);
    } finally {
        Container::setInstance($worker);
    }

    expect(route('craft.mcp.authorization', absolute: false))->toBe('/mcp/oauth-server')
        ->and(route('craft.mcp.oauth.register', absolute: false))->toBe('/mcp/oauth-server/oauth/register');
});

it('only re-registers its routes when the endpoints change', function () {
    enableMcp();
    $route = Route::getRoutes()->getByName('craft.mcp.server');

    app(RouteRegistrar::class)->refresh();

    expect(Route::getRoutes()->getByName('craft.mcp.server'))->toBe($route);
});
