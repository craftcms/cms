<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Tells whether code set a response’s `Cache-Control` header.
 *
 * When nothing sets the header, Symfony sends a computed default, such as `no-cache, private`. Its public methods
 * return that default, so a response that sets exactly the same value itself looks the same. Only
 * `HeaderBag::$cacheControl` holds the directives code actually set. It’s protected, and Symfony’s backward
 * compatibility promise covers reading protected properties from a subclass, which is why this class extends
 * {@see HeaderBag} without being one.
 *
 * Replace this with `ResponseHeaderBag::getRawCacheControlDirectives()` if Symfony adds it.
 *
 * @see https://symfony.com/doc/current/contributing/code/bc.html#using-our-classes
 * @see https://github.com/symfony/symfony/pull/69619
 *
 * @internal
 *
 * @since 6.0.0
 */
class CacheControlInspector extends HeaderBag
{
    /**
     * Whether code set any `Cache-Control` directives, rather than leaving Symfony’s default.
     */
    public static function isSet(HeaderBag $headers): bool
    {
        return $headers->cacheControl !== [];
    }
}
