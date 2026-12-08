<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Invalidates the caches of elements when they change, through their element tags, such as `element::5`.
 *
 * Element queries add these tags to every open collection. For custom tags, collecting and invalidating, use
 * {@see Caches}.
 *
 * @since 6.0.0
 */
#[Singleton]
class ElementCaches
{
    public function __construct(
        private readonly Caches $caches,
    ) {}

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
        $this->caches->queueInvalidations($tags);

        DB::afterCommit(function () use ($tags, $element): void {
            // Flush before the events, because a listener that throws makes Laravel skip the flush queued after this
            // callback. A deferInvalidations() call that's still collecting flushes once it returns.
            if (! $this->caches->isDeferring()) {
                $this->caches->invalidatePendingTags();
            }

            $this->dispatchEvents($tags, $element);
        });
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::deferInvalidations()} instead.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function deferInvalidations(callable $callback): mixed
    {
        self::deprecated('deferInvalidations()', 'Caches::deferInvalidations()');

        return $this->caches->deferInvalidations($callback);
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::hasPendingInvalidations()} instead.
     */
    public function hasAnyPendingInvalidations(): bool
    {
        self::deprecated('hasAnyPendingInvalidations()', 'Caches::hasPendingInvalidations()');

        return $this->caches->hasPendingInvalidations();
    }

    /**
     * @param  string[]  $tags
     *
     * @deprecated in 6.0.0. Use {@see Caches::hasPendingInvalidations()} instead.
     */
    public function hasPendingInvalidations(array $tags): bool
    {
        self::deprecated('hasPendingInvalidations()', 'Caches::hasPendingInvalidations()');

        return $this->caches->hasPendingInvalidations($tags);
    }

    /**
     * @param  string[]  $tags
     * @return list<string>
     *
     * @deprecated in 6.0.0. Use {@see Caches::invalidateTags()} instead.
     */
    public function invalidateTags(array $tags): array
    {
        self::deprecated('invalidateTags()', 'Caches::invalidateTags()');

        return $this->caches->invalidateTags($tags);
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::isCollecting()} instead.
     */
    public function isCollectingCacheInfo(): bool
    {
        self::deprecated('isCollectingCacheInfo()', 'Caches::isCollecting()');

        // As in beta.3, the response's own collection doesn't count.
        return app(DependencyCollector::class)->isCollecting() && ! app(ResponseCacheability::class)->isInnermost();
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::collect()} instead.
     */
    public function startCollectingCacheInfo(bool $withStatusChanges = true): void
    {
        self::deprecated('startCollectingCacheInfo()', 'Caches::collect()');

        app(DependencyCollector::class)->startCollecting($withStatusChanges);
    }

    /**
     * @param  list<string>  $tags
     *
     * @deprecated in 6.0.0. Use {@see Caches::addTags()} instead.
     */
    public function collectCacheTags(array $tags): void
    {
        self::deprecated('collectCacheTags()', 'Caches::addTags()');

        $this->caches->addTags($tags);
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::addExpiryDate()} instead.
     */
    public function setCacheExpiryDate(DateTimeInterface $expiryDate): void
    {
        self::deprecated('setCacheExpiryDate()', 'Caches::addExpiryDate()');

        $this->caches->addExpiryDate($expiryDate);
    }

    /**
     * @deprecated in 6.0.0. Use {@see Caches::addElement()} instead.
     */
    public function collectCacheInfoForElement(ElementInterface $element): void
    {
        self::deprecated('collectCacheInfoForElement()', 'Caches::addElement()');

        $this->caches->addElement($element);
    }

    /**
     * @return array{TagDependency|null, int|null}
     *
     * @deprecated in 6.0.0. Use {@see Caches::collect()} instead.
     */
    public function stopCollectingCacheInfo(): array
    {
        self::deprecated('stopCollectingCacheInfo()', 'Caches::collect()');

        // As in beta.3, this can't stop the response's own collection.
        if (app(ResponseCacheability::class)->isInnermost()) {
            throw new RuntimeException('Element cache invalidation tags are not currently being collected.');
        }

        return app(DependencyCollector::class)->stop();
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    private function invalidate(array $tags, ?ElementInterface $element = null): array
    {
        $this->caches->queueInvalidations($tags);
        $this->dispatchEvents($tags, $element);

        return $tags;
    }

    /**
     * Fires {@see CacheTagsInvalidated}, then the deprecated {@see ElementCachesInvalidated} for listeners that
     * haven't moved to it yet.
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
