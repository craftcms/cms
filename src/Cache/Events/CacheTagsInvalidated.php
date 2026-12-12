<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache\Events;

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;

/**
 * Fired when Craft invalidates the caches tagged with any of {@see $tags}: element tags, such as `element::5`, when
 * elements change, or custom tags invalidated with {@see Caches::invalidateTags()}.
 *
 * Inside a database transaction, the event can fire before the caches are cleared, which happens once it commits.
 * Listeners that purge other caches, such as HTTP caches, should send their purges when the request or job ends,
 * as `craftcms/http-cache` does, so a purged cache isn't refilled with content from before the commit.
 *
 * It's not the `TagsInvalidated` event of `craftcms/laravel-dependency-aware-cache`, which fires when the cache store
 * clears the tags, and carries no element.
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
