<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Cache\DependencyCollection;
use CraftCms\Cms\Cache\DependencyCollections;
use CraftCms\Cms\Http\Middleware\RestrictCacheControl;
use CraftCms\Cms\Http\Middleware\StartResponseCacheCollection;
use DateTimeImmutable;
use Illuminate\Container\Attributes\Scoped;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells HTTP cache integrations whether they can cache a response, when it expires and which tags apply.
 *
 * {@see StartResponseCacheCollection} collects dependencies for GET and HEAD requests outside the control panel.
 * Craft doesn't send a tag header. Cache integrations read the collection before sending the response:
 *
 * ```php
 * if ($cacheability->isCacheable($response)) {
 *     $this->store($response, $cacheability->getTags(), $cacheability->getExpiryDate());
 * }
 * ```
 *
 * Inject this service into middleware or resolve it per request. Don't retain it in a singleton.
 *
 * @since 6.0.0
 */
#[Scoped]
class ResponseCacheability
{
    private ?DependencyCollection $collection = null;

    public function __construct(
        private readonly DependencyCollections $collections,
    ) {}

    /**
     * Returns the response's cache tags: those of the elements it queried, plus those added with
     * {@see Caches::addTags()}.
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->collection?->getTags() ?? [];
    }

    /**
     * Returns the earliest expiry date collected for the response, including any set with {@see Caches::addExpiryDate()}.
     *
     * {@see RestrictCacheControl} caps lifetimes on Craft routes. Integrations should apply the same limit to
     * headers such as `CDN-Cache-Control` and skip expired responses.
     */
    public function getExpiryDate(): ?DateTimeImmutable
    {
        return $this->collection?->getExpiryDate();
    }

    /**
     * Returns whether a shared cache may store the response.
     *
     * Symfony's `Response::isCacheable()` excludes `private` and `no-store` responses. Craft also requires GET
     * or HEAD and rejects expired dependencies, `Set-Cookie` and `no-cache`. A shared cache could replay a cookie
     * to another visitor, and `no-cache` requires revalidation before every use.
     *
     * Check the final response after {@see RestrictCacheControl} runs. This method reads `Cache-Control`,
     * not `CDN-Cache-Control`. Before applying a CDN policy, honor any explicit `private`, `no-store` or
     * `no-cache` directive on the original response. Replacing that header first can hide a preview restriction.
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
     * First-party integrations can start collection for other requests, such as GraphQL POSTs.
     * {@see StartResponseCacheCollection} calls {@see stop()} when the request terminates.
     *
     * @internal
     */
    public function start(): void
    {
        // Looking up when entries go live or expire costs queries on every page. `{% cache %}` blocks still do it.
        $this->collection ??= $this->collections->start(withNextStatusChange: false);
    }

    /**
     * Stops collecting the response's tags and expiry date. The response has none after this.
     *
     * @internal
     */
    public function stop(): void
    {
        if ($this->collection !== null) {
            $this->collections->end($this->collection);
            $this->collection = null;
        }
    }
}
