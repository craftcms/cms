<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Http\Middleware\RestrictCacheControl;
use CraftCms\Cms\Http\Middleware\StartResponseCacheCollection;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use DateTimeImmutable;
use Illuminate\Container\Attributes\Scoped;
use Symfony\Component\HttpFoundation\Response;

/**
 * The current response's cacheability: its cache tags, its earliest expiry date, and whether a shared cache may
 * store it.
 *
 * For GET and HEAD requests outside the control panel, {@see StartResponseCacheCollection} collects the tags and
 * expiry dates of the elements the request queries, plus those added with {@see Caches::addTags()} and
 * {@see Caches::addExpiryDate()}, until the request terminates. Other requests have none.
 *
 * Craft doesn't send the tags anywhere itself. Cache integrations, such as `craftcms/http-cache` or a plugin, read them
 * from their middleware, before the response is sent:
 *
 * ```php
 * if ($cacheability->isCacheable($response)) {
 *     $this->store($response, $cacheability->getTags(), $cacheability->getExpiryDate());
 * }
 * ```
 *
 * It's scoped to the request, so inject it into middleware or resolve it per request, never into a singleton.
 *
 * @since 6.0.0
 */
#[Scoped]
class ResponseCacheability
{
    private bool $started = false;

    /**
     * How many collections were open once this one started, counting itself.
     */
    private int $depth = 0;

    public function __construct(
        private readonly DependencyCollector $collector,
    ) {}

    /**
     * Returns the response's cache tags: those of the elements it queried, plus those added with
     * {@see Caches::addTags()}.
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->started ? $this->collector->collectedTags() : [];
    }

    /**
     * Returns the response's earliest expiry date, if any, such as when an entry it shows expires.
     *
     * {@see RestrictCacheControl} caps the response's lifetimes at it on Craft's routes. Cache integrations can cap
     * their own lifetimes, such as `CDN-Cache-Control`, at it too. An expiry date that has already passed means the
     * response can't be cached at all, such as when it links to a transform that hasn't been generated yet.
     */
    public function getExpiryDate(): ?DateTimeImmutable
    {
        return $this->started ? $this->collector->collectedExpiryDate() : null;
    }

    /**
     * Returns whether a shared cache may store the response, by the rules every cache integration should follow. It's
     * a stricter version of Symfony's `Response::isCacheable()`, which it calls.
     *
     * The request must be GET or HEAD, and the response must be cacheable by Symfony's rules, which exclude `no-store`
     * and `private` responses. Symfony adds `private` to any response that doesn't say `public` or `s-maxage`, so that
     * also covers RFC 9111's rule for requests with `Authorization`. It mustn't say `no-cache`, which allows storing only
     * if every use is revalidated, or set cookies, which a stored copy would hand to everyone. And it mustn't have
     * expired already.
     *
     * Cache integrations add their own rules on top, such as which lifetime to use or which content types to store.
     * Pass the response as the cache would store it, such as a copy with its own `CDN-Cache-Control` as `Cache-Control`.
     */
    public function isCacheable(Response $response): bool
    {
        if (! request()->isMethodCacheable() || ! $response->isCacheable()) {
            return false;
        }

        if ($response->headers->hasCacheControlDirective('no-cache') || $response->headers->getCookies() !== []) {
            return false;
        }

        $expiryDate = $this->getExpiryDate();

        return $expiryDate === null || $expiryDate->getTimestamp() > now()->getTimestamp();
    }

    /**
     * Returns whether this is the innermost open collection, so nothing else is collecting.
     *
     * @internal
     */
    public function isInnermost(): bool
    {
        return $this->started && $this->collector->depth() === $this->depth;
    }

    /**
     * Starts collecting the response's tags and expiry date until {@see stop()}, which
     * {@see StartResponseCacheCollection} calls when the request terminates.
     *
     * First-party cache integrations that cache other requests, such as POST requests to the GraphQL API, can call it
     * from their middleware.
     *
     * @internal
     */
    public function start(): void
    {
        if ($this->started) {
            return;
        }

        // Looking up when entries go live or expire costs queries on every page. `{% cache %}` blocks still do it.
        $this->collector->startCollecting(withNextStatusChange: false);
        $this->started = true;
        $this->depth = $this->collector->depth();
    }

    /**
     * Stops collecting the response's tags and expiry date. The response has none after this.
     *
     * @internal
     */
    public function stop(): void
    {
        if (! $this->started) {
            return;
        }

        $this->started = false;

        // Also closes collections left open inside it, so they don't leak into the next request.
        while ($this->collector->isCollecting()) {
            $this->collector->stop();
        }
    }
}
