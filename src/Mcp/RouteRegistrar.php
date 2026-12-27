<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp;

use CraftCms\Cms\Auth\OAuthServer\Http\Middleware\AddOAuthChallenge;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\UploadSessionController;
use CraftCms\Cms\Http\Middleware\AddLogContext;
use CraftCms\Cms\Http\Middleware\AuthorizeCpRequests;
use CraftCms\Cms\Http\Middleware\EnsureInstalled;
use CraftCms\Cms\Http\Middleware\ForgetTriggerParameters;
use CraftCms\Cms\Http\Middleware\HandleInertiaRequests;
use CraftCms\Cms\Http\Middleware\PreventStaleDatabaseReads;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use CraftCms\Cms\Http\Middleware\UseCraftAuthGuard;
use CraftCms\Cms\Mcp\Enums\McpScope;
use CraftCms\Cms\Mcp\Http\Controllers\DiscoveryController;
use CraftCms\Cms\Mcp\Http\Controllers\EndpointPageController;
use CraftCms\Cms\Mcp\Http\Controllers\McpController;
use CraftCms\Cms\Mcp\Http\Middleware\AcceptJson;
use CraftCms\Cms\Mcp\Http\Middleware\AuthenticateStdioUpload;
use CraftCms\Cms\Mcp\Http\Middleware\ChallengeWithoutOAuthKeys;
use CraftCms\Cms\Mcp\Http\Middleware\ReorderJsonAccept;
use CraftCms\Cms\Mcp\Http\Middleware\RequireAccessDuringMaintenance;
use CraftCms\Cms\Mcp\Http\Middleware\RequireAnyTokenScope;
use CraftCms\Cms\Mcp\Http\Middleware\SetActivityOrigin;
use CraftCms\Cms\Route\Routes;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;

/**
 * Registers the routes for the enabled MCP servers.
 *
 * When both servers share an endpoint, requests with a bearer token go to the authenticated server, and the rest go
 * to the public server.
 *
 * @since 6.0.0
 */
#[Singleton]
class RouteRegistrar
{
    /** The rate limiter for discovery requests, which applies the `defaultRateLimit` config setting. */
    public const string DISCOVERY_RATE_LIMITER = 'mcp-discovery';

    /** @var array{string|null, string|null, string|null, array<string, bool>}|null The endpoints the routes were registered for, or null if they haven’t been. */
    private ?array $registeredFor = null;

    public function __construct(
        private readonly Router $router,
        private readonly EndpointConflicts $conflicts,
        private readonly OAuthResources $resources,
        private readonly Routes $routes,
    ) {}

    /** @return list<mixed> */
    public static function authenticatedMiddleware(): array
    {
        return [
            ForgetTriggerParameters::class,
            EnsureInstalled::class,
            AddLogContext::class,
            ResolveSite::class,
            PreventStaleDatabaseReads::class,
            AddOAuthChallenge::class.':mcp',
            ReorderJsonAccept::class,
            ChallengeWithoutOAuthKeys::class,
            'auth:craft-mcp',
            RequireAnyTokenScope::using(McpScope::Read->satisfyingValues()),
            AuthorizeCpRequests::class,
            RequireAccessDuringMaintenance::class,
            SetActivityOrigin::class,
            ...Cms::config()->mcp->middleware,
        ];
    }

    /** @return list<mixed> */
    public static function publicMiddleware(): array
    {
        return [
            EnsureInstalled::class,
            AddLogContext::class,
            ResolveSite::class,
            PreventStaleDatabaseReads::class,
            'throttle:60,1',
            RequireAccessDuringMaintenance::class,
            SetActivityOrigin::class,
        ];
    }

    public function register(): void
    {
        $settings = app(Settings::class);
        $this->registeredFor = $this->endpoints($settings);
        [$route, $authorizationRoute, $publicRoute, $discoverableServers] = $this->registeredFor;

        $paths = array_filter([
            'craft.mcp.server' => $route,
            'craft.mcp.authorization' => $authorizationRoute,
            'craft.mcp.public' => $publicRoute,
        ]);

        // Without a control panel trigger, every request is a control panel request
        $allCp = trim((string) Cms::config()->routing->cpTrigger, '/') === '';

        foreach (array_unique($paths) as $name => $path) {
            $authenticated = $path === $route || $path === $authorizationRoute;
            $this->registerEndpoint($name, $path, $authenticated, $path === $publicRoute, $allCp || $settings->isCpRoute($path));
        }

        if ($route !== null) {
            $this->router->allowDuringMaintenance()
                ->prefix("$route/uploads")
                ->name('craft.mcp.uploads.')
                ->middleware([AcceptJson::class, ...self::authenticatedMiddleware(), RequireAnyTokenScope::using(McpScope::Write->satisfyingValues())])
                ->group($this->registerUploadRoutes(...));
        }

        // Stdio clients have no access token, and may run Craft without the HTTP server, and hosted HTTP clients transfer
        // files without the token their host holds, so upload sessions get action routes that authenticate each session
        // by its own credential. Their last segment differs from the HTTP server's `uploads`, so the two never overlap,
        // even with an empty action trigger.
        $this->router->allowDuringMaintenance()
            ->prefix($this->routes->joinRoutePrefix([$this->routes->actionTriggerRoutePrefix(), 'mcp/upload-sessions']))
            ->name('craft.mcp.stdio.uploads.')
            ->middleware([
                AcceptJson::class,
                ForgetTriggerParameters::class,
                EnsureInstalled::class,
                AddLogContext::class,
                ResolveSite::class,
                PreventStaleDatabaseReads::class,
                UseCraftAuthGuard::class,
                AuthenticateStdioUpload::class,
                RequireAccessDuringMaintenance::class,
                SetActivityOrigin::class,
                ...Cms::config()->mcp->middleware,
            ])
            ->group($this->registerUploadRoutes(...));

        if ($authorizationRoute !== null) {
            $this->resources->routes('mcp');
        }

        $this->registerDiscovery($discoverableServers);
    }

    /**
     * Registers the routes again if the endpoints they serve have changed since they were registered.
     *
     * A long-lived worker, such as under Laravel Octane, keeps its router between requests, while the settings can be
     * changed by another worker or a command.
     */
    public function refresh(): void
    {
        // The settings are bound per request, but a worker's application can hold an instance from an earlier one
        app()->forgetInstance(Settings::class);

        if ($this->registeredFor === null || $this->registeredFor === $this->endpoints(app(Settings::class))) {
            return;
        }

        // Every MCP route, including the OAuth and upload ones, is named `craft.mcp.*`
        $routes = new RouteCollection;

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'craft.mcp.')) {
                $routes->add($route);
            }
        }

        $this->router->setRoutes($routes);
        $this->register();
    }

    /**
     * Returns the authenticated, authorization and public endpoints that get routes, or null for each that doesn't,
     * and the discoverable servers.
     *
     * @return array{string|null, string|null, string|null, array<string, bool>}
     */
    private function endpoints(Settings $settings): array
    {
        if (! $settings->enabled && ! $settings->publicEnabled) {
            return [null, null, null, []];
        }

        $routes = $this->router->getRoutes()->getRoutes();

        // OAuth routes would replace existing routes at their paths, so the authorization endpoint needs them all free
        $authorizationRoute = $this->path($routes, $settings->enabled, $settings->authorizationRoute);

        if ($authorizationRoute !== null && $this->resources->conflictIn($routes, $settings->oauthResource(), 'mcp') !== null) {
            $authorizationRoute = null;
        }

        return [
            $this->path($routes, $settings->enabled, $settings->route),
            $authorizationRoute,
            $settings->isCpRoute($settings->publicRoute) ? null : $this->path($routes, $settings->publicEnabled, $settings->publicRoute),
            $settings->discoverableServers(),
        ];
    }

    private function registerUploadRoutes(Router $router): void
    {
        $router->name('transfer')->any('{upload}/transfer', [UploadSessionController::class, 'transfer'])
            ->whereUuid('upload');
        $router->name('status')->get('{upload}', [UploadSessionController::class, 'status'])
            ->whereUuid('upload');
        $router->name('destroy')->delete('{upload}', [UploadSessionController::class, 'destroy'])
            ->whereUuid('upload');
    }

    /**
     * Registers the AI Catalog and Server Card routes for the discoverable servers, per SEP-2127.
     *
     * @param  array<string, bool>  $servers
     */
    private function registerDiscovery(array $servers): void
    {
        if ($servers === []) {
            return;
        }

        $middleware = [EnsureInstalled::class, ResolveSite::class, 'throttle:'.self::DISCOVERY_RATE_LIMITER];

        $this->router->name('craft.mcp.catalog')->get('.well-known/ai-catalog.json', [DiscoveryController::class, 'catalog'])
            ->middleware($middleware)
            ->defaults('mcp', true);

        foreach ($servers as $path => $isPublic) {
            $this->router->name(sprintf('craft.mcp.%s.server-card', $isPublic ? 'public' : 'authorization'))
                ->match(['GET', 'HEAD', 'OPTIONS'], "$path/server-card", [DiscoveryController::class, 'serverCard'])
                ->middleware($middleware)
                ->defaults('mcp', true)
                ->defaults('endpoint', $path);
        }
    }

    /** @param Route[] $routes */
    private function path(array $routes, bool $enabled, string $route): ?string
    {
        $path = trim($route, '/');

        return $enabled && $path !== '' && $this->conflicts->findIn($routes, $path) === null ? $path : null;
    }

    private function registerEndpoint(string $name, string $path, bool $authenticated, bool $public, bool $cp): void
    {
        $this->router->name("$name.page")->get($path, [EndpointPageController::class, $authenticated ? 'authenticated' : 'public'])
            ->middleware(['web', 'craft', ...($cp ? [HandleInertiaRequests::class] : []), ...($authenticated ? [] : ['throttle:60,1'])])
            ->defaults('mcp', true);

        $this->router->name("$name.preflight")->options($path, [McpController::class, 'preflight'])
            ->middleware(self::publicMiddleware())
            ->defaults('mcp', true);

        $server = match (true) {
            $authenticated && $public => $this->router->allowDuringMaintenance()->name($name)->match(['POST', 'DELETE'], $path, [McpController::class, 'shared']),
            $authenticated => $this->router->allowDuringMaintenance()->name($name)->match(['POST', 'DELETE'], $path, [McpController::class, 'authenticated'])
                ->middleware(self::authenticatedMiddleware()),
            default => $this->router->name($name)->match(['POST', 'DELETE'], $path, [McpController::class, 'public'])
                ->middleware(self::publicMiddleware()),
        };

        $server->defaults('mcp', true);
    }
}
