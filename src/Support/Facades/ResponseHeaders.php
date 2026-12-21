<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;
use Symfony\Component\HttpFoundation\Response;

/**
 * @method static \CraftCms\Cms\Http\CacheControl cacheControl(bool $default = false)
 * @method static void set(string $key, string|string[]|null $values, bool $replace = true)
 * @method static void modify(\Closure $callback)
 *
 * @see \CraftCms\Cms\Http\ResponseHeaders
 */
class ResponseHeaders extends Facade
{
    #[Override]
    protected static $cached = false;

    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Http\ResponseHeaders::class;
    }

    /**
     * Declared here rather than as a generated `@method` tag, because the facade documenter replaces
     * template types with their bounds, which would make every caller get back a plain `Response`.
     *
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     *
     * @see \CraftCms\Cms\Http\ResponseHeaders::preventCaching()
     */
    public static function preventCaching(Response $response): Response
    {
        return static::getFacadeRoot()->preventCaching($response);
    }
}
