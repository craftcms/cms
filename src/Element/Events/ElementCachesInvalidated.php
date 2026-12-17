<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Events;

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;

/**
 * Fired when Craft invalidates the caches of elements: from {@see ElementCaches::invalidateAll()},
 * {@see ElementCaches::invalidateForElementType()} and {@see ElementCaches::invalidateForElement()}.
 *
 * @since 6.0.0
 * @deprecated in 6.0.0. Listen to {@see CacheTagsInvalidated} instead, which also fires for custom tags invalidated
 * with {@see CacheInvalidator::invalidateTags()}.
 */
class ElementCachesInvalidated
{
    public function __construct(
        /**
         * @var string[] The tags being invalidated
         */
        public array $tags,

        /**
         * @var ElementInterface|null The element whose caches are being invalidated, if this was triggered from {@see ElementCaches::invalidateForElement()}.
         */
        public ?ElementInterface $element = null,
    ) {}
}
