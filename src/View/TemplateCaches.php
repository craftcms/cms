<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Sites;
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
        private readonly CacheDependencyCollector $dependencyCollector,
        private readonly TemplateCacheCollectors $cacheCollectors,
        private readonly CacheInvalidator $cacheInvalidator,
    ) {}

    public function getTemplateCache(string $key, bool $global, bool $registerResources = false): ?string
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return null;
        }

        $context = $this->context($key, $global, $registerResources);
        $data = $this->normalizeCachedValue(DependencyCache::get($context->cacheKey));

        if ($data === null || $this->cacheInvalidator->hasPending($data['tags'])) {
            return null;
        }

        $this->dependencyCollector->apply($data['tags'], $data['expiryTimestamp']);
        $this->applyCollectorPayloads($data['collectors'], $context);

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

        $collectors = $this->collectors();
        $this->dependencyCollector->startFor($this);
        foreach ($collectors as $collector) {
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

        $this->dependencyCollector->stopFor($this);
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

        // Cache hits replay the template tag. Add it to enclosing collections on misses too.
        $this->dependencyCollector->addTags('template');
        $dependencies = $this->dependencyCollector->stopFor($this);

        $collectorPayloads = [];
        foreach ($this->collectors() as $collector) {
            $payload = $collector->end($context);

            if ($payload === null || $payload === [] || $payload === false) {
                continue;
            }

            $collectorPayloads[$collector::key()] = $payload;
        }

        $this->applyCollectorPayloads($collectorPayloads, $context);

        $tags = $dependencies->getTags();
        $duration = $this->normalizeDuration($duration, $expiration);
        $maxDuration = $dependencies->getDuration();

        if ($maxDuration === 0 || $this->cacheInvalidator->hasPending($tags)) {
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
                'expiryTimestamp' => $dependencies->expiryTimestamp,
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
        return $this->collectors ??= array_map(
            function (string $type): CacheCollectorInterface {
                $collector = app($type);

                if (! $collector instanceof CacheCollectorInterface) {
                    throw new InvalidArgumentException(sprintf('Template cache collector [%s] must implement [%s].', $type, CacheCollectorInterface::class));
                }

                return $collector;
            },
            $this->cacheCollectors->types()->all(),
        );
    }

    /** @param array<string, mixed> $payloads */
    private function applyCollectorPayloads(array $payloads, TemplateCacheContext $context): void
    {
        foreach ($this->collectors() as $collector) {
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
     * Rebuild older fragments so enclosing collections never miss their tags or expiry.
     *
     * @return array{result: string, tags: list<string>, expiryTimestamp: int|null, collectors: array<string, mixed>}|null
     */
    private function normalizeCachedValue(mixed $data): ?array
    {
        if (
            ! is_array($data) || ! array_key_exists('result', $data) || ! is_array($data['tags'] ?? null) ||
            ! array_key_exists('expiryTimestamp', $data) ||
            ($data['expiryTimestamp'] !== null && ! is_int($data['expiryTimestamp']))
        ) {
            return null;
        }

        return [
            'result' => (string) $data['result'],
            'tags' => array_values(array_filter($data['tags'], is_string(...))),
            'expiryTimestamp' => $data['expiryTimestamp'],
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
}
