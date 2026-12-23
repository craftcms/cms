<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Route\Data\Route as ProjectConfigRoute;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\View\Events\PageTemplateRendering;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Support\Facades\Event;

it('renders Settings → Routes Blade templates as Craft page templates', function () {
    $templates = dirname(__DIR__, 3).'/Support/templates';
    TemplateMode::set(TemplateMode::Site);
    Aliases::set('@templates', $templates);
    app(TemplateRoots::class)->register(TemplateMode::Site, '', $templates);
    view()->addLocation($templates);
    app(Routes::class)->saveRoute(new ProjectConfigRoute(uriParts: ['greetings/', ['slug', '[^\\/]+']], template: 'site-routes/_page'));
    app(ProjectConfigRoutes::class)->register();

    Event::listen(function (PageTemplateRendering $event) {
        $event->variables['greeting'] = "Hello from {$event->template}";
    });

    $this->get('/greetings/bonjour')
        ->assertOk()
        ->assertSeeText('Hello from site-routes/_page bonjour');
});
