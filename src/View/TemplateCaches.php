<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

use function request;

/**
 * @since 6.0.0
 */
#[Scoped]
class TemplateCaches
{
    private ?bool $enabled = null;

    private ?bool $enabledGlobally = null;

    private ?string $path = null;

    /**
     * @var list<CacheCollectorInterface>|null
     */
    private ?array $collectors = null;

    public function __construct(
        private readonly DependencyCollector $dependencyCollector,
        private readonly TemplateCacheCollectors $cacheCollectors,
        private readonly Caches $caches,
    ) {}

    public function getTemplateCache(string $key, bool $global, bool $registerResources = false): ?string
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return null;
        }

        $context = $this->context($key, $global, $registerResources);
        $data = $this->normalizeCachedValue(DependencyCache::get($context->cacheKey));

        if ($data === null || $this->caches->hasPendingInvalidations($data['tags'])) {
            return null;
        }

        $this->applyCachedPayload($data, $context);

        return $data['result'];
    }

    public function startTemplateCache(bool $withResources = false, bool $global = false): void
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return;
        }

        $context = new TemplateCacheContext(
            cacheKey: '',
            global: $global,
            resources: $withResources,
        );

        foreach ($this->collectors() as $collector) {
            $collector->begin($context);
        }
    }

    /**
     * Closes a cache frame started with `startTemplateCache()` without storing anything, such as
     * when the cached block throws. Assets registered inside it are dropped along with its output.
     */
    public function abortTemplateCache(bool $global = false): void
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return;
        }

        $context = new TemplateCacheContext(
            cacheKey: '',
            global: $global,
            resources: true,
        );

        foreach ($this->collectors() as $collector) {
            $collector->end($context);
        }
    }

    public function endTemplateCache(string $key, bool $global, ?string $duration, mixed $expiration, string $body, bool $withResources = false): void
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return;
        }

        $context = $this->context($key, $global, $withResources);
        $tags = [];
        $expiryDate = null;
        $collectorPayloads = [];

        // So the page gets the tag on a miss too, as it does when a hit applies the stored tags.
        $this->dependencyCollector->collectTags(['template']);

        foreach ($this->collectors() as $collector) {
            $payload = $collector->end($context);

            if ($collector instanceof DependencyCollector) {
                ['tags' => $tags, 'expiryDate' => $expiryDate] = DependencyCollector::normalizePayload($payload);

                continue;
            }
            if ($payload === null) {
                continue;
            }
            if ($payload === []) {
                continue;
            }
            if ($payload === false) {
                continue;
            }

            $collectorPayloads[$collector::key()] = $payload;
        }

        $this->applyNonDependencyCollectorPayloads($collectorPayloads, $context);

        $duration = $this->normalizeDuration($duration, $expiration);
        $maxDuration = $this->durationUntil($expiryDate);

        if ($maxDuration === 0 || $this->caches->hasPendingInvalidations($tags)) {
            return;
        }

        if ($maxDuration !== null) {
            $duration = $duration ? min($duration, $maxDuration) : $maxDuration;
        }

        DependencyCache::put(
            $context->cacheKey,
            [
                'result' => $body,
                'tags' => $tags,
                'expiryDate' => $expiryDate,
                'collectors' => $collectorPayloads,
            ],
            $duration,
            new TagDependency($tags),
        );
    }

    /**
     * @return list<CacheCollectorInterface>
     */
    private function collectors(): array
    {
        if (isset($this->collectors)) {
            return $this->collectors;
        }

        $this->collectors = array_map(
            function (string $type): CacheCollectorInterface {
                $collector = app($type);

                if (! $collector instanceof CacheCollectorInterface) {
                    throw new InvalidArgumentException(sprintf('Template cache collector [%s] must implement [%s].', $type, CacheCollectorInterface::class));
                }

                return $collector;
            },
            $this->cacheCollectors->types()->all(),
        );

        return $this->collectors;
    }

    /**
     * Applies everything that was stored with a cached fragment.
     *
     * The tags and expiry date are stored apart from the other collectors' payloads because they also build the
     * fragment's tag dependency when it's stored.
     *
     * @param  array{result: string, tags: list<string>, expiryDate: string|null, collectors: array<string, mixed>}  $data
     */
    private function applyCachedPayload(array $data, TemplateCacheContext $context): void
    {
        $this->dependencyCollector->apply(['tags' => $data['tags'], 'expiryDate' => $data['expiryDate']], $context);
        $this->applyNonDependencyCollectorPayloads($data['collectors'], $context);
    }

    /** @param array<string, mixed> $payloads */
    private function applyNonDependencyCollectorPayloads(array $payloads, TemplateCacheContext $context): void
    {
        foreach ($this->collectors() as $collector) {
            if ($collector instanceof DependencyCollector) {
                continue;
            }

            if (! array_key_exists($collector::key(), $payloads)) {
                continue;
            }

            $collector->apply($payloads[$collector::key()], $context);
        }
    }

    private function isTemplateCachingEnabled(bool $global): bool
    {
        if ($this->enabled === null || $this->enabledGlobally === null) {
            if (! Cms::config()->templates->enableCaching) {
                $this->enabled = false;
                $this->enabledGlobally = false;
            } elseif (request()->isPreview() || request()->getHadToken() || request()->getHadSiteToken()) {
                $this->enabled = false;
                $this->enabledGlobally = false;
            } else {
                $this->enabled = ! app()->runningInConsole();
                $this->enabledGlobally = true;
            }
        }

        return $global ? $this->enabledGlobally : $this->enabled;
    }

    private function context(string $key, bool $global, bool $resources): TemplateCacheContext
    {
        return new TemplateCacheContext(
            cacheKey: $this->cacheKey($key, $global),
            global: $global,
            resources: $resources,
        );
    }

    private function cacheKey(string $key, bool $global): string
    {
        $cacheKey = sprintf('template::%s::%s', $key, Sites::getCurrentSite()->id);

        if (! $global) {
            $cacheKey .= '::'.$this->path();
        }

        return $cacheKey;
    }

    private function path(): string
    {
        if (isset($this->path)) {
            return $this->path;
        }

        if (app()->runningInConsole()) {
            throw new InvalidArgumentException('Not possible to determine the request path for console commands.');
        }

        $isCpRequest = request()->isCpRequest();
        $path = request()->craftPath();

        $pageParam = Cms::config()->routing->getPageTriggerParam();
        $pageNum = AbstractPaginator::resolveCurrentPage($pageParam);

        $this->path = ($isCpRequest ? 'cp:' : 'site:').$path;

        if ($pageNum !== 1) {
            $this->path .= sprintf('?%s=%s', $pageParam, $pageNum);
        }

        return $this->path;
    }

    /**
     * Returns a stored fragment, or `null` to treat it as a miss. Fragments in an earlier beta's format, stored under
     * `body` and `cacheInfo`, are misses, so a hit never drops the tags that the page's other caches depend on.
     *
     * @return array{result: string, tags: list<string>, expiryDate: string|null, collectors: array<string, mixed>}|null
     */
    private function normalizeCachedValue(mixed $data): ?array
    {
        if (! is_array($data) || ! array_key_exists('result', $data) || ! array_key_exists('tags', $data)) {
            return null;
        }

        return [
            'result' => (string) $data['result'],
            ...DependencyCollector::normalizePayload($data),
            'collectors' => is_array($data['collectors'] ?? null) ? $data['collectors'] : [],
        ];
    }

    private function normalizeDuration(?string $duration, mixed $expiration): ?int
    {
        if ($duration !== null) {
            $expiration = Date::parse($duration);
        }

        if ($expiration !== null) {
            $duration = DateTimeHelper::toDateTime($expiration)->getTimestamp() - now()->getTimestamp();
        } else {
            $duration = null;
        }

        if ($duration !== null && $duration <= 0) {
            return null;
        }

        return $duration;
    }

    private function durationUntil(?string $expiryDate): ?int
    {
        if (! $expiryDate) {
            return null;
        }

        $duration = DateTimeHelper::toDateTime($expiryDate)->getTimestamp() - now()->getTimestamp();

        return max(0, $duration);
    }
}
