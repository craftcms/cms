<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static \Symfony\Component\HttpFoundation\Response preventCaching(\Symfony\Component\HttpFoundation\Response $response)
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
}
