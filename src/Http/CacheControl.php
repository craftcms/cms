<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http;

use Closure;
use DateTimeInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds cache directives for the current request’s response. {@see ResponseHeaders::cacheControl()} returns one.
 *
 * Each method calls the Symfony `Response` method of the same name once the response exists, so directives
 * combine as they would on the response itself. Symfony has no methods for the `no-cache`, `no-store`,
 * `no-transform`, `must-revalidate` and `proxy-revalidate` directives, so their setters pass the matching option to
 * `Response::setCache()`.
 *
 * @see Response
 * @since 6.0.0
 */
readonly class CacheControl
{
    /**
     * @param  Closure(Closure(Response): mixed): void  $addPending
     *
     * @internal
     */
    public function __construct(
        private Closure $addPending,
    ) {}

    /** @see Response::setPublic() */
    public function setPublic(): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setPublic());
    }

    /**
     * Keeps browsers and shared caches from storing the response, replacing the directives set before it with
     * `no-store, private`. {@see ResponseHeaders::preventCaching()}
     */
    public function preventCaching(): static
    {
        return $this->addPending(fn (Response $response): Response => ResponseHeaders::preventCaching($response));
    }

    /** @see Response::setPrivate() */
    public function setPrivate(): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setPrivate());
    }

    /** @see Response::setImmutable() */
    public function setImmutable(bool $immutable = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setImmutable($immutable));
    }

    /** Sets the `no-cache` directive, with `Response::setCache(['no_cache' => $noCache])`. */
    public function setNoCache(bool $noCache = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setCache(['no_cache' => $noCache]));
    }

    /** Sets the `no-store` directive, with `Response::setCache(['no_store' => $noStore])`. */
    public function setNoStore(bool $noStore = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setCache(['no_store' => $noStore]));
    }

    /** Sets the `no-transform` directive, with `Response::setCache(['no_transform' => $noTransform])`. */
    public function setNoTransform(bool $noTransform = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setCache(['no_transform' => $noTransform]));
    }

    /** Sets the `must-revalidate` directive, with `Response::setCache(['must_revalidate' => $mustRevalidate])`. */
    public function setMustRevalidate(bool $mustRevalidate = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setCache(['must_revalidate' => $mustRevalidate]));
    }

    /** Sets the `proxy-revalidate` directive, with `Response::setCache(['proxy_revalidate' => $proxyRevalidate])`. */
    public function setProxyRevalidate(bool $proxyRevalidate = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setCache(['proxy_revalidate' => $proxyRevalidate]));
    }

    /** @see Response::setMaxAge() */
    public function setMaxAge(int $value): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setMaxAge($value));
    }

    /** @see Response::setSharedMaxAge() */
    public function setSharedMaxAge(int $value): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setSharedMaxAge($value));
    }

    /** @see Response::setStaleWhileRevalidate() */
    public function setStaleWhileRevalidate(int $value): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setStaleWhileRevalidate($value));
    }

    /** @see Response::setStaleIfError() */
    public function setStaleIfError(int $value): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setStaleIfError($value));
    }

    /** @see Response::setTtl() */
    public function setTtl(int $seconds): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setTtl($seconds));
    }

    /** @see Response::setClientTtl() */
    public function setClientTtl(int $seconds): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setClientTtl($seconds));
    }

    /** @see Response::setExpires() */
    public function setExpires(?DateTimeInterface $date): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setExpires($date));
    }

    /** @see Response::setLastModified() */
    public function setLastModified(?DateTimeInterface $date): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setLastModified($date));
    }

    /** @see Response::setEtag() */
    public function setEtag(?string $etag, bool $weak = false): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setEtag($etag, $weak));
    }

    /**
     * @param  string|string[]  $headers
     *
     * @see Response::setVary()
     */
    public function setVary(string|array $headers, bool $replace = true): static
    {
        return $this->addPending(fn (Response $response): Response => $response->setVary($headers, $replace));
    }

    /**
     * @param  array<string, mixed>  $options
     *
     * @see Response::setCache()
     */
    public function setCache(array $options): static
    {
        // Check the options now, so an unknown option fails where it was passed instead of later in SetHeaders.
        new Response()->setCache($options);

        return $this->addPending(fn (Response $response): Response => $response->setCache($options));
    }

    /**
     * @param  Closure(Response): mixed  $callback
     */
    private function addPending(Closure $callback): static
    {
        ($this->addPending)($callback);

        return $this;
    }
}
