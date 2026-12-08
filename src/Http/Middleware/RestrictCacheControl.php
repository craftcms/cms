<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Http\ResponseHeaders;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts the final response’s `Cache-Control` header. It never makes a response cacheable.
 *
 * Global middleware, inside the middleware that rewrites the request and outside the session middleware, so it knows
 * whether the session was saved. Cache integrations run outside it, and core doesn’t change `Cache-Control` after it.
 *
 * On every route, it sends no-cache headers for token and site token requests, and for responses that save or refresh
 * the visitor’s session. Craft rewrites those requests and saves those sessions itself, so routes outside Craft’s
 * middleware can’t tell that their response is private.
 *
 * On routes that use the `craft` middleware group, such as Craft’s and plugins’, it also sends no-cache headers for
 * control panel requests, unless only the browser may cache the response, for responses that contain the session’s CSRF
 * token, and for responses that have already expired, such as ones that link to transforms that haven’t been generated
 * yet. Preview requests have a token, so they get no-cache headers on every route. Otherwise it caps the `max-age`,
 * `s-maxage` and `Expires` of successful, redirect and `304 Not Modified` responses at
 * {@see ResponseCacheability::getExpiryDate()}, so caches stop serving an expired entry on time. Responses with no
 * collection, such as control panel and POST requests, have no expiry date and keep their lifetimes.
 *
 * Other routes keep the cache headers they set.
 *
 * Responses that set no lifetime, such as most action responses, keep Symfony’s `no-cache, private`. A cache
 * integration that gives them a default lifetime decides which requests get it. An action’s response can be personal
 * without setting a cookie, so most should get none.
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
        // Craft rewrites these requests and saves these sessions itself, so this applies on every route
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
     * Whether only the browser may cache the response, with `private` and `max-age`, such as a file icon. A `private`
     * directive that names fields, such as `private="Set-Cookie"`, still lets shared caches store the rest of the
     * response.
     */
    private function isPrivatelyCacheable(Response $response): bool
    {
        return $response->headers->getCacheControlDirective('private') === true
            && ! $response->headers->hasCacheControlDirective('public')
            && $response->headers->hasCacheControlDirective('max-age');
    }

    /**
     * Whether the response's expiry date has already passed, so it's only valid for this render, such as when it links
     * to a transform that hasn't been generated yet. A `max-age` of 0 would still let caches serve it stale, with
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
     * Whether the response contains the session’s CSRF token. No cache may store such a response, because the token
     * is only valid for this visitor’s session.
     *
     * This checks the body and headers. It skips cookies, because a cookie already keeps shared caches from storing
     * the response. It can’t check streamed bodies, which are sent after this middleware, so streamed responses keep
     * their cache headers unless {@see StartLazySession} saves the session for them. It can’t check the bodies of HEAD
     * responses either, which are emptied before this middleware runs, so a HEAD response can have cache headers that
     * the GET response for the same page doesn’t.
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
     * Lowers the response's `s-maxage`, `max-age` and `Expires` to its earliest expiry, so a page stops showing an
     * expired entry on time. Redirects can depend on elements too, and a 304 updates the stored response's freshness.
     */
    private function restrictLifetime(Response $response): void
    {
        $expiryDate = $this->cacheability->getExpiryDate();

        if (! $expiryDate instanceof DateTimeImmutable || (! $response->isSuccessful() && ! $response->isRedirection())) {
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
