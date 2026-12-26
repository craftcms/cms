<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console\Commands;

use CraftCms\Cms\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\RouteCacheCommand as LaravelRouteCacheCommand;
use Illuminate\Routing\AbstractRouteCollection;
use Illuminate\Routing\RouteCollection;
use Override;

/**
 * @since 6.0.0
 */
class RouteCacheCommand extends LaravelRouteCacheCommand
{
    private static bool $cachingRoutes = false;

    /**
     * Returns whether an app is booting to have its routes cached, so providers can leave out the routes they register
     * at runtime.
     *
     * Unlike checking the command name, this also covers `optimize` and other commands that call `route:cache`.
     *
     * @since 6.0.0
     */
    public static function isCachingRoutes(): bool
    {
        return self::$cachingRoutes;
    }

    #[Override]
    protected function getFreshApplication(): Application
    {
        self::$cachingRoutes = true;

        try {
            return parent::getFreshApplication();
        } finally {
            self::$cachingRoutes = false;
        }
    }

    /**
     * Laravel 13.47 types `$routes` as {@see AbstractRouteCollection} and other versions as {@see RouteCollection},
     * so this accepts either.
     */
    #[Override]
    protected function buildRouteCacheFile(AbstractRouteCollection $routes): string
    {
        $templates = PreventRequestsDuringMaintenance::routeExceptionTemplates($routes);

        if (! $routes instanceof RouteCollection) {
            $collection = new RouteCollection;

            foreach ($routes->getRoutes() as $route) {
                $collection->add($route);
            }

            $routes = $collection;
        }

        return parent::buildRouteCacheFile($routes)."\nreturn ".var_export($templates, true).";\n";
    }
}
