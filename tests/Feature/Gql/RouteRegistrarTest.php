<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\RouteRegistrar;
use CraftCms\Cms\Gql\Settings;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Http\Controllers\Gql\IndexController;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Route\Data\Route as ProjectConfigRoute;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\Routes;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events\TickReceived;

use function Pest\Laravel\postJson;

it('follows the project config’s status and endpoint between operations', function (): void {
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

it('moves the OAuth routes with the endpoint in an Octane sandbox', function (): void {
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

it('moves the endpoint and OAuth routes for every later Octane operation', function (): void {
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
                $router->getRoutes()->match(Request::create('/api/graphql', 'POST'))->getName(),
                route('craft.graphql.api', absolute: false),
                route('craft.graphql.oauth.register', absolute: false),
            ];
        } finally {
            Container::setInstance($worker);
            $router->setContainer($worker);
        }
    };

    $projectConfig->set(ProjectConfig::PATH_GRAPHQL.'.route', '/api/graphql');
    $projectConfig->saveModifiedConfigData();

    $expected = ['craft.graphql.api', '/api/graphql', '/api/graphql/oauth/register'];
    expect($operation())->toBe($expected)
        ->and($operation())->toBe($expected);
});

it('leaves existing routes at its OAuth paths alone', function (string $method, string $uri): void {
    Route::match([$method], $uri, fn () => 'custom')->name('custom-oauth');
    enableGql(['route' => '/api']);

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(Route::getRoutes()->getByName('craft.graphql.oauth.authorize'))->toBeNull()
        ->and(Route::getRoutes()->match(Request::create("/$uri", $method))->getName())->toBe('custom-oauth')
        ->and(new Settings(['enabled' => true, 'authenticatedEnabled' => true, 'route' => '/api'])->validate())->toBeFalse()
        ->and(new Settings(['enabled' => false, 'authenticatedEnabled' => true, 'route' => '/api'])->validate())->toBeTrue()
        ->and(new Settings(['enabled' => true, 'authenticatedEnabled' => false, 'route' => '/api'])->validate())->toBeTrue();

    // Without authenticated access, the OAuth routes aren't registered, so they can't replace the existing route
    enableGql(['route' => '/api', 'authenticatedEnabled' => false]);

    expect(Route::getRoutes()->getByName('craft.graphql.api')?->uri())->toBe('api')
        ->and(Route::getRoutes()->getByName('craft.graphql.oauth.authorize'))->toBeNull()
        ->and(Route::getRoutes()->match(Request::create("/$uri", $method))->getName())->toBe('custom-oauth');
})->with([
    'authorization' => ['GET', 'api/oauth/authorize'],
    'registration' => ['POST', 'api/oauth/register'],
    'metadata' => ['GET', '.well-known/oauth-protected-resource/api'],
]);

it('leaves an existing route at its endpoint alone, whichever methods it takes', function (string $method): void {
    Route::match([$method], 'custom-endpoint', fn () => 'custom')->name('custom-endpoint');
    enableGql(['route' => '/custom-endpoint']);

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(Route::getRoutes()->getByName('custom-endpoint'))->not->toBeNull()
        ->and(new Settings(['enabled' => true, 'route' => '/custom-endpoint'])->validate())->toBeFalse()
        // The API can still be disabled, which leaves the endpoint unregistered
        ->and(new Settings(['enabled' => false, 'route' => '/custom-endpoint'])->validate())->toBeTrue();
})->with(['PUT', 'PATCH']);

it('leaves an existing route with an optional parameter at its endpoint alone', function (): void {
    // The separator before an optional parameter is optional too, so this route also matches `/graphql`
    Route::get('graphql.{format?}', fn () => 'custom')->name('custom-endpoint');
    enableGql();

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(new Settings(['enabled' => true, 'route' => '/graphql'])->validate())->toBeFalse();
});

it('rejects an endpoint that a control panel route already handles', function (): void {
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

    expect($cpTrigger)->not->toBe('')
        ->and(new Settings(['enabled' => true, 'route' => "/$cpTrigger/graphql/api"])->validate())->toBeFalse()
        // GraphQL's control panel index, whose `{cpTrigger}/graphql` path would take the endpoint's GET requests
        ->and(new Settings(['enabled' => true, 'route' => "/$cpTrigger/graphql"])->validate())->toBeFalse()
        ->and(new Settings(['enabled' => true, 'route' => "/$cpTrigger/graphql/api-v2"])->validate())->toBeTrue();
});

it('takes GET requests from the control panel’s GraphQL index at `/graphql` with cached routes', function (string $method): void {
    Cms::config()->routing->cpTrigger('');
    $router = app(Router::class);
    $router->setRoutes(new RouteCollection);
    require dirname(__DIR__, 3).'/routes/routes.php';
    $router->setCompiledRoutes($router->getRoutes()->compile());

    expect(Route::getRoutes())->toBeInstanceOf(CompiledRouteCollection::class)
        ->and(Route::getRoutes()->match(Request::create('/graphql', $method))->getControllerClass())->toBe(IndexController::class);

    app(RouteRegistrar::class)->register();

    expect(Route::getRoutes()->match(Request::create('/graphql', $method))->getName())->toBe('craft.graphql.api');
})->with(['GET', 'HEAD']);

it('takes precedence over Settings → Routes routes at its paths', function (bool $compiled): void {
    $routes = new RouteCollection;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with((string) $route->getName(), 'craft.graphql.')) {
            $routes->add($route);
        }
    }
    $compiled ? Route::setCompiledRoutes($routes->compile()) : Route::setRoutes($routes);

    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: [['slug', '[^\/]+']], template: 'catch-all'));
    app(ProjectConfigRoutes::class)->register();

    expect(new Settings(['enabled' => true, 'route' => '/graphql'])->validate())->toBeTrue();

    app(RouteRegistrar::class)->register();
    $assertGql = function (): void {
        foreach (['GET', 'POST'] as $method) {
            expect(Route::getRoutes()->match(Request::create('/graphql', $method))->getName())->toBe('craft.graphql.api');
        }
    };
    $assertGql();

    // Settings → Routes routes registered after the API's, including one at its exact path
    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: ['graphql/'], template: 'graphql-page'));
    app(ProjectConfigRoutes::class)->refresh();

    expect(collect(Route::getRoutes()->getRoutes())->last()->getControllerClass())->toBe(ProjectConfigRouteController::class);
    $assertGql();
})->with(['route collection' => [false], 'compiled route collection' => [true]]);

it('accepts the endpoint of a custom route to the API, which keeps serving it', function (): void {
    Route::any('legacy-api', ApiController::class)->name('legacy-api');
    enableGql(['route' => '/legacy-api']);

    expect(new Settings(['enabled' => true, 'route' => '/legacy-api'])->validate())->toBeTrue()
        ->and(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull()
        ->and(Route::getRoutes()->getByName('legacy-api'))->not->toBeNull();
});

it('registers its routes once an existing route at its endpoint is gone', function (): void {
    Route::post('custom-endpoint', fn () => 'custom')->name('custom-endpoint');
    enableGql(['route' => '/custom-endpoint']);
    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBeNull();

    // Removed by another worker or a command, as a project config route can be
    $routes = new RouteCollection;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if ($route->getName() !== 'custom-endpoint') {
            $routes->add($route);
        }
    }
    app(Router::class)->setRoutes($routes);
    app(RouteRegistrar::class)->refresh();

    expect(Route::getRoutes()->getByName('craft.graphql.api')?->uri())->toBe('custom-endpoint')
        ->and(Route::getRoutes()->getByName('craft.graphql.oauth.authorize'))->not->toBeNull();
});

it('only re-registers its routes when the settings change', function (): void {
    $registrar = app(RouteRegistrar::class);
    $route = Route::getRoutes()->getByName('craft.graphql.api');

    $registrar->refresh();

    expect(Route::getRoutes()->getByName('craft.graphql.api'))->toBe($route);
});

it('creates only the cached routes that could take its paths', function (bool $taken): void {
    if ($taken) {
        Route::post('graphql', fn () => 'custom');
    }

    $counter = cacheRoutes(fn (LaravelRoute $route): bool => ! str_starts_with((string) $route->getName(), 'craft.graphql.'));
    app(RouteRegistrar::class)->register();
    app(RouteRegistrar::class)->refresh();

    // Of more than 500 cached routes
    expect($counter->created)->toBeLessThan(5)
        ->and(Route::getRoutes()->getByName('craft.graphql.api') === null)->toBe($taken);
})->with(['free endpoint' => [false], 'endpoint taken by a cached route' => [true]]);
