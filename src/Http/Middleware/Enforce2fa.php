<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Inertia\Inertia;

use function CraftCms\Cms\t;

/**
 * Shows the two-step verification setup screen to signed-in users who must use
 * two-step verification but haven't set up a method yet.
 *
 * Routes those users need in order to sign in, verify their identity, set up a
 * method, or sign out opt out with `Route::allowDuring2faSetup()`.
 *
 * @since 6.0.0
 */
readonly class Enforce2fa
{
    /**
     * The route metadata key set by `allowDuring2faSetup()`.
     */
    public const string METADATA = 'craft.allowDuring2faSetup';

    public function __construct(
        private GeneralConfig $generalConfig,
        private AuthMethods $auth,
    ) {}

    /**
     * Registers the `allowDuring2faSetup()` macro on the router, route registrars, and routes.
     *
     * The macro tags routes with metadata, so they can be listed, and removes this
     * middleware from them.
     */
    public static function registerRouteMacro(): void
    {
        $metadata = self::METADATA;

        Router::macro('allowDuring2faSetup', function () use ($metadata): RouteRegistrar {
            /** @var Router $this */
            return new RouteRegistrar($this)
                ->metadata([$metadata => true])
                ->withoutMiddleware(Enforce2fa::class);
        });

        RouteRegistrar::macro('allowDuring2faSetup', function () use ($metadata): RouteRegistrar {
            /** @var RouteRegistrar $this */
            return $this
                ->metadata([$metadata => true])
                ->withoutMiddleware(Enforce2fa::class);
        });

        Route::macro('allowDuring2faSetup', function () use ($metadata): Route {
            /** @var Route $this */
            return $this
                ->metadata([$metadata => true])
                ->withoutMiddleware(Enforce2fa::class);
        });
    }

    public function handle(Request $request, Closure $next): mixed
    {
        // Action requests pass through, so the setup screen can reach the
        // endpoints it needs to set up a method.
        if ($this->generalConfig->security->disable2fa || $request->isActionRequest()) {
            return $next($request);
        }

        if (! $user = $request->craftUser()) {
            return $next($request);
        }

        /** @var User $user */
        if ($this->auth->is2faRequired($user) && ! $this->auth->hasActiveMethod($user)) {
            // Users without control panel access set up two-step verification on the front end
            abort_if($request->isCpRequest() && ! $user->can('accessCp'), 403);

            // The setup screen is a full document outside the Inertia shell, so an
            // Inertia visit (such as My Account reloading its props after the last
            // method is removed) has to load it as a real page for its scripts to run.
            if ($request->inertia()) {
                return Inertia::location($request->fullUrl());
            }

            if ($request->expectsJson()) {
                return new JsonResponse([
                    'message' => t('Your account requires two-step verification. Set it up before proceeding.'),
                ], 403);
            }

            TemplateMode::set(TemplateMode::Cp);

            $response = response()->view('_special/setup-2fa');
            ResponseHeaders::setNoCacheHeaders($response);

            return $response;
        }

        return $next($request);
    }
}
