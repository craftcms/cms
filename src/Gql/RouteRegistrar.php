<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateAccessToken;
use CraftCms\Cms\Gql\Http\Middleware\AuthenticateStatefulRequest;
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
    /** @var array{string|null, bool, bool}|null The endpoint the routes were registered for, or null if they haven’t been. */
    private ?array $registeredFor = null;

    public function __construct(
        private readonly Router $router,
        private readonly EndpointConflicts $conflicts,
        private readonly OAuthResources $resources,
    ) {}

    public function register(): void
    {
        $this->registeredFor = $this->endpoint(app(Settings::class));
        [$path, $endpointIsFree, $oauth] = $this->registeredFor;

        if ($path === null) {
            return;
        }

        if ($endpointIsFree) {
            // Without a control panel trigger, every request is a control panel request
            $cp = app(Settings::class)->isCpRoute() || trim((string) Cms::config()->routing->cpTrigger, '/') === '';

            // Access tokens are authenticated before the control panel and maintenance mode checks. Clients send
            // tokens rather than sessions, so the endpoint skips CSRF verification, except for requests from
            // stateful domains that use the session.
            $this->router->allowDuringMaintenance()
                ->name('craft.graphql.api')
                ->any($path, ApiController::class)
                ->middleware(['web', 'craft', $cp ? 'craft.cp' : 'craft.web', AuthenticateAccessToken::class, AuthenticateStatefulRequest::class])
                ->withoutMiddleware(PreventRequestForgery::class)
                ->defaults(Settings::ROUTE_MARKER, true);
        } else {
            Deprecator::log(
                'graphql.customRoute',
                "The GraphQL API’s endpoint, `/$path`, is routed to `".ApiController::class.'` by a custom route. Remove it, as Craft registers the endpoint itself.',
            );
        }

        if ($oauth) {
            $this->resources->routes('graphql');
        }
    }

    /**
     * Registers the routes again if the API’s endpoint has changed since they were registered, including when a route
     * that kept it from being registered has been added or removed.
     *
     * A long-lived worker, such as under Laravel Octane, keeps its router between requests, while the settings can be
     * changed by another worker or a command.
     */
    public function refresh(): void
    {
        // The settings are bound per request, but a worker's application can hold an instance from an earlier one
        app()->forgetInstance(Settings::class);

        if ($this->registeredFor === null || $this->registeredFor === $this->endpoint(app(Settings::class))) {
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

    /**
     * Returns the path to serve the API at, and whether Craft registers its route rather than a custom route.
     *
     * Also returns whether it registers the OAuth routes, which it does while authenticated access is enabled.
     *
     * @return array{string|null, bool, bool} The path is null when the API is disabled, or an existing route is at the
     *                                        endpoint or one of the OAuth routes' paths.
     */
    private function endpoint(Settings $settings): array
    {
        $path = trim($settings->route, '/');

        if (! $settings->enabled || $path === '') {
            return [null, false, false];
        }

        $endpointIsFree = $this->conflicts->find($path, Settings::ROUTE_MARKER, 'GraphQL', Router::$verbs) === null;
        $oauth = $settings->oauthEnabled();

        // Access tokens are unusable without the OAuth routes, so while they're accepted, an existing route at one of
        // their paths keeps the API unregistered rather than being replaced, as validation rejects that endpoint.
        if (
            (! $endpointIsFree && ! $this->hasCustomRoute($path)) ||
            ($oauth && $this->resources->conflict($settings->oauthResource(), Settings::ROUTE_MARKER) !== null)
        ) {
            return [null, false, false];
        }

        return [$path, $endpointIsFree, $oauth];
    }

    /** Whether a route outside Craft’s own sends the path to the GraphQL API. */
    private function hasCustomRoute(string $path): bool
    {
        return array_any(
            $this->conflicts->routesMatching([$path], EndpointConflicts::triggers()),
            fn (Route $route): bool => $route->uri() === $path && $route->getControllerClass() === ApiController::class,
        );
    }
}
