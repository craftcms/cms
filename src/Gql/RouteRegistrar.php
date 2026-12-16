<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateAccessToken;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Mcp\EndpointConflicts;
use CraftCms\Cms\Support\Facades\Deprecator;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;

/**
 * Registers the GraphQL API’s endpoint and OAuth routes while the API is enabled.
 *
 * @since 6.0.0
 */
#[Singleton]
class RouteRegistrar
{
    /** @var array{bool, string}|null The status and endpoint the routes were registered for, or null if they haven’t been. */
    private ?array $registeredFor = null;

    public function __construct(
        private readonly Router $router,
        private readonly EndpointConflicts $conflicts,
        private readonly OAuthResources $resources,
    ) {}

    public function register(): void
    {
        $settings = app(Settings::class);
        $this->registeredFor = [$settings->enabled, $settings->route];

        if (! $settings->enabled) {
            return;
        }

        $path = trim($settings->route, '/');

        if ($path === '') {
            return;
        }

        $endpointIsFree = $this->conflicts->find($path, Settings::ROUTE_MARKER, 'GraphQL', Router::$verbs) === null;
        $customRoute = ! $endpointIsFree && $this->hasCustomRoute($path);

        // Without its own route or a custom route to the API, the endpoint has nothing for OAuth clients to access.
        // The API is unusable without its OAuth routes, so an existing route at one of their paths keeps it unregistered
        // rather than being replaced.
        if (
            (! $endpointIsFree && ! $customRoute) ||
            $this->resources->conflict($settings->oauthResource(), Settings::ROUTE_MARKER) !== null
        ) {
            return;
        }

        if ($endpointIsFree) {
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
        } else {
            Deprecator::log(
                'graphql.customRoute',
                "The GraphQL API’s endpoint, `/$path`, is routed to `".ApiController::class.'` by a custom route. Remove it, as Craft registers the endpoint itself.',
            );
        }

        $this->resources->routes('graphql');
    }

    /**
     * Registers the routes again if the API’s status or endpoint has changed since they were registered.
     *
     * A long-lived worker, such as under Laravel Octane, keeps its router between requests, while the settings can be
     * changed by another worker or a command.
     */
    public function refresh(): void
    {
        // The settings are bound per request, but a worker's application can hold an instance from an earlier one
        app()->forgetInstance(Settings::class);
        $settings = app(Settings::class);

        if ($this->registeredFor === null || $this->registeredFor === [$settings->enabled, $settings->route]) {
            return;
        }

        // Every GraphQL route, including the OAuth ones, is named `craft.graphql.*`
        $routes = new RouteCollection;

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'craft.graphql.')) {
                $routes->add($route);
            }
        }

        $this->router->setRoutes($routes);
        $this->register();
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
