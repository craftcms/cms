<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use Closure;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Scoped;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Queues headers for the response to the current request, for code that runs before the response exists,
 * such as templates.
 *
 * {@see SetHeaders} applies everything queued, in order, so when two calls set the same header, the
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
     * @deprecated in 6.0.0. Use `$response->setCache(['private' => true, 'no_store' => true])` instead.
     */
    public const array NO_CACHE_HEADERS = [
        'Cache-Control' => self::NO_CACHE_CONTROL,
    ];

    /**
     * Keeps browsers and shared caches from storing the response, replacing its `Cache-Control` header.
     *
     * @deprecated in 6.0.0. Use `$response->setCache(['private' => true, 'no_store' => true])` instead.
     */
    public static function setNoCacheHeaders(Response $response): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::setNoCacheHeaders()` is deprecated. Use `$response->setCache([\'private\' => true, \'no_store\' => true])` instead.');

        self::applyNoCache($response);
    }

    /**
     * Keeps browsers and shared caches from storing the response, replacing its `Cache-Control` header.
     *
     * @internal
     */
    public static function applyNoCache(Response $response): void
    {
        $response->headers->set('Cache-Control', self::NO_CACHE_CONTROL);
    }

    /** @var list<Closure(Response): mixed> */
    private array $queue = [];

    /** @var list<Closure(Response): mixed> */
    private array $defaults = [];

    /**
     * Whether anything queued sets the response’s cache policy, in which case the defaults don’t apply. This catches
     * explicit values that match Symfony’s implicit `Cache-Control`; {@see hasImplicitCachePolicy()} catches the rest.
     */
    private bool $setsCachePolicy = false;

    /**
     * Returns the response’s cache directives, set with the same methods as Symfony’s `Response`.
     *
     * ```php
     * ResponseHeaders::cacheControl()->setPublic()->setSharedMaxAge(86400)->setStaleWhileRevalidate(3600);
     * ```
     *
     * With `default`, the directives only apply when `Response::isSuccessful()` is `true` and nothing else sets a
     * cache policy for the response: no `Cache-Control` or `Expires` header set with {@see set()} or with
     * `cacheControl()` without `default`, and none on the response once everything is applied, such as headers a
     * controller or a {@see modify()} callback set. ETags, `Last-Modified` and `Vary` don’t count as a policy.
     * A layout template can use them to cache pages that don’t choose their own policy, without caching redirects
     * or error pages.
     *
     * ```php
     * ResponseHeaders::cacheControl(default: true)->setPublic()->setSharedMaxAge(3600);
     * ```
     */
    public function cacheControl(bool $default = false): CacheControl
    {
        return new CacheControl(function (Closure $callback, bool $setsCachePolicy) use ($default): void {
            if ($default) {
                $this->defaults[] = $callback;

                return;
            }

            $this->queue[] = $callback;
            $this->setsCachePolicy = $this->setsCachePolicy || $setsCachePolicy;
        });
    }

    /**
     * Prevents browsers and shared caches from storing the response, replacing any cache headers queued before it.
     *
     * @deprecated in 6.0.0. Use `cacheControl()->setPrivate()->setNoStore()` instead.
     */
    public function noCache(): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::noCache()` is deprecated. Use `cacheControl()->setPrivate()->setNoStore()` instead.');

        $this->replaceCache(0);
    }

    /**
     * Lets browsers and shared caches store the response for the given number of seconds, replacing any cache
     * headers queued before it. A duration of 0 or less works like {@see noCache()}.
     *
     * @deprecated in 6.0.0. Use `cacheControl()->setPublic()->setMaxAge()` instead.
     */
    public function setCache(int $duration = 31536000): void
    {
        Deprecator::log(__METHOD__, '`ResponseHeaders::setCache()` is deprecated. Use `cacheControl()->setPublic()->setMaxAge($seconds)` instead.');

        $this->replaceCache($duration);
    }

    /**
     * Replaces the cache headers queued so far, so the response can be cached for the given number of seconds, or
     * isn’t cached when the duration is 0 or less.
     */
    private function replaceCache(int $duration): void
    {
        $this->setsCachePolicy = true;

        if ($duration <= 0) {
            $this->queue[] = self::applyNoCache(...);

            return;
        }

        $this->queue[] = function (Response $response) use ($duration): void {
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
        // Normalize the name as Symfony does, so `Cache_Control` counts too.
        $this->setsCachePolicy = $this->setsCachePolicy || in_array(strtr(Str::lower($key), '_', '-'), ['cache-control', 'expires'], true);
        $this->queue[] = fn (Response $response) => $response->headers->set($key, $values, $replace);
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
     * Queues a callback that changes the response in other ways, such as its status code or cookies.
     *
     * @param  Closure(Response): mixed  $callback
     */
    public function modify(Closure $callback): void
    {
        $this->queue[] = $callback;
    }

    /**
     * Applies everything queued to the response, in the order it was queued, and then the default cache directives
     * if `Response::isSuccessful()` is `true` and nothing else set a cache policy.
     *
     * @internal
     */
    public function applyTo(Response $response): void
    {
        foreach ($this->queue as $callback) {
            $callback($response);
        }

        if ($this->defaults === [] || $this->setsCachePolicy || ! $response->isSuccessful() || ! self::hasImplicitCachePolicy($response)) {
            return;
        }

        foreach ($this->defaults as $callback) {
            $callback($response);
        }
    }

    /**
     * Forgets everything queued so far, such as when an exception replaces the response it was queued for.
     *
     * @internal
     */
    public function reset(): void
    {
        $this->queue = [];
        $this->defaults = [];
        $this->setsCachePolicy = false;
    }

    /**
     * Whether the response has no `Expires` header and the `Cache-Control` header Symfony computes when nothing sets
     * one. A response that sets exactly that header itself looks the same.
     */
    private static function hasImplicitCachePolicy(Response $response): bool
    {
        if ($response->headers->has('Expires')) {
            return false;
        }

        $implicit = $response->headers->has('Last-Modified') ? 'private, must-revalidate' : 'no-cache, private';

        return $response->headers->get('Cache-Control') === $implicit;
    }
}
