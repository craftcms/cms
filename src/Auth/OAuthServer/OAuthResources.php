<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\OAuthServer;

use Closure;
use CraftCms\Cms\Auth\OAuthServer\Http\Controllers\ApproveAuthorizationController;
use CraftCms\Cms\Auth\OAuthServer\Http\Controllers\AuthorizationController;
use CraftCms\Cms\Auth\OAuthServer\Http\Controllers\MetadataController;
use CraftCms\Cms\Auth\OAuthServer\Http\Controllers\RegisterClientController;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Http\Middleware\AuthorizeCpRequests;
use CraftCms\Cms\Http\Middleware\EnsureInstalled;
use CraftCms\Cms\Http\Middleware\HandleInertiaRequests;
use CraftCms\Cms\Http\Middleware\PreventResponseCachingByDefault;
use CraftCms\Cms\Http\Middleware\PreventStaleDatabaseReads;
use CraftCms\Cms\Mcp\EndpointConflicts;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Laravel\Passport\Passport;

/**
 * The APIs that OAuth clients can register for and request access to.
 *
 * Each API registers a factory that returns its {@see OAuthResource}, and its OAuth routes with {@see routes()}:
 *
 * ```php
 * use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
 * use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
 *
 * public function boot(OAuthResources $resources): void
 * {
 *     $resources->register('my-plugin', fn () => new OAuthResource(
 *         handle: 'my-plugin',
 *         levels: [
 *             'my-plugin:read' => ['label' => 'Read only', 'description' => 'View widgets.'],
 *             'my-plugin:write' => ['label' => 'Read and write', 'description' => 'View and change widgets.'],
 *         ],
 *         resourceUrl: url('my-plugin/api'),
 *         authorizationRoute: 'my-plugin/auth',
 *         baseUrl: config('app.url'),
 *         routeName: 'my-plugin.oauth',
 *     ));
 *     $resources->routes('my-plugin');
 * }
 * ```
 *
 * Its scopes must also be registered with Passport, such as through a personal access token scope group.
 *
 * @since 6.0.0
 */
#[Singleton]
class OAuthResources
{
    /**
     * The rate limiter for client registration. Registration is anonymous and stores a client, and legitimate clients
     * only register once per install, so each IP address can register 10 clients an hour. Apps can redefine it with
     * `RateLimiter::for()`.
     */
    public const string REGISTRATION_RATE_LIMITER = 'oauth-registration';

    /** @var array<string, Closure(): (OAuthResource|null)> */
    private array $factories = [];

    public function __construct(
        private readonly Router $router,
        private readonly EndpointConflicts $conflicts,
    ) {}

    /** @param Closure(): (OAuthResource|null) $factory */
    public function register(string $handle, Closure $factory): void
    {
        $this->factories[$handle] = $factory;
    }

    public function get(string $handle): ?OAuthResource
    {
        return isset($this->factories[$handle]) ? ($this->factories[$handle])() : null;
    }

    /**
     * Whether only a resource’s own authorization endpoint may grant a scope: it’s a registered resource’s handle or
     * starts with it and a colon, which also covers resources that are turned off, or it’s one of a resource’s scopes.
     * With Passport’s inherited scopes enabled, parents of a resource’s handle or scopes are reserved too, since `mcp`
     * satisfies `mcp:read` then.
     *
     * @since 6.0.0
     */
    public function reserves(string $scope): bool
    {
        return array_any($this->factories, fn (Closure $factory, string $handle): bool => $scope === $handle
            || str_starts_with($scope, "$handle:")
            || (Passport::$withInheritedScopes && str_starts_with($handle, "$scope:"))
            || array_any($factory()?->scopes() ?? [], fn (string $owned): bool => $owned === $scope
                || (Passport::$withInheritedScopes && str_starts_with($owned, "$scope:"))));
    }

    /** The resource whose OAuth routes are handling the request. */
    public function forRequest(Request $request): ?OAuthResource
    {
        $handle = $request->route()?->defaults['oauthResource'] ?? null;

        return is_string($handle) ? $this->get($handle) : null;
    }

    /**
     * Registers the resource’s discovery, client registration, and authorization routes. Tokens are issued by
     * Passport’s token endpoint.
     */
    public function routes(string $handle): void
    {
        $resource = $this->get($handle) ?? throw new InvalidArgumentException("OAuth resource [$handle] isn’t registered.");
        // Without a control panel trigger, every request is a control panel request
        $cp = $this->isCpPath($resource->authorizationRoute) || trim((string) Cms::config()->routing->cpTrigger, '/') === '';

        // Each resource URL gets its own metadata, which names it as the resource. An additional URL's metadata path
        // isn't checked by conflict(), so an existing route there is left alone, rather than disabling the resource.
        foreach ($resource->resourceUrls() as $index => $resourceUrl) {
            $path = $this->wellKnownPath($resource->resourceMetadataUrlFor($resourceUrl));

            if ($index > 0 && $this->conflictIn($resource, [$path => ['GET', 'HEAD']]) !== null) {
                continue;
            }

            $this->router->name($index === 0 ? "$resource->routeName.resource" : "$resource->routeName.resource.$index")
                ->get($path, [MetadataController::class, 'resource'])
                ->middleware(EnsureInstalled::class)
                ->defaults('oauthResource', $handle);
        }

        $this->router->name("$resource->routeName.authorization-server")->get($this->wellKnownPath($resource->authorizationServerMetadataUrl()), [MetadataController::class, 'authorizationServer'])
            ->middleware(EnsureInstalled::class)
            ->defaults('oauthResource', $handle);

        $this->router->prefix(trim($resource->authorizationRoute, '/').'/oauth')
            ->name("$resource->routeName.")
            ->group(function (Router $router) use ($cp, $handle): void {
                $router->name('register')->post('register', RegisterClientController::class)
                    ->middleware([EnsureInstalled::class, PreventStaleDatabaseReads::class, 'throttle:60,1', 'throttle:'.self::REGISTRATION_RATE_LIMITER])
                    ->defaults('oauthResource', $handle);

                $router->middleware(['web', 'craft', ...($cp ? [PreventResponseCachingByDefault::class, HandleInertiaRequests::class] : []), 'throttle:60,1', AuthorizeCpRequests::class])
                    ->group(function (Router $router) use ($handle): void {
                        $router->name('authorize')->get('authorize', AuthorizationController::class)
                            ->defaults('oauthResource', $handle);

                        $router->middleware(['auth:'.Cms::config()->security->getAuthGuard()])->group(function (Router $router) use ($handle): void {
                            $router->name('approve')->post('authorize', [ApproveAuthorizationController::class, 'approve'])
                                ->defaults('oauthResource', $handle);
                            $router->name('deny')->delete('authorize', [DenyAuthorizationController::class, 'deny'])
                                ->defaults('oauthResource', $handle);
                        });
                    });
            });
    }

    /**
     * Returns a message if an existing route has the path and a method of one of the resource’s OAuth routes, which
     * {@see routes()} would replace, or null if there are none.
     *
     * @param  string|null  $marker  The route default that marks routes of the API the resource protects, which don’t conflict with its OAuth routes.
     */
    public function conflict(OAuthResource $resource, ?string $marker = null): ?string
    {
        $prefix = trim($resource->authorizationRoute, '/').'/oauth';
        $paths = [
            $this->wellKnownPath($resource->resourceMetadataUrl()) => ['GET', 'HEAD'],
            $this->wellKnownPath($resource->authorizationServerMetadataUrl()) => ['GET', 'HEAD'],
            "$prefix/register" => ['POST'],
            "$prefix/authorize" => ['GET', 'HEAD', 'POST', 'DELETE'],
        ];

        return $this->conflictIn($resource, $paths, $marker);
    }

    /**
     * Returns a message if an existing route has one of the paths and one of its methods, or null if there are none.
     *
     * @param  array<string, list<string>>  $paths  The methods for each path.
     */
    private function conflictIn(OAuthResource $resource, array $paths, ?string $marker = null): ?string
    {
        $uris = array_keys($paths);
        $triggers = EndpointConflicts::triggers();

        foreach ($this->conflicts->routesMatching($uris, $triggers) as $route) {
            // Matched by the route's URI pattern, like Laravel's UriValidator, so routes with wildcards and trigger
            // placeholders count too
            $matched = EndpointConflicts::matchingPaths($route, $uris, $triggers);

            // Settings → Routes routes yield to OAuth routes, through ProjectConfigRouteValidator
            if (
                $matched === []
                || $route->isFallback
                || $route->getControllerClass() === ProjectConfigRouteController::class
                || $route->getDomain() !== null
                || ($route->defaults['oauthResource'] ?? null) === $resource->handle
                || ($marker !== null && ($route->defaults[$marker] ?? false) === true)
            ) {
                continue;
            }

            foreach ($matched as $path) {
                $methods = array_values(array_intersect($paths[$path], $route->methods()));

                if ($methods !== []) {
                    return sprintf('The OAuth route [%s] conflicts with an existing [%s] route.', "/$path", implode(', ', $methods));
                }
            }
        }

        return null;
    }

    public function isCpPath(string $path): bool
    {
        $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');

        return $cpTrigger !== '' && str_starts_with(trim($path, '/').'/', $cpTrigger.'/');
    }

    /** The route path for a well-known URL. */
    private function wellKnownPath(string $url): string
    {
        return trim((string) parse_url($url, PHP_URL_PATH), '/');
    }
}
