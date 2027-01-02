<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\AuthenticateCraftSession;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\Middleware\PreventStaleDatabaseReads;
use CraftCms\Cms\Http\Middleware\UseCraftAuthGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;

it('registers cache collection and stale read prevention on the Craft group rather than globally', function (): void {
    $router = app(Router::class);

    expect(app(Kernel::class)->getGlobalMiddleware())
        ->not->toContain(CollectCacheDependencies::class)
        ->not->toContain(PreventStaleDatabaseReads::class)
        ->and($router->getMiddlewareGroups()['craft'])->toMatchArray([
            CollectCacheDependencies::class,
            UseCraftAuthGuard::class,
            PreventStaleDatabaseReads::class,
        ])
        ->and($router->getMiddlewareGroups()['craft.web'])->toContain(AuthenticateCraftSession::class);
});
