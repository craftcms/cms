<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use Illuminate\Http\Request;
use Illuminate\Routing\Matching\ValidatorInterface;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Matches a route from Settings → Routes only if it’s the requested site’s first route for the request, so other
 * sites get Craft’s fallback route and each site keeps its routes’ sort order, and only if no endpoint route matches it.
 *
 * @internal
 *
 * @since 6.0.0
 */
class ProjectConfigRouteValidator implements ValidatorInterface
{
    /** Route defaults that mark endpoint routes: the MCP server's, the GraphQL API's, and their OAuth routes. */
    public const array ENDPOINT_MARKERS = ['mcp', 'graphql', 'oauthResource'];

    public function matches(Route $route, Request $request): bool
    {
        if ($route->getControllerClass() !== ProjectConfigRouteController::class) {
            return true;
        }

        try {
            $site = app(ResolveSite::class)->requestedSite($request);
        } catch (HttpExceptionInterface) {
            return false;
        }

        if ($site === null) {
            return false;
        }

        return (app(ProjectConfigRoutes::class)->match($request, $site->uid)[0] ?? null) === $route
            && ! $this->matchesEndpoint($request);
    }

    /**
     * Whether a route with one of the {@see ENDPOINT_MARKERS} defaults matches the request. Endpoints take precedence
     * over Settings → Routes routes whatever order they were registered in.
     */
    private function matchesEndpoint(Request $request): bool
    {
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if (
                array_any(self::ENDPOINT_MARKERS, fn (string $marker): bool => ! empty($route->defaults[$marker]))
                && $route->matches($request)
            ) {
                return true;
            }
        }

        return false;
    }
}
