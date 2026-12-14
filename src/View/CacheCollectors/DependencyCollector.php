<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\CacheCollectors;

use CraftCms\Cms\Cache\CacheContext;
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
    private readonly CacheContext $cacheContext;

    public function __construct()
    {
        $this->cacheContext = app(CacheContext::class);
    }

    public static function key(): string
    {
        return 'dependencies';
    }

    public function begin(TemplateCacheContext $context): void
    {
        $this->cacheContext->startFor($this);
    }

    /** @return array{tags: list<string>, expiryDate: string|null} */
    public function end(TemplateCacheContext $context): array
    {
        $dependencies = $this->cacheContext->endFor($this);
        $expiry = $dependencies->getExpiryDate();

        return [
            'tags' => $dependencies->getTags(),
            'expiryDate' => $expiry !== null ? DateTimeHelper::toIso8601($expiry->setTimezone(now()->getTimezone())) : null,
        ];
    }

    public function apply(mixed $payload, TemplateCacheContext $context): void
    {
        $this->cacheContext->apply(...self::normalizePayload($payload));
    }

    public function isCollecting(): bool
    {
        return $this->cacheContext->isCollecting();
    }

    /** @param list<string> $tags */
    public function collectTags(array $tags): void
    {
        $this->cacheContext->addTags($tags);
    }

    public function setExpiryDate(DateTimeInterface $expiryDate): void
    {
        $this->cacheContext->addExpiryDate($expiryDate);
    }

    public function collectElement(ElementInterface $element): void
    {
        $this->cacheContext->addElement($element);
    }

    /** @return array{TagDependency|null, int|null} */
    public function stop(): array
    {
        $dependencies = $this->cacheContext->endFor($this);

        return [$dependencies->getTagDependency(), $dependencies->getDuration()];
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
     * @deprecated in 6.0.0. {@see CacheContext::startCollecting()} collects tags and expiry dates even on cache hits.
     */
    public static function normalizeCacheInfo(mixed $payload): array
    {
        Deprecator::log(
            'DependencyCollector::normalizeCacheInfo',
            '`DependencyCollector::normalizeCacheInfo()` has been deprecated. '
            .'`CacheContext::startCollecting()` collects tags and expiry dates even on cache hits. '
            .'Use `getTags()` and `getExpiryDate()` on the returned `CacheDependencies` object.',
        );

        return self::normalizePayload($payload);
    }
}
