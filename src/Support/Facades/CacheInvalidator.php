<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static string[] invalidateTags(string|string[] $tags)
 * @method static mixed deferInvalidations(callable $callback)
 * @method static bool hasPending(string[]|null $tags = null)
 *
 * @see \CraftCms\Cms\Cache\CacheInvalidator
 */
class CacheInvalidator extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Cache\CacheInvalidator::class;
    }
}
