<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console\Commands;

use CraftCms\Cms\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Console\RouteCacheCommand as LaravelRouteCacheCommand;
use Illuminate\Routing\AbstractRouteCollection;
use Illuminate\Routing\RouteCollection;
use Override;

/**
 * @since 6.0.0
 */
class RouteCacheCommand extends LaravelRouteCacheCommand
{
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
