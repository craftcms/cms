<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Element\CacheTags;
use CraftCms\Cms\Http\Middleware\CollectResponseCacheInfo;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\Cms\View\Data\TemplateCacheContext;
use DateTimeImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * The tags the current response depends on and the earliest expiry date among them, for cache integrations to read.
 *
 * For GET and HEAD requests outside the control panel, {@see CollectResponseCacheInfo} collects the tags and expiry
 * dates of the elements the request queries, plus tags added with {@see CacheTags}, for the whole request. Other
 * responses have no cache info.
 *
 * Craft doesn't send the tags anywhere itself. Cache integrations, such as `craftcms/http-cache` or a plugin, read
 * them with {@see getTags()} from their middleware, and can cap their own lifetimes, such as `CDN-Cache-Control`, at
 * {@see getExpiryDate()}. Read them before the response is sent: collection stops when
 * {@see CollectResponseCacheInfo} terminates, so `defer()` callbacks and terminating callbacks get nothing.
 *
 * First-party cache integrations that cache other requests, such as POST requests to the GraphQL API, can call the
 * internal {@see start()} from their middleware for them.
 *
 * @since 6.0.0
 */
#[Scoped]
class ResponseCacheInfo
{
    private bool $collecting = false;

    public function __construct(
        private readonly DependencyCollector $dependencies,
    ) {}

    /**
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->collecting ? $this->dependencies->collectedTags() : [];
    }

    /**
     * The earliest expiry date the response depends on, if any.
     */
    public function getExpiryDate(): ?DateTimeImmutable
    {
        return $this->collecting ? $this->dependencies->collectedExpiryDate() : null;
    }

    /**
     * Starts collecting the response's cache info until {@see stop()}, which {@see CollectResponseCacheInfo} calls
     * when the request terminates.
     *
     * @internal
     */
    public function start(): void
    {
        if ($this->collecting) {
            return;
        }

        $this->dependencies->begin(new TemplateCacheContext(cacheKey: '', global: false, resources: false));
        // Looking up when entries go live or expire costs queries on every page. `{% cache %}` blocks still do it.
        $this->dependencies->skipStatusChanges();
        $this->collecting = true;
    }

    /**
     * Stops collecting. The response has no cache info after this.
     *
     * @internal
     */
    public function stop(): void
    {
        if (! $this->collecting) {
            return;
        }

        $this->collecting = false;

        // Also closes collections left open inside it, so they don't leak into the next request.
        while ($this->dependencies->isCollecting()) {
            $this->dependencies->stop();
        }
    }
}
