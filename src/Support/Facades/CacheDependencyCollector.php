<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static \CraftCms\Cms\Cache\CacheDependencies start(bool $withNextStatusChange = true)
 * @method static void stop(\CraftCms\Cms\Cache\CacheDependencies $dependencies)
 * @method static bool isCollecting()
 * @method static void addTags(string|array $tags)
 * @method static void addExpiryDate(\DateTimeInterface $expiryDate)
 * @method static void expireNow()
 * @method static void addElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static \CraftCms\Cms\Cache\CacheDependencies|null current()
 * @method static bool collectsNextStatusChange()
 * @method static void addStatusChangeDate(\DateTimeInterface $date)
 * @method static void addElementExpiry(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 *
 * @see \CraftCms\Cms\Cache\CacheDependencyCollector
 */
class CacheDependencyCollector extends Facade
{
    #[Override]
    protected static $cached = false;

    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Cache\CacheDependencyCollector::class;
    }
}
