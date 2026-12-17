<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static void setNoCacheHeaders(\Symfony\Component\HttpFoundation\Response $response) Deprecated. Use `$response->setCache(['private' => true, 'no_store' => true])` instead.
 * @method static \CraftCms\Cms\Http\CacheControl cacheControl(bool $default = false)
 * @method static void noCache() Deprecated. Use `cacheControl()->setPrivate()->setNoStore()` instead.
 * @method static void setCache(int $duration = 31536000) Deprecated. Use `cacheControl()->setPublic()->setMaxAge($seconds)` instead.
 * @method static void set(string $key, string|string[]|null $values, bool $replace = true)
 * @method static void add(string $header, string $value, bool $replace = true) Deprecated. Use `set()` instead.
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
