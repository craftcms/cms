<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cache\CacheContext;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Invalidates element tags such as `element::5` when elements change.
 * Use {@see CacheContext} to collect dependencies and {@see CacheInvalidator} to invalidate custom tags.
 *
 * @since 6.0.0
 */
#[Singleton]
class ElementCaches
{
    public function __construct(
        private readonly CacheInvalidator $cacheInvalidator,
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
     * @deprecated in 6.0.0. Use {@see CacheContext::isCollecting()} instead.
     */
    public function isCollectingCacheInfo(): bool
    {
        self::deprecated('isCollectingCacheInfo()', 'CacheContext::isCollecting()');

        // Legacy callers saw template and GraphQL collections, but not the response itself.
        $current = app(CacheContext::class)->current();

        return $current !== null && ! app(ResponseCacheability::class)->isResponseCollection($current);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheContext::startCollecting()} instead.
     */
    public function startCollectingCacheInfo(bool $withStatusChanges = true): void
    {
        self::deprecated('startCollectingCacheInfo()', 'CacheContext::startCollecting()');

        app(CacheContext::class)->startFor($this, $withStatusChanges);
    }

    /**
     * @param  list<string>  $tags
     *
     * @deprecated in 6.0.0. Use {@see CacheContext::addTags()} instead.
     */
    public function collectCacheTags(array $tags): void
    {
        self::deprecated('collectCacheTags()', 'CacheContext::addTags()');

        app(CacheContext::class)->addTags($tags);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheContext::addExpiryDate()} instead.
     */
    public function setCacheExpiryDate(DateTimeInterface $expiryDate): void
    {
        self::deprecated('setCacheExpiryDate()', 'CacheContext::addExpiryDate()');

        app(CacheContext::class)->addExpiryDate($expiryDate);
    }

    /**
     * @deprecated in 6.0.0. Use {@see CacheContext::addElement()} instead.
     */
    public function collectCacheInfoForElement(ElementInterface $element): void
    {
        self::deprecated('collectCacheInfoForElement()', 'CacheContext::addElement()');

        app(CacheContext::class)->addElement($element);
    }

    /**
     * @return array{TagDependency|null, int|null}
     *
     * @deprecated in 6.0.0. Use {@see CacheContext::stopCollecting()} instead.
     */
    public function stopCollectingCacheInfo(): array
    {
        self::deprecated('stopCollectingCacheInfo()', 'CacheContext::stopCollecting()');

        $cacheContext = app(CacheContext::class);
        if ($cacheContext->current()?->owner !== $this) {
            throw new RuntimeException('Element cache invalidation tags are not currently being collected.');
        }

        $dependencies = $cacheContext->endFor($this);

        return [$dependencies->getTagDependency(), $dependencies->getDuration()];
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
