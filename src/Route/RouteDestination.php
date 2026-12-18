<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use Illuminate\Routing\Router;

/**
 * Parses route destinations: values that name a template, a controller action, or a named Laravel route.
 *
 * @since 6.0.0
 */
class RouteDestination
{
    /**
     * Normalizes a controller action destination, such as `\App\Http\Controllers\BlogController::class@show`
     * or `App\Http\Controllers\BlogController::show`, to `App\Http\Controllers\BlogController@show`.
     */
    public static function normalize(string $destination): string
    {
        $destination = ltrim(trim($destination), '\\');
        $destination = preg_replace('/::class(?=$|@|::)/i', '', $destination);

        return str_replace('::', '@', $destination);
    }

    /**
     * Returns whether a destination is a valid controller action or route name.
     */
    public static function isValid(string $destination): bool
    {
        $destination = self::normalize($destination);

        if (! str_contains($destination, '\\') && ! str_contains($destination, '@')) {
            return (bool) preg_match('/^[a-zA-Z0-9_.-]+$/D', $destination);
        }

        return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\\\\[a-zA-Z_][a-zA-Z0-9_]*)+(?:@[a-zA-Z_][a-zA-Z0-9_]*)?$/D', $destination);
    }

    /**
     * Returns whether a destination is a controller action, rather than a template or route name.
     */
    public static function isController(string $destination): bool
    {
        return str_contains(self::normalize($destination), '\\');
    }

    /**
     * Returns a controller action destination’s class and method, with `__invoke` for an invokable controller.
     *
     * @return array{0: string, 1: string}
     */
    public static function controllerAction(string $destination): array
    {
        $destination = self::normalize($destination);
        [$class, $method] = explode('@', str_contains($destination, '@') ? $destination : "$destination@__invoke", 2);

        return [$class, $method];
    }

    /**
     * Returns whether a destination refers to a route rather than a template.
     *
     * Namespaced values are controller actions and values with slashes are template paths.
     * Anything else is a route only if a named route by that name is registered.
     */
    public static function isRoute(string $destination): bool
    {
        $destination = self::normalize($destination);

        return match (true) {
            self::isController($destination) => true,
            str_contains($destination, '/') => false,
            default => app(Router::class)->has($destination),
        };
    }
}
