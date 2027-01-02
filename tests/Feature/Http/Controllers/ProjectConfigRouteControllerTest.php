<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Route\Data\Route as ProjectConfigRoute;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\View\Events\PageTemplateRendering;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

it('renders Settings → Routes Blade templates as Craft page templates', function (): void {
    $templates = dirname(__DIR__, 3).'/Support/templates';
    TemplateMode::set(TemplateMode::Site);
    Aliases::set('@templates', $templates);
    app(TemplateRoots::class)->register(TemplateMode::Site, '', $templates);
    view()->addLocation($templates);
    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: ['greetings/', ['slug', '[^\\/]+']], template: 'site-routes/_page'));
    app(ProjectConfigRoutes::class)->register();

    Event::listen(function (PageTemplateRendering $event): void {
        $event->variables['greeting'] = "Hello from {$event->template}";
    });

    $this->get('/greetings/bonjour')
        ->assertOk()
        ->assertSeeText('Hello from site-routes/_page bonjour');
});

it('creates no cached routes to register, refresh, and match Settings → Routes routes', function (): void {
    $counter = cacheRoutes();
    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: [['slug', '[^\\/]+']], template: 'catch-all'));

    app(ProjectConfigRoutes::class)->register();
    app(ProjectConfigRoutes::class)->refresh();
    $route = Route::getRoutes()->match(Request::create('/some-page'));

    // Only the fallback route, which Laravel matches before the routes added at runtime
    expect($route->getControllerClass())->toBe(ProjectConfigRouteController::class)
        ->and($counter->created)->toBe(1);
});
