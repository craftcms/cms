<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Route\Data\Route;
use CraftCms\Cms\Route\Events\RouteDeleted;
use CraftCms\Cms\Route\Events\RouteDeleting;
use CraftCms\Cms\Route\Events\RouteSaved;
use CraftCms\Cms\Route\Events\RouteSaving;
use CraftCms\Cms\Route\Exceptions\InvalidRouteException;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Events\SiteDeleted;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Validation\Rules\UriFormatRule;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Scoped]
class Routes
{
    /** @var array<string, string> */
    public array $tokens {
        get => [
            'year' => '\d{4}',
            'month' => '(?:0?[1-9]|1[012])',
            'day' => '(?:0?[1-9]|[12][0-9]|3[01])',
            'number' => '\d+',
            'page' => '\d+',
            'uid' => Str::uuidPattern(),
            'handle' => '[^\/]+',
            'slug' => '[^\/]+',
            'tag' => '[^\/]+',
            'cpTrigger' => preg_quote(trim((string) Cms::config()->routing->cpTrigger, '/'), '#') ?: '(?!)',
            'actionTrigger' => preg_quote(trim(Cms::config()->routing->actionTrigger, '/'), '#') ?: '(?!)',
            '*' => '[^\/]+',
        ];
    }

    public function cpTriggerRoutePrefix(): string
    {
        return trim((string) Cms::config()->routing->cpTrigger, '/') === '' ? '' : '{cpTrigger}';
    }

    public function actionTriggerRoutePrefix(): string
    {
        return trim(Cms::config()->routing->actionTrigger, '/') === '' ? '' : '{actionTrigger}';
    }

    public function cpActionTriggerRoutePrefix(): string
    {
        return $this->joinRoutePrefix([
            $this->cpTriggerRoutePrefix(),
            $this->actionTriggerRoutePrefix(),
        ]);
    }

    public function actionTriggerUriPrefix(): string
    {
        return trim(Cms::config()->routing->actionTrigger, '/');
    }

    public function cpActionTriggerUriPrefix(): string
    {
        return $this->joinRoutePrefix([
            trim((string) Cms::config()->routing->cpTrigger, '/'),
            $this->actionTriggerUriPrefix(),
        ]);
    }

    /**
     * @param  list<string|null>  $segments
     */
    public function joinRoutePrefix(array $segments): string
    {
        return implode('/', array_filter(
            $segments,
            fn (?string $segment): bool => $segment !== null && $segment !== '',
        ));
    }

    /**
     * @var list<Route>|null all the routes in project config for current site
     */
    private ?array $projectConfigRoutes = null;

    public function __construct(
        private readonly ProjectConfig $projectConfig,
        private readonly Sites $sites,
    ) {}

    /**
     * Returns the unique localized values of a GeneralConfig path setting across all sites,
     * for settings that can be defined per site (a site handle keyed array or callable).
     *
     * @return Collection<int, non-empty-string>
     */
    public function localizedConfigPaths(string $getter): Collection
    {
        return $this->sites->getAllSites()
            ->map(fn (Site $site) => Cms::config()->{$getter}($site->handle))
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->unique()
            ->values();
    }

    /**
     * Returns the routes defined in the project config.
     *
     * @return Collection<array-key, Route>
     */
    public function getProjectConfigRoutes(): Collection
    {
        if (isset($this->projectConfigRoutes)) {
            return collect($this->projectConfigRoutes);
        }

        try {
            $currentSiteUid = $this->sites->getCurrentSite()->uid;
        } catch (SiteNotFoundException) {
            return collect($this->projectConfigRoutes = []);
        }

        $this->projectConfigRoutes = $this->getAllProjectConfigRoutes()
            ->filter(fn (Route $route): bool => empty($route->siteUid) || $route->siteUid === $currentSiteUid)
            ->unique(fn (Route $route): string => $route->getUri())
            ->values()
            ->all();

        return collect($this->projectConfigRoutes);
    }

    /**
     * Returns the routes defined in the project config for all sites, in their sort order.
     *
     * @return Collection<int, Route>
     */
    public function getAllProjectConfigRoutes(): Collection
    {
        if (Cms::config()->headlessMode) {
            return collect();
        }

        $configRoutes = $this->projectConfig->get(ProjectConfig::PATH_ROUTES);

        if (! is_array($configRoutes)) {
            $configRoutes = [];
        }

        $routes = collect($configRoutes)
            ->sortBy('sortOrder', SORT_NUMERIC)
            ->filter(fn (array $route): bool => array_key_exists('siteUid', $route))
            ->all();

        $allRoutes = [];

        foreach ($routes as $uid => $route) {
            $route = new Route(
                uriParts: $route['uriParts'] ?? [],
                template: $route['template'] ?? '',
                siteUid: $route['siteUid'] ?? null,
                uid: $uid,
                sortOrder: isset($route['sortOrder']) ? (int) $route['sortOrder'] : null,
                route: $route['route'] ?? null,
            );

            try {
                $this->validateAndNormalize($route);
            } catch (InvalidRouteException) {
                continue;
            }

            $allRoutes[] = $route;
        }

        return collect($allRoutes);
    }

    /**
     * Saves a new or existing route.
     *
     * @return string The route UID.
     */
    public function saveRoute(Route $route): string
    {
        event(new RouteSaving($route));

        $this->validateAndNormalize($route);

        // Laravel reads braces in a route URI as parameters, so they can’t match literally
        if (array_any($route->uriParts, fn (string|array $part): bool => is_string($part) && strpbrk($part, '{}') !== false)) {
            throw new InvalidRouteException($route, [
                'uriParts' => [t('Only tokens can be wrapped in braces.')],
            ]);
        }

        if ($route->uid !== null) {
            $sortOrder = $this->projectConfig->get(
                ProjectConfig::PATH_ROUTES.'.'.$route->uid.'.sortOrder',
            ) ?? $this->getMaxSortOrder();
        } else {
            $route->uid = Str::uuid()->toString();
            $sortOrder = $this->getMaxSortOrder();
        }

        $this->projectConfig->set(
            ProjectConfig::PATH_ROUTES.'.'.$route->uid,
            array_merge($route->configData(), ['sortOrder' => $sortOrder]),
            'Save route',
        );

        event(new RouteSaved($route));

        $this->projectConfigRoutes = null;

        return $route->uid;
    }

    public function deleteRouteByUid(string $routeUid): bool
    {
        $route = $this->projectConfig->get(ProjectConfig::PATH_ROUTES.'.'.$routeUid);

        if (! $route) {
            return true;
        }

        event(new RouteDeleting(new Route(
            uriParts: $route['uriParts'] ?? [],
            template: $route['template'] ?? '',
            siteUid: $route['siteUid'],
            uid: $routeUid,
            route: $route['route'] ?? null,
        )));

        $this->projectConfig->remove(
            ProjectConfig::PATH_ROUTES.'.'.$routeUid,
            'Delete route',
        );

        event(new RouteDeleted(new Route(
            uriParts: $route['uriParts'] ?? [],
            template: $route['template'] ?? '',
            siteUid: $route['siteUid'],
            uid: $routeUid,
            route: $route['route'] ?? null,
        )));

        $this->projectConfigRoutes = null;

        return true;
    }

    /**
     * Handle a deleted site when it affects existing routes
     */
    public function handleDeletedSite(SiteDeleted $event): void
    {
        $routes = $this->projectConfig->get(ProjectConfig::PATH_ROUTES) ?? [];

        foreach ($routes as $routeUid => $route) {
            if ($route['siteUid'] === $event->site->uid) {
                $this->projectConfig->remove(
                    ProjectConfig::PATH_ROUTES.'.'.$routeUid,
                    'Remove routes that belong to a site being deleted',
                );
            }
        }

        $this->projectConfigRoutes = null;
    }

    /**
     * Updates the route order.
     *
     * @param  list<string>  $routeUids  An array of each of the route UIDs, in their new order.
     */
    public function updateRouteOrder(array $routeUids): void
    {
        $routes = $this->projectConfig->get(ProjectConfig::PATH_ROUTES) ?? [];
        $sortOrder = 1;

        foreach ($routeUids as $routeUid) {
            if (! isset($routes[$routeUid])) {
                continue;
            }

            $this->projectConfig->set(
                ProjectConfig::PATH_ROUTES.'.'.$routeUid.'.sortOrder',
                $sortOrder++,
                'Reorder routes',
            );
        }

        $this->projectConfigRoutes = null;
    }

    /**
     * Return the current max sort order for routes.
     */
    private function getMaxSortOrder(): int
    {
        $routes = $this->projectConfig->get(ProjectConfig::PATH_ROUTES) ?? [];
        $max = 0;

        foreach ($routes as $route) {
            $max = max($max, $route['sortOrder']);
        }

        return (int) $max + 1;
    }

    private function validateAndNormalize(Route $route): void
    {
        $route->normalize();
        $uri = $route->getUri();

        // Every request registers the project routes. For a global template route, only the URI can
        // conflict with the current config. Leave error messages and site and controller checks to Laravel.
        if (
            $route->route === null && $route->siteUid === null &&
            trim($route->template) !== '' && UriFormatRule::conflictingTrigger($uri) === null
        ) {
            return;
        }

        $validator = Validator::make([
            'template' => $route->template,
            'route' => $route->route,
            'siteUid' => $route->siteUid,
            'uriParts' => $uri,
        ], [
            'template' => ['required_without:route', 'string'],
            'route' => ['nullable', 'string', function (string $attribute, string $value, callable $fail): void {
                if (! RouteDestination::isValid($value) || ! RouteDestination::isController($value)) {
                    $fail(t('Invalid controller action.'));

                    return;
                }

                [$class, $method] = RouteDestination::controllerAction($value);

                if (! class_exists($class) || ! method_exists($class, $method) || ! new ReflectionMethod($class, $method)->isPublic()) {
                    $fail(t('Controller action {action} doesn’t exist.', ['action' => $value]));
                }
            }],
            'siteUid' => ['nullable', function (string $attribute, mixed $value, callable $fail): void {
                try {
                    $this->sites->getSiteByUid((string) $value, true);
                } catch (SiteNotFoundException) {
                    $fail(t('Invalid site.'));
                }
            }],
            'uriParts' => [new UriFormatRule],
        ]);

        if ($validator->fails()) {
            throw new InvalidRouteException($route, $validator->errors()->messages());
        }
    }
}
