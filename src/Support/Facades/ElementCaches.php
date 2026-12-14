<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static array invalidateAll()
 * @method static array invalidateForElementType(string $elementType)
 * @method static array invalidateForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static mixed deferInvalidations(callable $callback) Deprecated in 6.0.0. Use `CacheInvalidator::deferInvalidations()` instead.
 * @method static bool hasAnyPendingInvalidations() Deprecated in 6.0.0. Use `CacheInvalidator::hasPending()` instead.
 * @method static bool hasPendingInvalidations(string[] $tags) Deprecated in 6.0.0. Use `CacheInvalidator::hasPending()` instead.
 * @method static bool isCollectingCacheInfo() Deprecated in 6.0.0. Use `CacheContext::isCollecting()` instead.
 * @method static void startCollectingCacheInfo(bool $withStatusChanges = true) Deprecated in 6.0.0. Use `CacheContext::startCollecting()` instead.
 * @method static void collectCacheTags(array $tags) Deprecated in 6.0.0. Use `CacheContext::addTags()` instead.
 * @method static void setCacheExpiryDate(\DateTimeInterface $expiryDate) Deprecated in 6.0.0. Use `CacheContext::addExpiryDate()` instead.
 * @method static void collectCacheInfoForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element) Deprecated in 6.0.0. Use `CacheContext::addElement()` instead.
 * @method static array stopCollectingCacheInfo() Deprecated in 6.0.0. Use `CacheContext::stopCollecting()` instead.
 * @method static string[] invalidateTags(string[] $tags) Deprecated in 6.0.0. Use `CacheInvalidator::invalidateTags()` instead.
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
