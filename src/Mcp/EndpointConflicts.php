<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use Illuminate\Routing\Router;

/**
 * Finds routes that an MCP or GraphQL endpoint would conflict with.
 *
 * @since 6.0.0
 */
readonly class EndpointConflicts
{
    private const array Methods = ['GET', 'HEAD', 'DELETE', 'POST', 'OPTIONS'];

    public function __construct(private Router $router) {}

    /**
     * @param  string  $marker  The route default that marks the endpoint's own routes, which never conflict with it.
     * @param  string  $label  The endpoint's name in the message.
     * @param  list<string>  $methods  The methods the endpoint is registered for.
     * @param  class-string|null  $controller  A controller that custom routes, outside Craft's own, can send the endpoint's path to without conflicting with it.
     */
    public function find(string $endpoint, string $marker = 'mcp', string $label = 'MCP', array $methods = self::Methods, ?string $controller = null): ?string
    {
        $path = '/'.trim($endpoint, '/');

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            // Matched by the route's URI pattern, like Laravel's UriValidator, so routes with wildcards and trigger
            // placeholders count too. Static routes match before the endpoint's routes, so they would take its requests.
            // Settings → Routes routes yield to endpoints, through ProjectConfigRouteValidator.
            if (
                $route->isFallback
                || ($route->defaults[$marker] ?? false) === true
                || $route->getControllerClass() === ProjectConfigRouteController::class
                || ($controller !== null && $route->getControllerClass() === $controller && ! str_starts_with((string) $route->getName(), 'craft.'))
                || $route->getDomain() !== null
                || preg_match($route->toSymfonyRoute()->compile()->getRegex(), $path) !== 1
            ) {
                continue;
            }

            $shared = array_values(array_intersect($methods, $route->methods()));

            if ($shared !== []) {
                return sprintf(
                    'The %s endpoint [%s] conflicts with an existing [%s] route.',
                    $label,
                    $endpoint,
                    implode(', ', $shared),
                );
            }
        }

        return null;
    }
}
