<?php

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\LoginRateLimiter;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\Controllers\Auth\OAuthController;
use CraftCms\Cms\Http\Controllers\Auth\SetPasswordController;
use CraftCms\Cms\Http\Controllers\Auth\TwoFactorAuthenticationController;
use CraftCms\Cms\Http\Controllers\Auth\VerifyEmailController;
use CraftCms\Cms\Http\Controllers\SiteRouteController;
use CraftCms\Cms\Http\Middleware\EnforceLicenses;
use CraftCms\Cms\Http\Middleware\EnsureTwoFactorChallengeIsRecent;
use CraftCms\Cms\Http\Middleware\RequireEdition;
use CraftCms\Cms\Route\Routes as CraftRoutes;
use CraftCms\Cms\Site\Sites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Route;

$routes = app(CraftRoutes::class);

if (Edition::get()->registersFrontendUserRoutes()) {
    if (Cms::config()->routing->getLoginPath() !== false) {
        Route::allowDuringMaintenance()->get(CpAuthPath::TwoFactorChallenge->value, [TwoFactorAuthenticationController::class, 'showForm'])
            ->middleware(EnsureTwoFactorChallengeIsRecent::class);
    }

    /*
     * These paths can be localized per site, so a route is registered for every
     * site's value. Changing them requires re-running `route:cache` on installs
     * that cache routes.
     */
    if (Cms::isInstalled()) {
        foreach ($routes->localizedConfigPaths('getLoginPath') as $path) {
            Route::allowDuringMaintenance()->get($path, [LoginController::class, 'showLogin']);
            Route::allowDuringMaintenance()->post($path, [LoginController::class, 'attemptLogin'])
                ->middleware('throttle:'.LoginRateLimiter::NAME)
                ->allowDuring2faSetup();
        }

        foreach ($routes->localizedConfigPaths('getVerifyEmailPath') as $path) {
            Route::allowDuringMaintenance()->allowDuring2faSetup()->get($path, [VerifyEmailController::class, 'show']);
            Route::allowDuringMaintenance()->allowDuring2faSetup()->post($path, [VerifyEmailController::class, 'store']);
        }

        foreach ($routes->localizedConfigPaths('getSetPasswordPath') as $path) {
            Route::allowDuringMaintenance()->allowDuring2faSetup()->get($path, [SetPasswordController::class, 'show']);
            Route::allowDuringMaintenance()->allowDuring2faSetup()->post($path, [SetPasswordController::class, 'store']);
        }

        foreach ($routes->localizedConfigPaths('getLogoutPath') as $path) {
            Route::allowDuringMaintenance()->match(['get', 'post'], $path, [LoginController::class, 'logout'])->allowDuring2faSetup();
        }
    }
}

if (OAuth::isAvailable()) {
    Route::allowDuringMaintenance()->allowDuring2faSetup()->middleware([RequireEdition::class.':'.Edition::Pro->value])->group(function () use ($routes): void {
        Route::get('oauth/{provider}/redirect', [OAuthController::class, 'redirect'])->name('oauth.redirect');
        Route::get('oauth/{provider}/callback', [OAuthController::class, 'callback'])->name('oauth.callback');

        Route::prefix($routes->cpTriggerRoutePrefix())->middleware('craft.cp')->group(function (): void {
            Route::get('oauth/{provider}/redirect', [OAuthController::class, 'redirect']);
            // Like the site callback, skip the licensing screen, whose wait could outlast the authorization code
            Route::get('oauth/{provider}/callback', [OAuthController::class, 'callback'])->withoutMiddleware(EnforceLicenses::class);
        });
    });
}

if (Cms::config()->routing->setPasswordRequestPath !== null) {
    Route::allowDuringMaintenance()->rootOnly()->get('.well-known/change-password', function (Sites $sites): Redirector|RedirectResponse {
        $uri = Cms::config()->routing->getSetPasswordRequestPath($sites->getCurrentSite()->handle);

        abort_if($uri === null, 404);

        return redirect($uri);
    });
}

// Signals support for passkeys without leaking the CP URL, per https://www.w3.org/TR/passkey-endpoints/.
Route::rootOnly()->get('.well-known/passkey-endpoints', fn (): JsonResponse => new JsonResponse((object) []));

// Route::fallback() only registers GET/HEAD by default
Route::any('{fallbackPlaceholder}', SiteRouteController::class)
    ->where('fallbackPlaceholder', '.*')
    ->fallback()
    ->name('siteFallback');
