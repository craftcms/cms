<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static array invalidateAll()
 * @method static array invalidateForElementType(string $elementType)
 * @method static array invalidateForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static mixed deferInvalidations(callable $callback) Deprecated in 6.0.0. Use `Caches::deferInvalidations()` instead.
 * @method static bool hasAnyPendingInvalidations() Deprecated in 6.0.0. Use `Caches::hasPendingInvalidations()` instead.
 * @method static bool hasPendingInvalidations(string[] $tags) Deprecated in 6.0.0. Use `Caches::hasPendingInvalidations()` instead.
 * @method static bool isCollectingCacheInfo() Deprecated in 6.0.0. Use `Caches::isCollecting()` instead.
 * @method static void startCollectingCacheInfo(bool $withStatusChanges = true) Deprecated in 6.0.0. Use `Caches::collect()` instead.
 * @method static void collectCacheTags(array $tags) Deprecated in 6.0.0. Use `Caches::addTags()` instead.
 * @method static void setCacheExpiryDate(\DateTimeInterface $expiryDate) Deprecated in 6.0.0. Use `Caches::addExpiryDate()` instead.
 * @method static void collectCacheInfoForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element) Deprecated in 6.0.0. Use `Caches::addElement()` instead.
 * @method static array stopCollectingCacheInfo() Deprecated in 6.0.0. Use `Caches::collect()` instead.
 * @method static string[] invalidateTags(string[] $tags) Deprecated in 6.0.0. Use `Caches::invalidateTags()` instead.
 *
 * @see \CraftCms\Cms\Element\ElementCaches
 */
class ElementCaches extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Element\ElementCaches::class;
    }
}
