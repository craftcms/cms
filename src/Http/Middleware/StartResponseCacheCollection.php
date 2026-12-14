<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cache\Caches;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collects dependencies for GET and HEAD requests outside the control panel, including actions.
 *
 * Element queries, {@see Caches::addTags()} and {@see Caches::addExpiryDate()} contribute to the same collection.
 * {@see RestrictCacheControl} uses its earliest expiry to cap the response's lifetime.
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
     * Wait until termination so outer middleware can read {@see ResponseCacheability} before sending the response.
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
