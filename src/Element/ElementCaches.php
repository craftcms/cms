<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Invalidates element tags such as `element::5` when elements change.
 * Use {@see CacheDependencyCollector} to collect dependencies and {@see CacheInvalidator} to invalidate custom tags.
 *
 * @since 6.0.0
 */
#[Singleton]
class ElementCaches
{
    private readonly CacheInvalidator $cacheInvalidator;

    /** Manual construction without arguments, as in beta.4, resolves the invalidator from the container. */
    public function __construct(?CacheInvalidator $cacheInvalidator = null)
    {
        $this->cacheInvalidator = $cacheInvalidator ?? app(CacheInvalidator::class);
    }

    /**
     * Invalidates the caches of every element.
     *
     * @return list<string>
     */
    public function invalidateAll(): array
    {
        return $this->invalidate(['element']);
    }

    /**
     * Invalidates the caches of every element of a type.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @return list<string>
     */
    public function invalidateForElementType(string $elementType): array
    {
        return $this->invalidate(["element::$elementType"]);
    }

    /**
     * Invalidates an element’s caches.
     *
     * @return list<string>
     */
    public function invalidateForElement(ElementInterface $element): array
    {
        return $this->invalidate($this->tagsForElement($element), $element);
    }

    /**
     * Invalidates an element’s caches like {@see invalidateForElement()}, but fires the events once the open
     * transaction commits rather than right away. If the transaction rolls back, they never fire.
     *
     * @internal
     */
    public function invalidateForElementAfterCommit(ElementInterface $element): void
    {
        $tags = $this->tagsForElement($element);
        $this->cacheInvalidator->queueTags($tags);

        DB::afterCommit(function () use ($tags, $element): void {
            // Flush before the events, because a listener that throws makes Laravel skip the flush queued after this
            // callback. A deferInvalidations() call that's still collecting flushes once it returns.
            if (! $this->cacheInvalidator->isDeferring()) {
                $this->cacheInvalidator->invalidatePendingTags();
            }

            $this->dispatchEvents($tags, $element);
        });
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheInvalidator::deferInvalidations()} instead.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function deferInvalidations(callable $callback): mixed
    {
        self::deprecated('deferInvalidations()', 'CacheInvalidator::deferInvalidations()');

        return $this->cacheInvalidator->deferInvalidations($callback);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheInvalidator::hasPending()} instead.
     */
    public function hasAnyPendingInvalidations(): bool
    {
        self::deprecated('hasAnyPendingInvalidations()', 'CacheInvalidator::hasPending()');

        return $this->cacheInvalidator->hasPending();
    }

    /**
     * @param  string[]  $tags
     *
     * @deprecated in 6.0.0. Use {@see CacheInvalidator::hasPending()} instead.
     */
    public function hasPendingInvalidations(array $tags): bool
    {
        self::deprecated('hasPendingInvalidations()', 'CacheInvalidator::hasPending()');

        return $this->cacheInvalidator->hasPending($tags);
    }

    /**
     * @param  string[]  $tags
     * @return list<string>
     *
     * @deprecated in 6.0.0. Use {@see CacheInvalidator::invalidateTags()} instead.
     */
    public function invalidateTags(array $tags): array
    {
        self::deprecated('invalidateTags()', 'CacheInvalidator::invalidateTags()');

        return $this->cacheInvalidator->invalidateTags($tags);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::isCollecting()} instead.
     */
    public function isCollectingCacheInfo(): bool
    {
        self::deprecated('isCollectingCacheInfo()', 'CacheDependencyCollector::isCollecting()');

        return app(DependencyCollector::class)->isCollecting();
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::start()} instead.
     */
    public function startCollectingCacheInfo(bool $withStatusChanges = true): void
    {
        self::deprecated('startCollectingCacheInfo()', 'CacheDependencyCollector::start()');

        app(DependencyCollector::class)->start($withStatusChanges);
    }

    /**
     * @param  list<string>  $tags
     *
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::addTags()} instead.
     */
    public function collectCacheTags(array $tags): void
    {
        self::deprecated('collectCacheTags()', 'CacheDependencyCollector::addTags()');

        app(CacheDependencyCollector::class)->addTags($tags);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::addExpiryDate()} instead.
     */
    public function setCacheExpiryDate(DateTimeInterface $expiryDate): void
    {
        self::deprecated('setCacheExpiryDate()', 'CacheDependencyCollector::addExpiryDate()');

        app(CacheDependencyCollector::class)->addExpiryDate($expiryDate);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::addElement()} instead.
     */
    public function collectCacheInfoForElement(ElementInterface $element): void
    {
        self::deprecated('collectCacheInfoForElement()', 'CacheDependencyCollector::addElement()');

        app(CacheDependencyCollector::class)->addElement($element);
    }

    /**
     * @return array{TagDependency|null, int|null}
     *
     * @deprecated in 6.0.0. Use {@see CacheDependencyCollector::stop()} instead.
     */
    public function stopCollectingCacheInfo(): array
    {
        self::deprecated('stopCollectingCacheInfo()', 'CacheDependencyCollector::stop()');

        return app(DependencyCollector::class)->stop();
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    private function invalidate(array $tags, ?ElementInterface $element = null): array
    {
        $this->cacheInvalidator->queueTags($tags);
        $this->dispatchEvents($tags, $element);

        return $tags;
    }

    /**
     * Keep existing listeners working until they migrate to {@see CacheTagsInvalidated}.
     *
     * @param  list<string>  $tags
     */
    private function dispatchEvents(array $tags, ?ElementInterface $element): void
    {
        event(new CacheTagsInvalidated($tags, $element));
        event(new ElementCachesInvalidated($tags, $element));
    }

    private static function deprecated(string $method, string $replacement): void
    {
        Deprecator::log("ElementCaches::$method", "`ElementCaches::$method` has been deprecated. Use `$replacement` instead.");
    }

    /** @return list<string> */
    private function tagsForElement(ElementInterface $element): array
    {
        $elementClass = $element::class;
        $tags = [
            "element::{$elementClass}::*",
            "element::{$element->id}",
        ];

        $rootElement = $element;

        if ($element instanceof NestedElementInterface) {
            try {
                $owner = $element->getOwner();
            } catch (RuntimeException) {
                $owner = null;
            }

            if ($owner) {
                $tags[] = "element::{$owner->id}";

                try {
                    $rootElement = $owner->getRootOwner();
                } catch (Throwable) {
                    $rootElement = $owner;
                }
            }
        }

        if ($rootElement->getIsDraft()) {
            $tags[] = "element::{$elementClass}::drafts";

            return $tags;
        }

        if ($rootElement->getIsRevision()) {
            $tags[] = "element::{$elementClass}::revisions";

            return $tags;
        }

        foreach ($element->getCacheTags() as $tag) {
            if (! str_starts_with($tag, 'element::')) {
                $tag = "element::{$elementClass}::{$tag}";
            }

            $tags[] = $tag;
        }

        return $tags;
    }
}
