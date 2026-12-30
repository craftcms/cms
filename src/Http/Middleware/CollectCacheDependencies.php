<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Collects tags and expiry dates for GET and HEAD responses, including control panel and action responses.
 * Routes outside the `craft` group can opt in with `->middleware(CollectCacheDependencies::class)`.
 *
 * Caps existing lifetimes at the earliest expiry. Responses containing the session's CSRF token must never be cached.
 *
 * @since 6.0.0
 */
readonly class CollectCacheDependencies
{
    public function __construct(
        private ResponseCacheability $cacheability,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (in_array($request->method(), ResponseCacheability::CACHEABLE_METHODS, true)) {
            $this->cacheability->start();
        }

        $response = $next($request);
        if (! $response instanceof Response) {
            return $response;
        }

        if ($this->containsCsrfToken($request, $response)) {
            ResponseHeaders::preventCaching($response);
        } else {
            $this->restrictLifetime($response);
        }

        return $response;
    }

    /**
     * Checks the body and headers for the session's CSRF token. {@see ResponseCacheability::isCacheable()}
     * already rejects responses that set cookies.
     *
     * Only headers are available for streams and HEAD requests. Streaming starts later, and Symfony has already
     * removed the HEAD body. A token in the body can therefore lead to different cache headers for GET and HEAD.
     */
    private function containsCsrfToken(Request $request, Response $response): bool
    {
        $token = $request->hasSession() ? $request->session()->token() : null;

        if (! is_string($token) || $token === '') {
            return false;
        }

        $content = $response->getContent();

        if (is_string($content) && str_contains($content, $token)) {
            return true;
        }

        return array_any(
            $response->headers->allPreserveCaseWithoutCookies(),
            fn (array $values): bool => array_any($values, fn ($value): bool => is_string($value) && str_contains($value, $token)),
        );
    }

    /**
     * Caps `s-maxage`, `max-age` and `Expires` without adding a lifetime. Redirects can depend on elements too,
     * and a 304 updates the stored response's freshness.
     */
    private function restrictLifetime(Response $response): void
    {
        $expiryDate = $this->cacheability->getExpiryDate();

        if ($expiryDate === null) {
            return;
        }

        $ttl = $expiryDate->getTimestamp() - now()->getTimestamp();
        if ($ttl <= 0) {
            // With max-age=0, caches could still serve stale content under stale-while-revalidate.
            ResponseHeaders::preventCaching($response);

            return;
        }

        // Set the directives directly: `setSharedMaxAge()` also makes the response public.
        foreach (['s-maxage', 'max-age'] as $directive) {
            $value = $response->headers->getCacheControlDirective($directive);

            if (is_numeric($value) && (int) $value > $ttl) {
                $response->headers->addCacheControlDirective($directive, (string) $ttl);
            }
        }

        $expires = $response->getExpires();

        if ($expires !== null && $expires > $expiryDate) {
            $response->setExpires($expiryDate);
        }
    }
}
