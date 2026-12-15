<?php

declare(strict_types=1);

namespace CraftCms\Cms\View;

use CraftCms\Cms\Cache\CacheDependencies;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\Cms\View\Contracts\CacheCollectorInterface;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Container\Attributes\Give;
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

    private readonly CacheDependencyCollector $dependencyCollector;

    private readonly CacheInvalidator $cacheInvalidator;

    /**
     * Beta.4 took a {@see DependencyCollector} and {@see ElementCaches}. Code that still passes them gets the
     * new services instead.
     */
    public function __construct(
        #[Give(CacheDependencyCollector::class)]
        CacheDependencyCollector|DependencyCollector $dependencyCollector,
        private readonly TemplateCacheCollectors $cacheCollectors,
        #[Give(CacheInvalidator::class)]
        CacheInvalidator|ElementCaches $elementCaches,
    ) {
        $this->dependencyCollector = $dependencyCollector instanceof CacheDependencyCollector
            ? $dependencyCollector
            : app(CacheDependencyCollector::class);
        $this->cacheInvalidator = $elementCaches instanceof CacheInvalidator
            ? $elementCaches
            : app(CacheInvalidator::class);
    }

    public function getTemplateCache(string $key, bool $global, bool $registerResources = false): ?string
    {
        if (! $this->isTemplateCachingEnabled($global)) {
            return null;
        }

        $context = $this->context($key, $global, $registerResources);
        $data = DependencyCache::get($context->cacheKey);

        if (
            ! CacheDependencies::hasValidMetadata($data) ||
            ! is_string($data['result'] ?? null) ||
            ! is_array($data['collectorPayloads'] ?? null) ||
            $this->cacheInvalidator->hasPending($data['tags'])
        ) {
            return null;
        }

        $this->dependencyCollector->apply($data['tags'], $data['expiryTimestamp']);
        $this->applyCollectorPayloads($data['collectorPayloads'], $context);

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

        $expiry = $duration !== null ? Date::parse($duration) : DateTimeHelper::toDateTime($expiration);
        $dependencies->addTags(['template']);
        if ($expiry && $expiry->getTimestamp() > now()->getTimestamp()) {
            $dependencies->expireAt($expiry->getTimestamp());
        }

        // Enclosing caches need the block's own tag and deadline on misses as well as hits.
        $this->dependencyCollector->apply(['template'], $dependencies->expiryTimestamp);

        $tags = $dependencies->getTags();
        if ($dependencies->getDuration() === 0 || $this->cacheInvalidator->hasPending($tags)) {
            return;
        }

        DependencyCache::put(
            $context->cacheKey,
            [
                'result' => $body,
                'tags' => $tags,
                'expiryTimestamp' => $dependencies->expiryTimestamp,
                // Beta.4 treats any entry with a `collectors` key and no `body` as an empty fragment.
                'collectorPayloads' => $collectorPayloads,
            ],
            $dependencies->getExpiryDate(),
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
        // Global fragments can contain control panel URLs, even when the block didn't generate them.
        $prefix = $global && request()->isCpRequest() ? 'cp-template' : 'template';
        $cacheKey = sprintf('%s::%s::%s', $prefix, $key, Sites::getCurrentSite()->id);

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
}
