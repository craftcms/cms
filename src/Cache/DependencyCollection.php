<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeImmutable;

/**
 * Tracks dependencies for one response, template block or callback.
 *
 * @since 6.0.0
 *
 * @internal
 */
class DependencyCollection
{
    /** @var array<array-key, true> */
    private array $tags = [];

    /** @var array<int, true> */
    private array $elementIds = [];

    public private(set) ?int $expiryTimestamp = null;

    public function __construct(
        public readonly bool $withNextStatusChange,
        public readonly ?object $owner,
    ) {}

    /** @param list<string> $tags */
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

    /** Returns false if this collection already processed the element. */
    public function registerElementId(int $id): bool
    {
        if (isset($this->elementIds[$id])) {
            return false;
        }

        $this->elementIds[$id] = true;

        return true;
    }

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

    /** @return array{TagDependency|null, int|null} */
    public function toLegacyResult(): array
    {
        $tags = $this->getTags();

        return [
            $tags === [] ? null : new TagDependency($tags),
            $this->expiryTimestamp === null ? null : max(0, $this->expiryTimestamp - now()->getTimestamp()),
        ];
    }
}
