<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache\Events;

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;

/**
 * Craft fires this event when {@see ElementCaches} invalidates element tags or {@see CacheInvalidator::invalidateTags()}
 * invalidates custom tags.
 *
 * The event can fire before a transaction commits. Defer HTTP purges until the request or job ends,
 * as `craftcms/http-cache` does. Otherwise a cache could refill with stale content before the commit.
 *
 * `craftcms/laravel-dependency-aware-cache` fires `TagsInvalidated` when the store clears the tags.
 * That event carries no element.
 *
 * @since 6.0.0
 */
class CacheTagsInvalidated
{
    public function __construct(
        /**
         * @var list<string> The tags being invalidated
         */
        public array $tags,

        /**
         * @var ElementInterface|null The element whose caches are being invalidated, if this was triggered from
         *                            {@see ElementCaches::invalidateForElement()}. Draft and revision invalidations
         *                            have one, so listeners can skip caches that visitors never see.
         */
        public ?ElementInterface $element = null,
    ) {}
}
