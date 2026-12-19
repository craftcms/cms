<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use Closure;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Support\Facades\Deprecator;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds headers for the response to the current request, for code that runs before the response exists,
 * such as templates.
 *
 * {@see SetHeaders} applies them in the order they were set, so when two calls set the same header, the
 * last one wins. Directives set with {@see cacheControl()} combine with earlier ones instead.
 *
 * @since 6.0.0
 */
#[Scoped]
class ResponseHeaders
{
    private const string NO_CACHE_CONTROL = 'no-cache, no-store, must-revalidate, private';

    /**
     * The headers that keep browsers and shared caches from storing a response.
     *
     * @deprecated in 6.0.0. Use {@see preventCaching()} instead.
     */
    public const array NO_CACHE_HEADERS = [
        'Cache-Control' => self::NO_CACHE_CONTROL,
    ];

    /**
     * Keeps browsers and shared caches from storing the response, replacing its `Cache-Control` header.
     *
     * @deprecated in 6.0.0. Use {@see preventCaching()} instead.
     */
    public static function setNoCacheHeaders(Response $response): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::setNoCacheHeaders()` is deprecated. Use `ResponseHeaders::preventCaching()` instead.');

        $response->headers->set('Cache-Control', self::NO_CACHE_CONTROL);
    }

    /**
     * Keeps browsers and shared caches from storing the response, replacing its `Cache-Control` header with
     * `no-store, private`. Use it on any response, including file downloads, which Symfony makes `public`.
     *
     * ```php
     * return ResponseHeaders::preventCaching(response()->download($path));
     * ```
     *
     * Use `cacheControl()->preventCaching()` when the response doesn’t exist yet.
     *
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public static function preventCaching(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** @var list<Closure(Response): mixed> */
    private array $pending = [];

    /** @var list<Closure(Response): mixed> */
    private array $defaults = [];

    /**
     * Returns the response’s cache directives, set with the same methods as Symfony’s `Response`.
     *
     * ```php
     * ResponseHeaders::cacheControl()->setPublic()->setSharedMaxAge(86400)->setStaleWhileRevalidate(3600);
     * ```
     *
     * With `default`, the directives only apply when `Response::isSuccessful()` is `true` and the response has no
     * `Expires` header and no `Cache-Control` directives once everything else is applied, whether this class, a
     * controller or middleware set them. ETags, `Last-Modified` and `Vary` don’t count. They also skip requests with an
     * `Authorization` header.
     * A layout template or HTTP cache integration can use them to cache pages that don’t set their own cache
     * directives, without caching redirects or error pages. On Craft’s routes, their lifetimes are capped at the
     * earliest cache dependency expiry like any others.
     *
     * ```php
     * ResponseHeaders::cacheControl(default: true)->setPublic()->setSharedMaxAge(3600);
     * ```
     */
    public function cacheControl(bool $default = false): CacheControl
    {
        return new CacheControl(function (Closure $callback) use ($default): void {
            if ($default) {
                $this->defaults[] = $callback;
            } else {
                $this->pending[] = $callback;
            }
        });
    }

    /**
     * Prevents browsers and shared caches from storing the response, replacing any cache headers set before it.
     *
     * @deprecated in 6.0.0. Use `cacheControl()->preventCaching()` instead.
     */
    public function noCache(): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::noCache()` is deprecated. Use `cacheControl()->preventCaching()` instead.');

        $this->replaceCache(0);
    }

    /**
     * Lets browsers and shared caches store the response for the given number of seconds, replacing any cache
     * headers set before it. A duration of 0 or less works like {@see noCache()}.
     *
     * @deprecated in 6.0.0. Use `cacheControl()->setPublic()->setMaxAge()` instead.
     */
    public function setCache(int $duration = 31536000): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::setCache()` is deprecated. Use `cacheControl()->setPublic()->setMaxAge($seconds)` instead.');

        $this->replaceCache($duration);
    }

    /**
     * Replaces the cache headers set so far, so the response can be cached for the given number of seconds, or
     * isn’t cached when the duration is 0 or less.
     */
    private function replaceCache(int $duration): void
    {
        if ($duration <= 0) {
            $this->pending[] = fn (Response $response) => $response->headers->set('Cache-Control', self::NO_CACHE_CONTROL);

            return;
        }

        $this->pending[] = function (Response $response) use ($duration): void {
            $response->headers->remove('Cache-Control');
            $response->headers->remove('Pragma');
            $response->headers->remove('Expires');
            $response->setPublic()->setMaxAge($duration);
        };
    }

    /**
     * Sets a header, replacing its earlier values unless `replace` is `false`.
     *
     * @param  string|string[]|null  $values
     *
     * @see HeaderBag::set()
     */
    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        $this->pending[] = fn (Response $response) => $response->headers->set($key, $values, $replace);
    }

    /**
     * @deprecated in 6.0.0. Use {@see set()} instead.
     */
    public function add(string $header, string $value, bool $replace = true): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::add()` is deprecated. Use `set()` instead.');

        $this->set($header, $value, $replace);
    }

    /**
     * Adds a callback that changes the response in other ways, such as its status code or cookies.
     *
     * @param  Closure(Response): mixed  $callback
     */
    public function modify(Closure $callback): void
    {
        $this->pending[] = $callback;
    }

    /**
     * Applies the pending headers and callbacks to the response, in the order they were set, and then the default cache directives
     * if `Response::isSuccessful()` is `true`, nothing else set the response’s `Cache-Control` or `Expires` header,
     * and the request has no `Authorization` header.
     *
     * RFC 9111 §3.5 lets shared caches store a response to a request with `Authorization` when it has `public` or
     * `s-maxage`, so those responses need to set their own cache directives.
     *
     * @internal
     */
    public function applyTo(Response $response, Request $request): void
    {
        foreach ($this->pending as $callback) {
            $callback($response);
        }

        if (
            $this->defaults === [] ||
            $request->headers->has('Authorization') ||
            ! $response->isSuccessful() ||
            $response->headers->has('Expires') ||
            CacheControlInspector::isSet($response->headers)
        ) {
            return;
        }

        foreach ($this->defaults as $callback) {
            $callback($response);
        }
    }

    /**
     * Forgets everything set so far, such as when an exception replaces the response it was set for.
     *
     * @internal
     */
    public function reset(): void
    {
        $this->pending = [];
        $this->defaults = [];
    }
}
