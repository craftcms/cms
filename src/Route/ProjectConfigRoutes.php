<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use Closure;
use CraftCms\Cms\Http\Controllers\ProjectConfigRouteController;
use CraftCms\Cms\Route\Data\Route;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;

/**
 * Registers the routes defined in the project config with Laravel’s router.
 *
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
class ProjectConfigRoutes
{
    /** @var list<LaravelRoute> */
    private array $registered = [];

    /** @var list<array{Route, LaravelRoute}> Each route and its Laravel route, in sort order */
    private array $siteRoutes = [];

    /** @var array<string, string> The compiled regular expressions of the registered routes’ URIs */
    private array $regexes = [];

    /** A hash of the registered routes, or null if none have been registered. */
    private ?string $signature = null;

    public function __construct(
        private readonly Router $router,
    ) {}

    /**
     * Registers each URI once for all sites. Routes are registered when the app boots, before the requested
     * site is known, so {@see ProjectConfigRouteValidator} only matches them on the sites they’re for.
     */
    public function register(): void
    {
        if (! array_any(LaravelRoute::getValidators(), fn (object $validator): bool => $validator instanceof ProjectConfigRouteValidator)) {
            LaravelRoute::$validators[] = new ProjectConfigRouteValidator;
        }

        $routes = $this->routes();
        $registered = [];
        $this->regexes = [];
        $endpointUris = $this->endpointUris($routes);

        $this->signature = $this->signature($routes, $endpointUris);
        $this->siteRoutes = [];
        foreach ($routes as $route) {
            $uri = $route->getUri();

            // A route with an endpoint's URI, in the form Laravel stores it, would replace the endpoint's GET route,
            // which takes precedence
            if (isset($endpointUris[trim($uri, '/') ?: '/'])) {
                continue;
            }

            if (! isset($registered[$uri])) {
                if (str_contains($uri, '{*}')) {
                    $laravelRoute = new WildcardRoute('GET', $uri, [ProjectConfigRouteController::class, '__invoke']);
                    $laravelRoute->setRouter($this->router)->setContainer(app())->where($this->router->getPatterns());
                    $this->router->getRoutes()->add($laravelRoute);
                } else {
                    $laravelRoute = $this->router->get($uri, ProjectConfigRouteController::class);
                }

                $registered[$uri] = $laravelRoute->middleware(['craft', 'craft.web'])->withLazySession();
            }

            $this->siteRoutes[] = [$route, $registered[$uri]];
        }
        $this->registered = array_values($registered);
    }

    /**
     * Returns the routes with one of the {@see ProjectConfigRouteValidator::ENDPOINT_MARKERS} defaults, which take
     * precedence over the routes from Settings → Routes.
     *
     * With cached routes, it only returns the routes added at runtime. Laravel matches the cached routes first, and a
     * route added at runtime can’t replace one, so they need no precedence. Getting them would also create a route
     * object for every cached route, on every request.
     *
     * @return list<LaravelRoute>
     */
    public function endpointRoutes(): array
    {
        $routes = $this->router->getRoutes();

        if ($routes instanceof CompiledRouteCollection) {
            // Laravel keeps the routes added at runtime in a separate collection, without a way to get them
            $routes = Closure::bind(fn (): RouteCollection => $this->routes, $routes, CompiledRouteCollection::class)();
        }

        return array_values(array_filter(
            $routes->getRoutes(),
            fn (LaravelRoute $route): bool => $route->defaults !== []
                && array_any(ProjectConfigRouteValidator::ENDPOINT_MARKERS, fn (string $marker): bool => ! empty($route->defaults[$marker])),
        ));
    }

    /**
     * Returns the URIs of the GET {@see endpointRoutes()}.
     *
     * @param  Collection<int, Route>  $routes
     * @return array<string, true>
     */
    private function endpointUris(Collection $routes): array
    {
        if ($routes->isEmpty()) {
            return [];
        }

        $uris = [];

        foreach ($this->endpointRoutes() as $route) {
            if ($route->getDomain() === null && in_array('GET', $route->methods(), true)) {
                $uris[$route->uri()] = true;
            }
        }

        return $uris;
    }

    /**
     * Returns the first route for a site that matches the request, in the routes’ sort order, as its Laravel route
     * and project config route.
     *
     * @return array{LaravelRoute, Route}|null
     */
    public function match(Request $request, string $siteUid): ?array
    {
        // Matched like Laravel's UriValidator does, with regexes compiled here, since Laravel only compiles a route
        // once it tries to match it
        $path = rawurldecode(rtrim($request->getPathInfo(), '/') ?: '/');

        foreach ($this->siteRoutes as [$configRoute, $route]) {
            if (! empty($configRoute->siteUid) && $configRoute->siteUid !== $siteUid) {
                continue;
            }

            $regex = $this->regexes[$route->uri()] ??= $route->toSymfonyRoute()->compile()->getRegex();

            if (preg_match($regex, $path) === 1) {
                return [$route, $configRoute];
            }
        }

        return null;
    }

    /**
     * Registers the routes again if the project config’s routes, or the endpoint URIs they yield to, have changed since
     * they were registered.
     *
     * A long-lived worker, such as under Laravel Octane, keeps its router between requests, while the routes can be
     * changed by another worker or a command.
     */
    public function refresh(): void
    {
        if ($this->signature === null) {
            return;
        }

        $routes = $this->routes();
        if ($this->signature($routes, $this->endpointUris($routes)) === $this->signature) {
            return;
        }

        $collection = new RouteCollection;

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! in_array($route, $this->registered, true)) {
                $collection->add($route);
            }
        }

        $this->router->setRoutes($collection);
        $this->register();
    }

    /**
     * @return Collection<int, Route>
     */
    private function routes(): Collection
    {
        return app(Routes::class)->getAllProjectConfigRoutes();
    }

    /**
     * @param  Collection<int, Route>  $routes
     * @param  array<string, true>  $endpointUris
     */
    private function signature(Collection $routes, array $endpointUris): string
    {
        return hash('xxh128', serialize([
            $routes->map(fn (Route $route): array => [$route->getUri(), $route->template, $route->route, $route->siteUid])->all(),
            array_keys($endpointUris),
        ]));
    }
}
