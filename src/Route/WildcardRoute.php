<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use CraftCms\Cms\Support\Str;
use Illuminate\Routing\Route;
use Symfony\Component\Routing\Route as SymfonyRoute;

/**
 * Keeps `{*}` distinct from `{any}` in Laravel’s route collection.
 *
 * @internal
 *
 * @since 6.0.0
 */
class WildcardRoute extends Route
{
    public function toSymfonyRoute(): SymfonyRoute
    {
        $route = parent::toSymfonyRoute();
        $path = $route->getPath();
        $index = 1;

        while (str_contains($path, '{*}')) {
            $name = $index === 1 ? 'any' : 'any'.$index;
            $index++;
            if (str_contains($path, "{{$name}}")) {
                continue;
            }

            $route->setRequirement($name, $this->wheres['*']);
            $path = Str::replaceFirst('{*}', "{{$name}}", $path);
        }

        return $route->setPath($path);
    }

    /** @return list<string> */
    protected function compileParameterNames(): array
    {
        return $this->compileRoute()->getPathVariables();
    }
}
