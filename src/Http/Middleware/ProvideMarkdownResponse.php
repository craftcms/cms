<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Http\CacheControlInspector;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\MarkdownResponses\Events\MarkdownConverted;
use CraftCms\Cms\MarkdownResponses\Events\MarkdownConverting;
use CraftCms\Cms\MarkdownResponses\MarkdownConverters;
use CraftCms\Cms\MarkdownResponses\MarkdownResponses;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function CraftCms\Cms\craftAuth;

/**
 * Converts front-end pages to Markdown for `.md` URLs and `Accept: text/markdown` requests, redirects matching user
 * agents to the `.md` URL, and advertises it on HTML responses with a `Link` header.
 *
 * @since 6.0.0
 */
readonly class ProvideMarkdownResponse
{
    public function __construct(
        private MarkdownResponses $markdownResponses,
        private MarkdownConverters $converters,
        private ElementCaches $elementCaches,
        private ResponseHeaders $responseHeaders,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $viaSuffix = $request->attributes->get(MarkdownResponses::SUFFIX_ATTRIBUTE) === true;

        // Return 404 for `.md` URLs that cannot be served as Markdown. Aborting here renders the site's 404 page.
        if (! $this->markdownResponses->handles($request) || $this->markdownResponses->isExcluded($request)) {
            abort_if($viaSuffix, 404);

            return $next($request);
        }

        $viaAccept = ! $viaSuffix && $this->markdownResponses->wantsMarkdownViaAcceptHeader($request);

        if (! $viaSuffix && ! $viaAccept) {
            return $this->handleHtmlRequest($request, $next);
        }

        $cacheKey = $this->shouldCache($request) ? $this->markdownResponses->cacheKey($request) : null;

        if ($cacheKey !== null && is_string($markdown = DependencyCache::get($cacheKey))) {
            return $this->markdownResponse($markdown, $viaAccept);
        }

        $this->elementCaches->startCollectingCacheInfo();

        try {
            $response = $viaAccept ? $this->renderAsHtml($request, $next) : $next($request);
        } finally {
            [$dependency, $maxDuration] = $this->elementCaches->stopCollectingCacheInfo();
        }

        if (! $response instanceof SymfonyResponse || $response->getStatusCode() !== 200) {
            return $response;
        }

        if ($this->isMarkdown($response)) {
            return $response;
        }

        if (! $this->isHtml($response)) {
            abort_if($viaSuffix, 404);

            return $response;
        }

        $event = new MarkdownConverting($request, (string) $response->getContent(), $cacheKey !== null);
        event($event);

        if (! $event->isValid) {
            abort_if($viaSuffix, 404);

            return $response;
        }

        $converted = new MarkdownConverted($request, $this->converters->convert($event->html));
        event($converted);

        if ($cacheKey !== null && $event->cache && $this->isShareable($request, $response)) {
            $duration = Cms::config()->markdownResponses->cacheDuration;

            if ($maxDuration !== null) {
                $duration = min($duration, $maxDuration);
            }

            if ($duration > 0) {
                DependencyCache::put(
                    $cacheKey,
                    $converted->markdown,
                    $duration,
                    new TagDependency([...($dependency->tags ?? []), MarkdownResponses::CACHE_TAG]),
                );
            }
        }

        return $this->markdownResponse($converted->markdown, $viaAccept);
    }

    /**
     * Renders an HTML page, then redirects matching user agents to its `.md` URL or adds a `Link` header pointing to it.
     */
    private function handleHtmlRequest(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (
            ! $response instanceof SymfonyResponse ||
            $response->getStatusCode() !== 200 ||
            ! $this->isHtml($response) ||
            ($markdownUrl = $this->markdownResponses->url($request->fullUrl())) === null
        ) {
            return $response;
        }

        // Vary on headers that determine whether this URL returns HTML, Markdown, or a redirect.
        $response->setVary(implode(', ', array_unique([
            ...$response->getVary(),
            ...(Cms::config()->markdownResponses->detectViaAcceptHeader ? ['Accept'] : []),
            ...(Cms::config()->markdownResponses->detectViaUserAgents !== [] ? ['User-Agent'] : []),
        ])));

        if ($this->markdownResponses->isMatchingUserAgent($request)) {
            return redirect($markdownUrl, 302, [
                'Cache-Control' => 'private, no-cache',
                'Vary' => 'User-Agent',
            ]);
        }

        $response->headers->set('Link', sprintf('<%s>; rel="alternate"; type="text/markdown"', $markdownUrl), false);

        return $response;
    }

    /**
     * Sets `Accept: text/html` while the page renders, so controllers that check `Accept` return HTML.
     */
    private function renderAsHtml(Request $request, Closure $next): mixed
    {
        $accept = $request->headers->get('Accept');
        $request->headers->set('Accept', 'text/html');

        try {
            return $next($request);
        } finally {
            $request->headers->set('Accept', $accept);
        }
    }

    /**
     * Requests from logged-in users, or with a session cookie or `Authorization` header, skip the cache, because the
     * cache key is shared and their pages can vary.
     */
    private function shouldCache(Request $request): bool
    {
        return Cms::config()->markdownResponses->cache
            && ! Cms::config()->devMode
            && ! craftAuth()->check()
            && ! $request->headers->has('Authorization')
            && ! $request->cookies->has((string) config('session.cookie'));
    }

    /**
     * Returns whether other visitors may get the page's Markdown: once the page's pending headers are applied, it
     * doesn't restrict caching with `private`, `no-cache` or `no-store`, set cookies, or contain the session's CSRF
     * token.
     */
    private function isShareable(Request $request, SymfonyResponse $response): bool
    {
        $probe = clone $response;
        $this->responseHeaders->applyTo($probe, $request);
        $headers = $probe->headers;

        if ($headers->getCookies() !== [] || $headers->hasCacheControlDirective('no-store')) {
            return false;
        }

        // Symfony reports `no-cache, private` for a response that sets no directives, so only count ones code set
        if (CacheControlInspector::isSet($headers) && ($headers->hasCacheControlDirective('private') || $headers->hasCacheControlDirective('no-cache'))) {
            return false;
        }

        $token = $request->hasSession() ? $request->session()->token() : null;

        return ! is_string($token) || $token === '' || ! str_contains((string) $probe->getContent(), $token);
    }

    private function isHtml(SymfonyResponse $response): bool
    {
        return str_contains($this->contentType($response), 'text/html');
    }

    /**
     * Templates can return their own Markdown by setting a `text/markdown` content type.
     */
    private function isMarkdown(SymfonyResponse $response): bool
    {
        return str_starts_with($this->contentType($response), 'text/markdown');
    }

    private function contentType(SymfonyResponse $response): string
    {
        // Headers set with `ResponseHeaders`, such as by a template's `{% header %}` tag, aren't applied until
        // `SetHeaders` runs, so apply them to a blank response to see whether they set a content type.
        $probe = new SymfonyResponse;
        $this->responseHeaders->applyTo($probe, request());

        if ($probe->headers->has('Content-Type')) {
            return strtolower((string) $probe->headers->get('Content-Type'));
        }

        // Symfony sends a response without a content type as `text/html`.
        return strtolower((string) $response->headers->get('Content-Type', 'text/html'));
    }

    private function markdownResponse(string $markdown, bool $viaAccept): Response
    {
        $response = new Response($markdown);
        $this->setMarkdownHeaders($response, $viaAccept);

        // `SetHeaders` applies the page's pending headers, such as a `{% header %}` tag's, after this returns. Set the
        // Markdown headers again after them, so they can't replace the content type or caching policy.
        $this->responseHeaders->modify(function (SymfonyResponse $final) use ($response, $viaAccept): void {
            if ($final === $response) {
                $this->setMarkdownHeaders($final, $viaAccept);
            }
        });

        return $response;
    }

    private function setMarkdownHeaders(SymfonyResponse $response, bool $viaAccept): void
    {
        $response->headers->set('Content-Type', 'text/markdown; charset=UTF-8');
        $response->headers->set('X-Robots-Tag', 'noindex');

        $signals = Cms::config()->markdownResponses->contentSignals;

        if ($signals !== []) {
            $response->headers->set('Content-Signal', collect($signals)
                ->map(fn (string $value, string $key): string => "$key=$value")
                ->implode(', '));
        }

        // The page URL also serves HTML, so shared caches must not store this Markdown response.
        if ($viaAccept) {
            $response->setVary(array_values(array_unique([...$response->getVary(), 'Accept'])));
            $response->headers->set('Cache-Control', 'private, no-cache');
        }
    }
}
