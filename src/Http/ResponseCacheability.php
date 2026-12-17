<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use CraftCms\Cms\Cache\CacheDependencies;
use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use DateTimeImmutable;
use Illuminate\Container\Attributes\Scoped;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells HTTP cache integrations whether they can cache a response, when it expires and which tags apply.
 *
 * {@see CollectCacheDependencies} runs on routes in the `craft` group and those that opt in.
 * It collects dependencies for GET and HEAD requests outside the control panel. Craft doesn't send a tag header.
 *
 * HTTP cache integrations should evaluate the response after {@see CollectCacheDependencies} and session middleware
 * have run, and before Craft stops collecting dependencies at termination.
 *
 * ```php
 * if ($cacheability->isCacheable($response)) {
 *     $this->store($response, $cacheability->getTags(), $cacheability->getExpiryDate());
 * }
 * ```
 *
 * Resolve this service per request. Don't retain it in a singleton.
 *
 * @since 6.0.0
 */
#[Scoped]
class ResponseCacheability
{
    /** @internal */
    public const array CACHEABLE_METHODS = ['GET', 'HEAD'];

    private ?CacheDependencies $dependencies = null;

    public function __construct(
        private readonly CacheDependencyCollector $dependencyCollector,
    ) {}

    /**
     * Returns the response's cache tags: those of the elements it queried, plus those added with
     * {@see CacheDependencyCollector::addTags()}.
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->dependencies?->getTags() ?? [];
    }

    /**
     * Returns the earliest expiry date collected for the response, including any set with {@see CacheDependencyCollector::addExpiryDate()}.
     *
     * {@see CollectCacheDependencies} limits how long the response stays fresh. Caches may still
     * serve it after expiry if `stale-while-revalidate` or `stale-if-error` allows it.
     *
     * Apply the same freshness limit to headers such as `CDN-Cache-Control`. If the expiry date has already
     * passed when the response is ready, skip storing it.
     */
    public function getExpiryDate(): ?DateTimeImmutable
    {
        return $this->dependencies?->getExpiryDate();
    }

    /**
     * Returns whether a shared cache may store the response.
     *
     * Symfony's `Response::isCacheable()` excludes `private` and `no-store` responses. Craft also requires GET
     * or HEAD and rejects expired dependencies, `Set-Cookie` and `no-cache`. A shared cache could replay a cookie
     * to another visitor, and `no-cache` requires revalidation before every use.
     *
     * Check the final response after {@see CollectCacheDependencies} runs. This method reads `Cache-Control`,
     * not `CDN-Cache-Control`. Before applying a CDN policy, honor any explicit `private`, `no-store` or
     * `no-cache` directive on the original response. Replacing that header first can hide a preview restriction.
     */
    public function isCacheable(Response $response): bool
    {
        if (! in_array(request()->method(), self::CACHEABLE_METHODS, true) || ! $response->isCacheable()) {
            return false;
        }

        // Global cache middleware can see the response before HandleTokenRequest sets no-store.
        if (request()->getHadToken()) {
            return false;
        }

        if ($response->headers->hasCacheControlDirective('no-cache') || $response->headers->getCookies() !== []) {
            return false;
        }

        $expiryDate = $this->getExpiryDate();

        return $expiryDate === null || $expiryDate->getTimestamp() > now()->getTimestamp();
    }

    /** @internal */
    public function isResponseCollection(CacheDependencies $dependencies): bool
    {
        return $this->dependencies === $dependencies;
    }

    /**
     * First-party integrations can start collection for other requests, such as GraphQL POSTs.
     * Craft calls {@see stop()} when the request terminates.
     *
     * @internal
     */
    public function start(): void
    {
        // Looking up when entries go live or expire costs queries on every page. `{% cache %}` blocks still do it.
        $this->dependencies ??= $this->dependencyCollector->start(withNextStatusChange: false);
    }

    /**
     * Stops collecting the response's tags and expiry date. The response has none after this.
     *
     * @internal
     */
    public function stop(): void
    {
        if ($this->dependencies !== null) {
            $this->dependencyCollector->stop($this->dependencies);
            $this->dependencies = null;
        }
    }
}
