<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events\TickReceived;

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

it('moves the endpoints and OAuth routes for every later Octane operation', function () {
    enableMcp();
    $projectConfig = app(ProjectConfig::class);
    $projectConfig->saveModifiedConfigData();
    $worker = app();
    $router = $worker->make(Router::class);

    // Like Octane, each operation runs in a clone of the worker's app, with its own URL generator, while the router
    // and the service providers stay the worker's
    $operation = function () use ($worker, $router): array {
        $sandbox = clone $worker;
        $sandbox->instance('url', clone $sandbox->make(UrlGenerator::class));
        $router->setContainer($sandbox);
        Container::setInstance($sandbox);

        try {
            app(PrepareCraftForNextOperation::class)->handle(new TickReceived($worker, $sandbox));

            return [
                $router->getRoutes()->match(Request::create('/api/mcp', 'POST'))->getName(),
                route('craft.mcp.server', absolute: false),
                route('craft.mcp.oauth.register', absolute: false),
            ];
        } finally {
            Container::setInstance($worker);
            $router->setContainer($worker);
        }
    };

    $projectConfig->set('mcp.route', '/api/mcp');
    $projectConfig->set('mcp.authorizationRoute', '/api/mcp/auth');
    $projectConfig->saveModifiedConfigData();

    $expected = ['craft.mcp.server', '/api/mcp', '/api/mcp/auth/oauth/register'];
    expect($operation())->toBe($expected)
        ->and($operation())->toBe($expected);
});

it('leaves existing routes at its OAuth paths alone', function (string $method, string $uri) {
    Route::match([$method], $uri, fn () => 'custom')->name('custom-oauth');
    enableMcp(['authorizationRoute' => '/api']);

    expect(Route::getRoutes()->getByName('craft.mcp.authorization'))->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.mcp.oauth.authorize'))->toBeNull()
        ->and(Route::getRoutes()->match(Request::create("/$uri", $method))->getName())->toBe('custom-oauth');
})->with([
    'authorization' => ['GET', 'api/oauth/authorize'],
    'registration' => ['POST', 'api/oauth/register'],
    'metadata' => ['GET', '.well-known/oauth-protected-resource/api'],
]);

it('leaves an existing route at the endpoint’s metadata path alone, keeping its other OAuth routes', function () {
    Route::get('.well-known/oauth-protected-resource/mcp', fn () => 'custom')->name('custom-oauth');
    enableMcp(['route' => '/mcp', 'authorizationRoute' => '/mcp/auth']);

    expect(Route::getRoutes()->getByName('craft.mcp.authorization'))->not->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.mcp.oauth.resource'))->not->toBeNull()
        ->and(Route::getRoutes()->match(Request::create('/.well-known/oauth-protected-resource/mcp'))->getName())->toBe('custom-oauth');
});

it('doesn’t publish metadata for an endpoint that another route serves', function () {
    Route::post('mcp', fn () => 'custom')->name('custom-mcp');
    enableMcp(['route' => '/mcp', 'authorizationRoute' => '/mcp/auth']);

    expect(Route::getRoutes()->getByName('craft.mcp.server'))->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.mcp.oauth.resource'))->not->toBeNull()
        ->and(Route::getRoutes()->match(Request::create('/.well-known/oauth-protected-resource/mcp'))->getName())->not->toStartWith('craft.mcp.');
});

it('only re-registers its routes when the endpoints change', function () {
    enableMcp();
    $route = Route::getRoutes()->getByName('craft.mcp.server');

    app(RouteRegistrar::class)->refresh();

    expect(Route::getRoutes()->getByName('craft.mcp.server'))->toBe($route);
});

it('creates only the cached routes that could take its paths', function (?string $taken) {
    enableMcp();

    if ($taken !== null) {
        Route::post($taken, fn () => 'custom');
    }

    $counter = cacheRoutes(fn (LaravelRoute $route): bool => ! str_starts_with((string) $route->getName(), 'craft.mcp.'));
    app(RouteRegistrar::class)->register();
    app(RouteRegistrar::class)->refresh();

    // Of more than 500 cached routes
    expect($counter->created)->toBeLessThan(5)
        ->and(Route::getRoutes()->getByName('craft.mcp.server') === null)->toBe($taken === 'mcp')
        ->and(Route::getRoutes()->getByName('craft.mcp.oauth.register') === null)->toBe($taken === 'mcp/auth/oauth/register');
})->with([
    'free endpoints' => [null],
    'endpoint taken by a cached route' => ['mcp'],
    'OAuth path taken by a cached route' => ['mcp/auth/oauth/register'],
]);
