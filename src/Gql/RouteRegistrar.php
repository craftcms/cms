<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateAccessToken;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Mcp\EndpointConflicts;
use CraftCms\Cms\Support\Facades\Deprecator;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Registers the GraphQL API’s endpoint and OAuth routes while the API is enabled.
 *
 * @since 6.0.0
 */
readonly class RouteRegistrar
{
    public function __construct(
        private Router $router,
        private EndpointConflicts $conflicts,
        private OAuthResources $resources,
    ) {}

    public function register(): void
    {
        $settings = app(Settings::class);

        if (! $settings->enabled) {
            return;
        }

        $path = trim($settings->route, '/');

        if ($path !== '' && $this->conflicts->find($path, Settings::ROUTE_MARKER, 'GraphQL') === null) {
            // Without a control panel trigger, every request is a control panel request
            $cp = $settings->isCpRoute() || trim((string) Cms::config()->routing->cpTrigger, '/') === '';

            // Access tokens are authenticated before the control panel and maintenance mode checks. Clients send
            // tokens rather than sessions, so the endpoint skips CSRF verification.
            $this->router->allowDuringMaintenance()
                ->name('craft.graphql.api')
                ->any($path, ApiController::class)
                ->middleware(['web', 'craft', $cp ? 'craft.cp' : 'craft.web', AuthenticateAccessToken::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->defaults(Settings::ROUTE_MARKER, true);
        } elseif ($path !== '' && $this->hasCustomRoute($path)) {
            Deprecator::log(
                'graphql.customRoute',
                "The GraphQL API’s endpoint, `/$path`, is routed to `".ApiController::class.'` by a custom route. Remove it, as Craft registers the endpoint itself.',
            );
        }

        $this->resources->routes('graphql');
    }

    /** Whether a route outside Craft’s own sends the path to the GraphQL API. */
    private function hasCustomRoute(string $path): bool
    {
        return array_any(
            $this->router->getRoutes()->getRoutes(),
            fn (Route $route): bool => $route->uri() === $path && $route->getControllerClass() === ApiController::class,
        );
    }
}
