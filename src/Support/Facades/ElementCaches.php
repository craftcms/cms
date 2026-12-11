<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static mixed deferInvalidations(callable $callback)
 * @method static bool hasAnyPendingInvalidations()
 * @method static bool hasPendingInvalidations(string[] $tags)
 * @method static bool isCollectingCacheInfo()
 * @method static void startCollectingCacheInfo(bool $withStatusChanges = true)
 * @method static void collectCacheTags(array $tags)
 * @method static void setCacheExpiryDate(\DateTimeInterface $expiryDate)
 * @method static void collectCacheInfoForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static array stopCollectingCacheInfo()
 * @method static array invalidateAll()
 * @method static array invalidateForElementType(string $elementType)
 * @method static array invalidateForElement(\CraftCms\Cms\Element\Contracts\ElementInterface $element)
 * @method static string[] invalidateTags(string[] $tags)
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
