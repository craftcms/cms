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
        return $this->findIn($this->router->getRoutes()->getRoutes(), $endpoint, $marker, $label, $methods, $controller);
    }

    /**
     * Checks several endpoints against the same routes without rebuilding Laravel's cached routes for each check.
     *
     * @internal
     *
     * @param  Route[]  $routes
     * @param  list<string>  $methods
     * @param  class-string|null  $controller
     */
    public function findIn(array $routes, string $endpoint, string $marker = 'mcp', string $label = 'MCP', array $methods = self::Methods, ?string $controller = null): ?string
    {
        $paths = ['/'.trim($endpoint, '/')];
        $triggers = self::triggers();

        foreach ($routes as $route) {
            // Matched by the route's URI pattern, like Laravel's UriValidator, so routes with wildcards and trigger
            // placeholders count too. Static routes match before the endpoint's routes, so they would take its requests.
            // Settings → Routes routes yield to endpoints, through ProjectConfigRouteValidator.
            if (
                self::matchingPaths($route, $paths, $triggers) === []
                || $route->isFallback
                || ($route->defaults[$marker] ?? false) === true
                || $route->getControllerClass() === ProjectConfigRouteController::class
                || ($controller !== null && $route->getControllerClass() === $controller && ! str_starts_with((string) $route->getName(), 'craft.'))
                || $route->getDomain() !== null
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
     * The values of the trigger placeholders that route URIs can contain, for {@see matchingPaths()}.
     *
     * @return array<string, string>
     */
    public static function triggers(): array
    {
        $routing = Cms::config()->routing;

        return [
            '{cpTrigger}' => trim((string) $routing->cpTrigger, '/'),
            '{actionTrigger}' => trim($routing->actionTrigger, '/'),
        ];
    }

    /**
     * Returns the paths that the route's URI pattern matches, as Laravel's UriValidator checks them.
     *
     * Compiling a route's pattern is slow, and the endpoints check every route when they register, so routes whose URI
     * starts with other literal segments are ruled out first.
     *
     * @param  list<string>  $paths
     * @param  array<string, string>  $triggers  The trigger placeholders' values, from {@see triggers()}.
     * @return list<string>
     */
    public static function matchingPaths(Route $route, array $paths, array $triggers): array
    {
        $uri = strtr($route->uri(), $triggers);
        $parameter = strpos($uri, '{');
        // Only whole segments before the first parameter, as the separator before an optional one is optional too, so
        // `graphql.{format?}` matches `graphql`
        $literal = $parameter === false ? $uri : substr($uri, 0, (int) strrpos(substr($uri, 0, $parameter), '/'));
        $literal = trim($literal, '/');
        $matched = [];
        $regex = null;

        foreach ($paths as $path) {
            $trimmed = ltrim($path, '/');
            if (! str_starts_with($trimmed, $literal)) {
                continue;
            }

            $regex ??= $route->toSymfonyRoute()->compile()->getRegex();
            if (preg_match($regex, '/'.$trimmed) === 1) {
                $matched[] = $path;
            }
        }

        return $matched;
    }
}
