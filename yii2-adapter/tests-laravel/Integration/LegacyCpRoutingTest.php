<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

uses(DatabaseTestCase::class);

it('serves control panel routes registered at runtime ahead of the legacy control panel route', function(?string $cpTrigger, bool $cached): void {
    $originalCpTrigger = Cms::config()->routing->cpTrigger;
    Cms::config()->routing->cpTrigger = $cpTrigger;

    try {
        $routes = new RouteCollection();
        Route::setRoutes($routes);
        app('url')->setRoutes($routes);
        Route::group([], dirname((new ReflectionClass(Cms::class))->getFileName(), 2) . '/routes/routes.php');
        Route::group([], dirname(__DIR__, 2) . '/routes/web.php');

        $prefix = $cpTrigger === null ? '' : "/$cpTrigger";
        app(ProjectConfig::class)->set('mcp', [
            'enabled' => true,
            'route' => "$prefix/mcp",
            'authorizationRoute' => "$prefix/mcp/auth",
        ]);
        app()->forgetInstance(Settings::class);

        if ($cached) {
            $routes->refreshNameLookups();
            Route::setCompiledRoutes($routes->compile());
            app()->instance('routes.cached', true);
        }

        app(RouteRegistrar::class)->register();

        $this->get("$prefix/mcp", ['Accept' => 'text/html'])->assertOk();
        $this->get("$prefix/legacy-plugin-page")->assertRedirectContains("$prefix/login");
    } finally {
        Cms::config()->routing->cpTrigger = $originalCpTrigger;
    }
})->with([
    'control panel trigger' => 'admin',
    'no control panel trigger' => null,
])->with([
    'uncached routes' => false,
    'cached routes' => true,
]);
