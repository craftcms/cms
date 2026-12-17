<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use Illuminate\Routing\Router;

/**
 * Finds routes that an MCP endpoint would conflict with.
 *
 * @since 6.0.0
 */
readonly class EndpointConflicts
{
    private const array Methods = ['GET', 'HEAD', 'DELETE', 'POST', 'OPTIONS'];

    public function __construct(private Router $router) {}

    public function find(string $endpoint): ?string
    {
        $path = '/'.trim($endpoint, '/');

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            // Matched by the route's URI pattern, like Laravel's UriValidator, so routes with wildcards and trigger
            // placeholders count too. Static routes match before the endpoint's routes, so they would take its requests.
            // Settings → Routes routes yield to endpoints, through ProjectConfigRouteValidator.
            if (
                $route->isFallback
                || ($route->defaults['mcp'] ?? false) === true
                || $route->getControllerClass() === ProjectConfigRouteController::class
                || $route->getDomain() !== null
                || preg_match($route->toSymfonyRoute()->compile()->getRegex(), $path) !== 1
            ) {
                continue;
            }

            $methods = array_values(array_intersect(self::Methods, $route->methods()));

            if ($methods !== []) {
                return sprintf(
                    'The MCP endpoint [%s] conflicts with an existing [%s] route.',
                    $endpoint,
                    implode(', ', $methods),
                );
            }
        }

        return null;
    }
}
