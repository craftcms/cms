<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\ExpirableElementInterface;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\DateTimeHelper;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Date;
use RuntimeException;

/**
 * Tracks cache tags and expiry dates across open collections.
 *
 * ```php
 * CacheContext::addTags('my-plugin:nav');
 * ```
 *
 * Element queries add tags and expiry dates to every open collection. Template blocks and GraphQL results
 * replay those dependencies on cache hits. HTTP cache integrations read them from {@see ResponseCacheability}.
 *
 * Prefix plugin tags to avoid invalidating Craft's own caches (`element`, `element::*`, `template` and `graphql`).
 * Use {@see CacheInvalidator::invalidateTags()} when the tagged content changes.
 *
 * @since 6.0.0
 */
#[Scoped]
class CacheContext
{
    /** @var list<CacheDependencies> */
    private array $collections = [];

    /**
     * Starts collecting cache dependencies. Enclosing collections also receive them.
     *
     * ```php
     * $dependencies = CacheContext::startCollecting();
     * try {
     *     $html = $this->render();
     * } finally {
     *     CacheContext::stopCollecting($dependencies);
     * }
     * ```
     *
     * @param  bool  $withNextStatusChange  Whether to query for the next status change, such as a pending entry going live.
     *                                      Pass `false` to skip the lookup unless an enclosing collection needs it.
     *                                      Expiry dates on loaded elements still count.
     */
    public function startCollecting(bool $withNextStatusChange = true): CacheDependencies
    {
        return $this->begin(null, $withNextStatusChange);
    }

    /**
     * Stops collecting for these dependencies and any nested collections left open.
     */
    public function stopCollecting(CacheDependencies $dependencies): void
    {
        $index = array_search($dependencies, $this->collections, true);
        if ($index !== false) {
            array_splice($this->collections, $index);
        }
    }

    /**
     * Returns whether any collection is open.
     */
    public function isCollecting(): bool
    {
        return $this->collections !== [];
    }

    /**
     * Adds tags to every open collection.
     *
     * @param  string|list<string>  $tags
     */
    public function addTags(string|array $tags): void
    {
        $tags = (array) $tags;
        foreach ($this->collections as $collection) {
            $collection->addTags($tags);
        }
    }

    /**
     * Adds an expiry date to every open collection. Each keeps the earliest one. Dates in the past are ignored.
     *
     * For content that's only valid for this render, call {@see noCache()}.
     */
    public function addExpiryDate(DateTimeInterface $expiryDate): void
    {
        if ($this->isCollecting() && $expiryDate->getTimestamp() >= now()->getTimestamp()) {
            $this->expireAt($expiryDate->getTimestamp());
        }
    }

    /**
     * Expires all open collections immediately. Use this for content that's only valid for this render,
     * such as a temporary image transform URL. A later expiry date can't undo it.
     *
     * Craft skips storing the template block or GraphQL result. For an expired response,
     * {@see ResponseCacheability::isCacheable()} returns `false` and Craft routes send no-cache headers.
     */
    public function noCache(): void
    {
        $this->expireAt(now()->getTimestamp());
    }

    /**
     * Adds an element's tags, and its expiry date if it has one, to every open collection.
     */
    public function addElement(ElementInterface $element): void
    {
        $current = $this->current();

        // An ID query can add the tag before Twig reads the element and its expiry date.
        if (! $current || ($element->id !== null && ! $current->registerElementId($element->id))) {
            return;
        }

        $this->addTags(['element', 'element::'.$element::class, "element::{$element->id}"]);
        $this->addElementExpiry($element);
    }

    /** @internal */
    public function startFor(object $owner, bool $withNextStatusChange = true): void
    {
        $this->begin($owner, $withNextStatusChange);
    }

    private function begin(?object $owner, bool $withNextStatusChange): CacheDependencies
    {
        return $this->collections[] = new CacheDependencies(
            $withNextStatusChange || $this->collectsNextStatusChange(),
            $owner,
        );
    }

    /** @internal */
    public function current(): ?CacheDependencies
    {
        return array_last($this->collections);
    }

    /** @internal */
    public function endFor(object $owner): CacheDependencies
    {
        for ($i = count($this->collections) - 1; $i >= 0; $i--) {
            $collection = $this->collections[$i];
            // Only stopCollecting() can unwind a collection opened by reference.
            if ($collection->owner === null) {
                break;
            }

            if ($collection->owner === $owner) {
                array_splice($this->collections, $i);

                return $collection;
            }
        }

        throw new RuntimeException('No active dependency collection for this owner.');
    }

    /**
     * @internal
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutCollecting(Closure $callback): mixed
    {
        $collections = $this->collections;
        $this->collections = [];

        try {
            return $callback();
        } finally {
            $this->collections = $collections;
        }
    }

    /**
     * @internal
     *
     * @param  list<string>  $tags
     */
    public function apply(array $tags, ?string $expiryDate): void
    {
        if (! $this->isCollecting()) {
            return;
        }

        $this->addTags($tags);
        if ($expiryDate && ($date = DateTimeHelper::toDateTime($expiryDate))) {
            // An expired dependency must also expire the enclosing caches.
            $this->expireAt($date->getTimestamp());
        }
    }

    private function expireAt(int $timestamp): void
    {
        foreach ($this->collections as $collection) {
            $collection->expireAt($timestamp);
        }
    }

    /** @internal */
    public function collectsNextStatusChange(): bool
    {
        return $this->current()->withNextStatusChange ?? false;
    }

    /** @internal */
    public function addStatusChangeDate(DateTimeInterface $date): void
    {
        // Entry queries compare dates to the end of the current minute.
        $this->expireAt(max(now()->getTimestamp(), Date::instance($date)->startOfMinute()->getTimestamp()));
    }

    /** @internal */
    public function addElementExpiry(ElementInterface $element): void
    {
        if (! $this->isCollecting() || ! $element instanceof ExpirableElementInterface) {
            return;
        }

        // Queries can deliberately load already-expired elements.
        $expiryDate = $element->getExpiryDate();
        if ($expiryDate !== null && $expiryDate->getTimestamp() > now()->getTimestamp()) {
            $this->addStatusChangeDate($expiryDate);
        }
    }
}
