<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeImmutable;

/**
 * Cache tags and the earliest expiry date collected by {@see CacheDependencyCollector::start()}.
 *
 * @since 6.0.0
 */
class CacheDependencies
{
    /** @var array<array-key, true> */
    private array $tags = [];

    /** @internal */
    public private(set) ?int $expiryTimestamp = null;

    /** @internal */
    public function __construct(
        /** @internal */
        public readonly bool $withNextStatusChange,
        /** @internal */
        public readonly ?object $owner,
    ) {}

    /**
     * @internal
     *
     * @param  list<string>  $tags
     */
    public function addTags(array $tags): void
    {
        foreach ($tags as $tag) {
            if ($tag !== '') {
                $this->tags[$tag] = true;
            }
        }
    }

    /** @return list<string> */
    public function getTags(): array
    {
        // PHP turns numeric string keys into integers.
        return array_map(strval(...), array_keys($this->tags));
    }

    /** @internal */
    public function expireAt(int $timestamp): void
    {
        if ($this->expiryTimestamp === null || $timestamp < $this->expiryTimestamp) {
            $this->expiryTimestamp = $timestamp;
        }
    }

    public function getExpiryDate(): ?DateTimeImmutable
    {
        return $this->expiryTimestamp === null ? null : new DateTimeImmutable('@'.$this->expiryTimestamp);
    }

    /**
     * Returns the remaining seconds, zero if expired, or null if no expiry date was collected.
     */
    public function getDuration(): ?int
    {
        return $this->expiryTimestamp === null ? null : max(0, $this->expiryTimestamp - now()->getTimestamp());
    }

    /** @internal */
    public function getTagDependency(): ?TagDependency
    {
        $tags = $this->getTags();

        return $tags === [] ? null : new TagDependency($tags);
    }
}
