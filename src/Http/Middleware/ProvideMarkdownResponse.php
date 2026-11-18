<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Middleware;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\ElementCaches;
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
 * Converts front-end pages to Markdown for `.md` URLs and `Accept: text/markdown` requests, and redirects matching
 * AI agents to the `.md` URL.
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

        // A `.md` URL returns 404 unless the page is converted. Aborting inside the route renders the site's 404 page.
        if (! $this->markdownResponses->handles($request) || $this->markdownResponses->isExcluded($request)) {
            abort_if($viaSuffix, 404);

            return $next($request);
        }

        $viaAccept = ! $viaSuffix && $this->markdownResponses->wantsMarkdownViaAcceptHeader($request);

        if (! $viaSuffix && ! $viaAccept) {
            return $this->handleHtmlRequest($request, $next);
        }

        $cacheKey = $this->shouldCache() ? $this->markdownResponses->cacheKey($request) : null;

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

        if ($cacheKey !== null && $event->cache) {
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
     * Renders an HTML page, then redirects matching agents to its `.md` URL or adds that URL in a `Link` header.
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

        // These headers decide whether this URL returns HTML, Markdown or a redirect.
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
     * The cache key doesn't include the visitor, so logged-in users, whose pages can differ, skip the cache.
     */
    private function shouldCache(): bool
    {
        return Cms::config()->markdownResponses->cache
            && ! Cms::config()->devMode
            && ! craftAuth()->check();
    }

    private function isHtml(SymfonyResponse $response): bool
    {
        return str_contains($this->contentType($response), 'text/html');
    }

    /**
     * A template sends its own Markdown by setting a `text/markdown` content type.
     */
    private function isMarkdown(SymfonyResponse $response): bool
    {
        return str_starts_with($this->contentType($response), 'text/markdown');
    }

    private function contentType(SymfonyResponse $response): string
    {
        foreach (array_reverse($this->responseHeaders->headers) as $header) {
            if (strtolower($header['header']) === 'content-type') {
                return strtolower($header['value']);
            }
        }

        // Symfony sends a response without a content type as `text/html`.
        return strtolower((string) $response->headers->get('Content-Type', 'text/html'));
    }

    private function markdownResponse(string $markdown, bool $viaAccept): Response
    {
        $response = new Response($markdown, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'X-Robots-Tag' => 'noindex',
        ]);

        $signals = Cms::config()->markdownResponses->contentSignals;

        if ($signals !== []) {
            $response->headers->set('Content-Signal', collect($signals)
                ->map(fn (string $value, string $key) => "$key=$value")
                ->implode(', '));
        }

        // The page's own URL also returns HTML, so shared caches must not store this response.
        if ($viaAccept) {
            $response->headers->set('Vary', 'Accept');
            $response->headers->set('Cache-Control', 'private, no-cache');
        }

        return $response;
    }
}
