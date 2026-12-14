<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\CacheCollectors;

use CraftCms\Cms\Cache\DependencyCollections;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;

/**
 * Stores and replays the dependencies of a `{% cache %}` block.
 *
 * @since 6.0.0
 */
#[Scoped]
class DependencyCollector implements CacheCollectorInterface
{
    private readonly DependencyCollections $collections;

    public function __construct()
    {
        $this->collections = app(DependencyCollections::class);
    }

    public static function key(): string
    {
        return 'dependencies';
    }

    public function begin(TemplateCacheContext $context): void
    {
        $this->collections->startFor($this);
    }

    /** @return array{tags: list<string>, expiryDate: string|null} */
    public function end(TemplateCacheContext $context): array
    {
        $collection = $this->collections->endFor($this);
        $expiry = $collection->expiryTimestamp;

        return [
            'tags' => $collection->getTags(),
            'expiryDate' => $expiry !== null ? DateTimeHelper::toIso8601(now()->setTimestamp($expiry)) : null,
        ];
    }

    public function apply(mixed $payload, TemplateCacheContext $context): void
    {
        $this->collections->apply(...self::normalizePayload($payload));
    }

    public function isCollecting(): bool
    {
        return $this->collections->isCollecting();
    }

    /** @param list<string> $tags */
    public function collectTags(array $tags): void
    {
        $this->collections->collectTags($tags);
    }

    public function setExpiryDate(DateTimeInterface $expiryDate): void
    {
        $this->collections->setExpiryDate($expiryDate);
    }

    public function collectElement(ElementInterface $element): void
    {
        $this->collections->collectElement($element);
    }

    /** @return array{TagDependency|null, int|null} */
    public function stop(): array
    {
        return $this->collections->endFor($this)->toLegacyResult();
    }

    /**
     * @internal
     *
     * @return array{tags: list<string>, expiryDate: string|null}
     */
    public static function normalizePayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            return ['tags' => [], 'expiryDate' => null];
        }

        $tags = array_is_list($payload) ? $payload : ($payload['tags'] ?? []);

        return [
            'tags' => array_values(array_filter($tags, is_string(...))),
            'expiryDate' => is_string($payload['expiryDate'] ?? null) ? $payload['expiryDate'] : null,
        ];
    }

    /**
     * @return array{tags: list<string>, expiryDate: string|null}
     *
     * @deprecated in 6.0.0.
     */
    public static function normalizeCacheInfo(mixed $payload): array
    {
        Deprecator::log('DependencyCollector::normalizeCacheInfo', '`DependencyCollector::normalizeCacheInfo()` has been deprecated.');

        return self::normalizePayload($payload);
    }
}
