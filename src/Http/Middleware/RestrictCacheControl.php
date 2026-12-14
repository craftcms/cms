<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Http\ResponseHeaders;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts caching after the session middleware runs and before HTTP cache integrations read the response.
 * It never makes a response cacheable.
 *
 * On any route, Craft sends no-cache headers if a token or site token selected the content, or if Craft saved
 * or refreshed the session. This covers previews, even when a request rewrite removed the token.
 *
 * Routes in the `craft` middleware group also get no-cache headers for:
 *
 * - Control panel responses unless they explicitly allow private caching.
 * - Responses that contain the session's CSRF token.
 * - Responses whose collected expiry date has passed.
 *
 * On those routes, Craft caps existing lifetimes at {@see ResponseCacheability::getExpiryDate()}.
 *
 * Integrations that supply a default lifetime should take care with actions. An action can return personal
 * content without setting a cookie.
 *
 * @since 6.0.0
 */
readonly class RestrictCacheControl
{
    public function __construct(
        private ResponseCacheability $cacheability,
        private Router $router,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (! $response instanceof Response) {
            return $response;
        }

        $isCraftRoute = $this->usesCraftMiddleware($request->route());

        if ($this->needsNoCacheHeaders($request, $response, $isCraftRoute)) {
            ResponseHeaders::setNoCacheHeaders($response);
        } elseif ($isCraftRoute) {
            $this->restrictLifetime($response);
        }

        return $response;
    }

    private function needsNoCacheHeaders(Request $request, Response $response, bool $isCraftRoute): bool
    {
        if ($request->getHadToken() || $request->getHadSiteToken() || $request->getSavedLazySession()) {
            return true;
        }

        if (! $isCraftRoute) {
            return false;
        }

        return ($request->isCpRequest() && ! $this->isPrivatelyCacheable($response))
            || $this->containsCsrfToken($request, $response)
            || $this->hasExpired();
    }

    /**
     * A browser can cache a file icon with `private` and `max-age`. A field list such as `private="Set-Cookie"`
     * doesn't qualify because shared caches can still store the rest of the response.
     */
    private function isPrivatelyCacheable(Response $response): bool
    {
        return $response->headers->getCacheControlDirective('private') === true
            && ! $response->headers->hasCacheControlDirective('public')
            && $response->headers->hasCacheControlDirective('max-age');
    }

    /**
     * Expired responses need `no-store`. With `max-age=0`, caches could still serve stale content under
     * `stale-while-revalidate` or `stale-if-error`.
     */
    private function hasExpired(): bool
    {
        $expiryDate = $this->cacheability->getExpiryDate();

        return $expiryDate !== null && $expiryDate->getTimestamp() <= now()->getTimestamp();
    }

    /**
     * Whether the route uses the `craft` middleware group, directly or through another group.
     */
    private function usesCraftMiddleware(mixed $route): bool
    {
        return $route instanceof Route && $this->includesCraftGroup($route->gatherMiddleware());
    }

    /**
     * @param  array<mixed>  $middleware
     */
    private function includesCraftGroup(array $middleware): bool
    {
        $groups = $this->router->getMiddlewareGroups();

        // Laravel rejects middleware groups that include themselves, so this always ends.
        return array_any($middleware, fn (mixed $name): bool => $name === 'craft' ||
            (is_string($name) && isset($groups[$name]) && $this->includesCraftGroup($groups[$name])));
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
            fn (array $values) => array_any($values, fn ($value) => is_string($value) && str_contains($value, $token)),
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

        $ttl = max(0, $expiryDate->getTimestamp() - now()->getTimestamp());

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
