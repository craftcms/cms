<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Middleware\PreventRequestsDuringMaintenance;
use CraftCms\Cms\Http\Middleware\RequireAdminChanges;
use CraftCms\Cms\Http\Middleware\SendBroadcasts;
use CraftCms\Cms\Http\Middleware\StartSessionWithoutPersistence;
use CraftCms\Cms\Route\Routes as CraftRoutes;
use CraftCms\Yii2Adapter\Http\FallbackTransformController;
use CraftCms\Yii2Adapter\Http\LegacyMiddleware;
use CraftCms\Yii2Adapter\Http\LooseEndsController;
use CraftCms\Yii2Adapter\Http\SavePluginSettingsController;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$routes = app(CraftRoutes::class);
$sharedActionRouteGroups = $routes->actionTriggerRoutePrefix() === $routes->cpActionTriggerRoutePrefix()
    ? [[$routes->cpActionTriggerRoutePrefix(), ['web', 'craft.cp']]]
    : [
        [$routes->actionTriggerRoutePrefix(), ['craft.web']],
        [$routes->cpActionTriggerRoutePrefix(), ['web', 'craft.cp']],
    ];

foreach ($sharedActionRouteGroups as [$prefix, $middleware]) {
    // Like `assets/generate-transform`, so the public image isn't sent with the session cookie.
    Route::middleware(['web', 'craft', ...$middleware])
        ->prefix($prefix)
        ->get('assets/generate-fallback-transform', FallbackTransformController::class)
        ->metadata([StartSessionWithoutPersistence::NEVER_SAVE => true])
        ->middleware(StartSessionWithoutPersistence::class)
        ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, SendBroadcasts::class]);
}

Route::middleware(['web', 'craft', 'craft.cp', 'auth', 'can:accessCp'])
    ->prefix($routes->cpTriggerRoutePrefix())
    ->post('utilities/yii2-loose-ends/usages/{id}/resolve', [LooseEndsController::class, 'resolve'])
    ->whereNumber('id')
    ->name('craft.cp.utilities.yii2-loose-ends.resolve');

Route::middleware(['web', 'craft', 'craft.cp', 'auth', 'can:accessCp'])
    ->prefix($routes->cpTriggerRoutePrefix())
    ->post('utilities/yii2-loose-ends/fix', [LooseEndsController::class, 'fix'])
    ->name('craft.cp.utilities.yii2-loose-ends.fix');

Route::middleware([
    'web',
    'craft',
    'craft.cp',
    'auth',
    'can:accessCp',
    RequireAdminChanges::class,
])
    ->prefix($routes->cpActionTriggerRoutePrefix())
    ->post('plugins/save-plugin-settings', SavePluginSettingsController::class);

foreach ($sharedActionRouteGroups as [$prefix, $middleware]) {
    Route::middleware([
        'craft',
        ...$middleware,
        LegacyMiddleware::class,
    ])
        ->name(in_array('craft.cp', $middleware, true) ? 'craft.cp.legacy.action' : 'craft.legacy.action')
        ->prefix($prefix)
        ->any('{any}', fn() => abort(404))
        ->withoutMiddleware(PreventRequestsDuringMaintenance::class)
        ->where('any', '.*');
}

/**
 * Register the remaining legacy CP routes after the CMS package's
 * fixed routes. Site URL rules are resolved by the adapter's site fallback
 * middleware.
 *
 * The CP catch-all is registered inside the `craft.cp` middleware group
 * with a `craft.cp.*` route name so HandleTemplateRequest will fall back
 * to rendering CP templates (e.g. plugin nav links pointing at paths the
 * plugin only ships templates for).
 *
 * It's a fallback route, so routes registered at runtime, such as MCP
 * endpoints in the control panel, take precedence over it even when routes
 * are cached. The site fallback route comes first and matches every path, so
 * it's kept off control panel paths.
 */
$cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
Route::middleware([
    'web',
    'craft',
    'craft.cp',
    'auth',
    'can:accessCp',
    LegacyMiddleware::class,
])
    ->name('craft.cp.legacy')
    ->prefix($cpTrigger)
    ->any('{any}', fn() => abort(404))
    ->where('any', '.*')
    ->fallback();

// Without a CP trigger, the legacy CP route takes every path, so the site fallback route matches none.
Route::getRoutes()->refreshNameLookups();
Route::getRoutes()->getByName('craft.siteFallback')
    ?->where('fallbackPlaceholder', '(?!' . ($cpTrigger === '' ? '' : preg_quote($cpTrigger, '#') . '/') . ').*');
