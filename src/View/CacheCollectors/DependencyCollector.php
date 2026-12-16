<?php

declare(strict_types=1);

namespace CraftCms\Cms\View\CacheCollectors;

use CraftCms\Cms\Cache\CacheDependencies;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeInterface;
use Illuminate\Container\Attributes\Scoped;
use RuntimeException;

/**
 * @since 6.0.0
 * @deprecated in 6.0.0. Use {@see CacheDependencyCollector} instead.
 */
#[Scoped]
class DependencyCollector implements CacheCollectorInterface
{
    /**
     * Collections started through this class, innermost last.
     *
     * @var list<CacheDependencies>
     */
    private array $collections = [];

    public function __construct(
        private readonly CacheDependencyCollector $dependencyCollector,
    ) {}

    public static function key(): string
    {
        return 'dependencies';
    }

    public function begin(TemplateCacheContext $context): void
    {
        self::deprecated();
        $this->start(true);
    }

    /** @internal */
    public function start(bool $withStatusChanges): void
    {
        $this->collections[] = $this->dependencyCollector->start($withStatusChanges);
    }

    /** @return array{tags: list<string>, expiryDate: string|null} */
    public function end(TemplateCacheContext $context): array
    {
        self::deprecated();
        $dependencies = $this->finish();
        $expiry = $dependencies->getExpiryDate();

        return [
            'tags' => $dependencies->getTags(),
            'expiryDate' => $expiry !== null ? DateTimeHelper::toIso8601($expiry->setTimezone(now()->getTimezone())) : null,
        ];
    }

    public function apply(mixed $payload, TemplateCacheContext $context): void
    {
        self::deprecated();
        ['tags' => $tags, 'expiryDate' => $expiryDate] = self::normalizePayload($payload);
        $expiry = DateTimeHelper::toDateTime($expiryDate);
        $this->dependencyCollector->apply($tags, $expiry ? $expiry->getTimestamp() : null);
    }

    public function isCollecting(): bool
    {
        // Legacy callers saw template and GraphQL collections, but not the response itself.
        $current = $this->dependencyCollector->current();

        return $current !== null && ! app(ResponseCacheability::class)->isResponseCollection($current);
    }

    /** @param list<string> $tags */
    public function collectTags(array $tags): void
    {
        self::deprecated();
        $this->dependencyCollector->addTags($tags);
    }

    public function setExpiryDate(DateTimeInterface $expiryDate): void
    {
        self::deprecated();
        $this->dependencyCollector->addExpiryDate($expiryDate);
    }

    public function collectElement(ElementInterface $element): void
    {
        self::deprecated();
        $this->dependencyCollector->addElement($element);
    }

    /** @return array{TagDependency|null, int|null} */
    public function stop(): array
    {
        $dependencies = $this->finish();

        return [$dependencies->getTagDependency(), $dependencies->getDuration()];
    }

    private function finish(): CacheDependencies
    {
        $dependencies = array_last($this->collections);

        // Legacy callers can only stop the innermost collection, and only one they started.
        if ($dependencies === null || $this->dependencyCollector->current() !== $dependencies) {
            throw new RuntimeException('Element cache invalidation tags are not currently being collected.');
        }

        array_pop($this->collections);
        $this->dependencyCollector->stop($dependencies);

        return $dependencies;
    }

    private static function deprecated(): void
    {
        Deprecator::log(self::class, '`View\CacheCollectors\DependencyCollector` has been deprecated. Use `Cache\CacheDependencyCollector` instead.');
    }

    /** @return array{tags: list<string>, expiryDate: string|null} */
    private static function normalizePayload(mixed $payload): array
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
     * @deprecated in 6.0.0. {@see CacheDependencyCollector::start()} collects tags and expiry dates even on cache hits.
     */
    public static function normalizeCacheInfo(mixed $payload): array
    {
        Deprecator::log(
            'DependencyCollector::normalizeCacheInfo',
            '`DependencyCollector::normalizeCacheInfo()` has been deprecated. '
            .'`CacheDependencyCollector::start()` collects tags and expiry dates even on cache hits. '
            .'Use `getTags()` and `getExpiryDate()` on the returned `CacheDependencies` object.',
        );

        return self::normalizePayload($payload);
    }
}
