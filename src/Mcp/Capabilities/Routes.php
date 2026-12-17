<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Route\Data\Route;
use CraftCms\Cms\Route\Exceptions\InvalidRouteException;
use CraftCms\Cms\Route\Routes as RouteService;
use CraftCms\Cms\Support\Arr;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * @since 6.0.0
 */
readonly class Routes
{
    private const array UriPartSchema = [
        'anyOf' => [
            ['type' => 'string'],
            [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'minItems' => 2,
                'maxItems' => 2,
            ],
        ],
    ];

    public function __construct(private RouteService $routes) {}

    /** @return array{count: int, routes: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $routes = $this->routes
            ->getProjectConfigRoutes()
            ->map($this->serialize(...))
            ->values();

        return [
            'count' => $routes->count(),
            'routes' => $routes->all(),
        ];
    }

    /**
     * @param  string|null  $uid  Route UID.
     * @param  string|null  $uri  Computed route URI, such as blog/{slug}.
     * @return array{route: array<string, mixed>}
     */
    #[RequiresAdmin]
    public function get(
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $uri = null,
    ): array {
        if (count(Arr::whereNotNull([$uid, $uri])) !== 1) {
            throw new ToolCallException('Provide exactly one of: uid, uri.');
        }

        $route = $this->find($uid, $uri);

        if (! $route) {
            throw new ToolCallException('Route not found.');
        }

        return ['route' => $this->serialize($route)];
    }

    /**
     * @param  list<string|array{0: string, 1: string}>  $uriParts  Literal strings and [name, regex] parameter tuples.
     * @param  string  $template  Template path this route should render. Required unless `route` is given.
     * @param  string|null  $siteUid  Optional site UID this route is limited to.
     * @param  string|null  $route  Controller action this route should call instead of rendering a template, such as App\Http\Controllers\BlogController@archive.
     * @return array{route: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function create(
        #[Schema(items: self::UriPartSchema)]
        array $uriParts,
        string $template = '',
        #[Schema(format: 'uuid')]
        ?string $siteUid = null,
        ?string $route = null,
    ): array {
        $route = new Route($uriParts, $template, $siteUid, route: $route);

        try {
            $route->uid = $this->routes->saveRoute($route);
        } catch (InvalidRouteException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        return ['route' => $this->serialize($route)];
    }

    /**
     * @param  string|null  $uid  Route UID.
     * @param  string|null  $uri  Computed route URI, such as blog/{slug}.
     * @param  list<string|array{0: string, 1: string}>  $uriParts  Literal strings and [name, regex] parameter tuples.
     * @param  string  $template  Template path this route should render. Clears `route`.
     * @param  string|null  $siteUid  Optional site UID this route is limited to.
     * @param  string|null  $route  Controller action this route should call instead of rendering a template, such as App\Http\Controllers\BlogController@archive.
     * @return array{route: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function update(
        RequestContext $context,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $uri = null,
        #[Schema(items: self::UriPartSchema)]
        array $uriParts = [],
        string $template = '',
        #[Schema(format: 'uuid')]
        ?string $siteUid = null,
        ?string $route = null,
    ): array {
        $existing = $this->find($uid, $uri);

        if (! $existing) {
            throw new ToolCallException('Route not found.');
        }

        $request = $context->getRequest();
        assert($request instanceof CallToolRequest);
        $setsTemplate = Arr::has($request->arguments, 'template');

        $route = new Route(
            uriParts: Arr::get($request->arguments, 'uriParts', $existing->uriParts),
            template: Arr::get($request->arguments, 'template', $existing->template),
            siteUid: Arr::get($request->arguments, 'siteUid', $existing->siteUid),
            uid: $existing->uid,
            sortOrder: $existing->sortOrder,
            route: Arr::get($request->arguments, 'route', $setsTemplate ? null : $existing->route),
        );

        try {
            $route->uid = $this->routes->saveRoute($route);
        } catch (InvalidRouteException $exception) {
            throw new ToolCallException($exception->getMessage(), previous: $exception);
        }

        return ['route' => $this->serialize($route)];
    }

    /**
     * @param  string|null  $uid  Route UID.
     * @param  string|null  $uri  Computed route URI, such as blog/{slug}.
     * @return array{deleted: true}
     */
    #[RequiresAdminChanges]
    public function delete(
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $uri = null,
    ): array {
        $route = $this->find($uid, $uri);

        if (! $route?->uid) {
            throw new ToolCallException('Route not found.');
        }

        if (! $this->routes->deleteRouteByUid($route->uid)) {
            throw new ToolCallException('Route could not be deleted.');
        }

        return ['deleted' => true];
    }

    private function find(?string $uid, ?string $uri): ?Route
    {
        $route = $this->routes
            ->getProjectConfigRoutes()
            ->first(static fn (Route $route): bool => $uid !== null
                ? $route->uid === $uid
                : $uri !== null && $route->getUri() === $uri);

        return $route instanceof Route ? $route : null;
    }

    /** @return array<string, mixed> */
    private function serialize(Route $route): array
    {
        return [
            'uid' => $route->uid,
            'uri' => $route->getUri(),
            'sortOrder' => $route->sortOrder,
            ...$route->configData(),
        ];
    }
}
