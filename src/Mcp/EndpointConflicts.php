<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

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
     */
    public function find(string $endpoint, string $marker = 'mcp', string $label = 'MCP'): ?string
    {
        $path = trim($endpoint, '/');

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (
                $route->isFallback
                || ($route->defaults[$marker] ?? false) === true
                || $route->uri() !== $path
                || $route->getDomain() !== null
            ) {
                continue;
            }

            $methods = array_values(array_intersect(self::Methods, $route->methods()));

            if ($methods !== []) {
                return sprintf(
                    'The %s endpoint [%s] conflicts with an existing [%s] route.',
                    $label,
                    $endpoint,
                    implode(', ', $methods),
                );
            }
        }

        return null;
    }
}
