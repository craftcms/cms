<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Cms;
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
        $path = trim($endpoint, '/');

        // Control panel and action routes begin with placeholders for their fixed triggers
        $triggers = [
            '{cpTrigger}' => trim((string) Cms::config()->routing->cpTrigger, '/'),
            '{actionTrigger}' => trim(Cms::config()->routing->actionTrigger, '/'),
        ];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (
                $route->isFallback
                || ($route->defaults[$marker] ?? false) === true
                || ($controller !== null && $route->getControllerClass() === $controller && ! str_starts_with((string) $route->getName(), 'craft.'))
                || strtr($route->uri(), $triggers) !== $path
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
}
