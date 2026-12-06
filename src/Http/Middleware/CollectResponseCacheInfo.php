<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheInfo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collects the cache info of eligible responses.
 *
 * Global middleware, so it wraps the whole request. For a GET or HEAD request outside the control panel, it collects
 * element tags and the earliest element expiry into {@see ResponseCacheInfo} until the request terminates, so cache
 * integrations can read them from any middleware. {@see RestrictCacheControl} caps the response's lifetimes at
 * {@see ResponseCacheInfo::getExpiryDate()}.
 *
 * @since 6.0.0
 */
readonly class CollectResponseCacheInfo
{
    public function __construct(
        private ResponseCacheInfo $cacheInfo,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isEligibleRequest($request)) {
            $this->cacheInfo->start();
        }

        return $next($request);
    }

    /**
     * Stops collecting once the response is sent, so outer middleware, such as a cache integration's, still reads it.
     */
    public function terminate(): void
    {
        $this->cacheInfo->stop();
    }

    private function isEligibleRequest(Request $request): bool
    {
        return $request->isMethodCacheable() && ! $request->isCpRequest();
    }
}
