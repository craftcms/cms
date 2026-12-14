<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\ExpirableElementInterface;
use CraftCms\Cms\Support\DateTimeHelper;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Date;
use RuntimeException;

/**
 * Adds dependencies to every open collection so parents can read them before a child closes.
 *
 * @since 6.0.0
 *
 * @internal
 */
#[Scoped]
class DependencyCollections
{
    /** @var list<DependencyCollection> */
    private array $collections = [];

    public function start(bool $withNextStatusChange = true): DependencyCollection
    {
        return $this->begin(null, $withNextStatusChange);
    }

    public function startFor(object $owner, bool $withNextStatusChange = true): void
    {
        $this->begin($owner, $withNextStatusChange);
    }

    private function begin(?object $owner, bool $withNextStatusChange): DependencyCollection
    {
        return $this->collections[] = new DependencyCollection(
            $withNextStatusChange || $this->collectsNextStatusChange(),
            $owner,
        );
    }

    public function isCollecting(): bool
    {
        return $this->collections !== [];
    }

    public function current(): ?DependencyCollection
    {
        return array_last($this->collections);
    }

    /** Close the collection and any children left open by an exception. */
    public function end(DependencyCollection $collection): void
    {
        $index = array_search($collection, $this->collections, true);
        if ($index !== false) {
            array_splice($this->collections, $index);
        }
    }

    public function endFor(object $owner): DependencyCollection
    {
        for ($i = count($this->collections) - 1; $i >= 0; $i--) {
            $collection = $this->collections[$i];
            // Only end() can unwind a collection opened by reference.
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

    /** @param list<string> $tags */
    public function collectTags(array $tags): void
    {
        foreach ($this->collections as $collection) {
            $collection->addTags($tags);
        }
    }

    /** @param list<string> $tags */
    public function apply(array $tags, ?string $expiryDate): void
    {
        if (! $this->isCollecting()) {
            return;
        }

        $this->collectTags($tags);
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

    public function setExpiryDate(DateTimeInterface $expiryDate): void
    {
        if ($this->isCollecting() && $expiryDate->getTimestamp() >= now()->getTimestamp()) {
            $this->expireAt($expiryDate->getTimestamp());
        }
    }

    public function noCache(): void
    {
        $this->expireAt(now()->getTimestamp());
    }

    public function collectsNextStatusChange(): bool
    {
        return $this->current()->withNextStatusChange ?? false;
    }

    public function setStatusChangeDate(DateTimeInterface $date): void
    {
        // Entry queries compare dates to the end of the current minute.
        $this->expireAt(max(now()->getTimestamp(), Date::instance($date)->startOfMinute()->getTimestamp()));
    }

    public function collectElementExpiry(ElementInterface $element): void
    {
        if (! $this->isCollecting() || ! $element instanceof ExpirableElementInterface) {
            return;
        }

        // Queries can deliberately load already-expired elements.
        $expiryDate = $element->getExpiryDate();
        if ($expiryDate !== null && $expiryDate->getTimestamp() > now()->getTimestamp()) {
            $this->setStatusChangeDate($expiryDate);
        }
    }

    public function collectElement(ElementInterface $element): void
    {
        $current = $this->current();

        // An ID query can add the tag before Twig reads the element and its expiry date.
        if (! $current || ($element->id !== null && ! $current->registerElementId($element->id))) {
            return;
        }

        $this->collectTags(['element', 'element::'.$element::class, "element::{$element->id}"]);
        $this->collectElementExpiry($element);
    }
}
