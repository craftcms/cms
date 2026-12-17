<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use Illuminate\Routing\Route;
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
                || ! self::matchesPath($route, $path)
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

    /**
     * Whether the route's URI pattern matches the path, as Laravel's UriValidator checks it.
     *
     * Compiling a route's pattern is slow, and the endpoints check every route when they register, so routes whose URI
     * starts with other literal text are ruled out first.
     */
    public static function matchesPath(Route $route, string $path): bool
    {
        $uri = strtr($route->uri(), [
            '{cpTrigger}' => trim((string) Cms::config()->routing->cpTrigger, '/'),
            '{actionTrigger}' => trim(Cms::config()->routing->actionTrigger, '/'),
        ]);
        $parameter = strpos($uri, '{');
        $literal = trim($parameter === false ? $uri : substr($uri, 0, $parameter), '/');

        return str_starts_with(ltrim($path, '/'), $literal)
            && preg_match($route->toSymfonyRoute()->compile()->getRegex(), '/'.ltrim($path, '/')) === 1;
    }
}
