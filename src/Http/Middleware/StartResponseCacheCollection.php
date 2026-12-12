<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts collecting the response's cache tags and expiry date for cacheable requests, and stops when the request
 * terminates.
 *
 * Global middleware, so it wraps the whole request. For a GET or HEAD request outside the control panel, the tags and
 * expiry dates of the elements the request queries, plus those added with {@see Caches::addTags()} and
 * {@see Caches::addExpiryDate()}, go to the response's collection until the request terminates. Cache integrations
 * read them from {@see ResponseCacheability} in any middleware that runs outside this one, and
 * {@see RestrictCacheControl} caps the response's lifetimes at the expiry date.
 *
 * @since 6.0.0
 */
readonly class StartResponseCacheCollection
{
    public function __construct(
        private ResponseCacheability $cacheability,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isCacheableRequest($request)) {
            $this->cacheability->start();
        }

        return $next($request);
    }

    /**
     * Stops collecting once the response is sent, so outer middleware, such as a cache integration's, still reads it.
     */
    public function terminate(): void
    {
        $this->cacheability->stop();
    }

    private function isCacheableRequest(Request $request): bool
    {
        return $request->isMethodCacheable() && ! $request->isCpRequest();
    }
}
