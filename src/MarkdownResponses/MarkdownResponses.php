<?php

declare(strict_types=1);

namespace CraftCms\Cms\MarkdownResponses;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;
use League\Uri\Uri;

/**
 * It depends on the current site, so it’s scoped to the request.
 *
 * @since 6.0.0
 */
#[Scoped]
readonly class MarkdownResponses
{
    /** The request attribute that marks requests whose URL ended in `.md`. */
    public const string SUFFIX_ATTRIBUTE = 'craft.markdownResponses.suffix';

    /** The cache tag applied to every cached Markdown response. */
    public const string CACHE_TAG = 'markdown-responses';

    public function __construct(
        private Sites $sites,
    ) {}

    /**
     * Returns the `.md` URL for a page, or `null` when Markdown responses or `.md` URLs are disabled.
     *
     * A site's home page uses `index.md` under the site's base URL.
     */
    public function url(string $url): ?string
    {
        $config = Cms::config()->markdownResponses;

        if (! $config->enabled || ! $config->detectViaMdSuffix || ! app(Experiments::class)->isInstalled('markdownResponses')) {
            return null;
        }

        $uri = Uri::new($url);
        $path = rtrim($uri->getPath(), '/');
        $path .= $path === '' || $this->isSiteBaseUrl($uri->getHost(), $path) ? '/index.md' : '.md';

        return $uri->withPath($path)->toString();
    }

    /**
     * Returns whether Markdown responses apply to the request. Requires the feature to be enabled, headless mode to be
     * off, and a safe front-end request that isn't an action, preview, or token request.
     */
    public function handles(Request $request): bool
    {
        return Cms::config()->markdownResponses->enabled
            && ! Cms::config()->headlessMode
            && $request->isMethodSafe()
            && $request->isSiteRequest()
            && ! $request->isActionRequest()
            && ! $request->isPreview()
            && ! $request->getHadToken()
            && app(Experiments::class)->isInstalled('markdownResponses');
    }

    public function isExcluded(Request $request): bool
    {
        $path = $this->sites->getRequestPath($request);

        return array_any(Cms::config()->markdownResponses->excludedUriPatterns, fn (string $pattern) => Str::is(trim($pattern, '/'), $path));
    }

    public function wantsMarkdownViaAcceptHeader(Request $request): bool
    {
        return Cms::config()->markdownResponses->detectViaAcceptHeader
            && str_contains(strtolower((string) $request->header('Accept')), 'text/markdown');
    }

    public function isMatchingUserAgent(Request $request): bool
    {
        $userAgent = strtolower((string) $request->userAgent());

        if ($userAgent === '') {
            return false;
        }

        return array_any(Cms::config()->markdownResponses->detectViaUserAgents, fn (string $pattern): bool => $pattern !== '' && str_contains($userAgent, strtolower($pattern)));
    }

    public function cacheKey(Request $request): string
    {
        $query = array_diff_key($request->query(), array_flip(Cms::config()->markdownResponses->ignoredQueryParams));
        ksort($query);

        return sprintf(
            'markdown-responses::%s::%s',
            $this->sites->getCurrentSite()->id,
            hash('xxh128', $this->sites->getRequestPath($request).'?'.http_build_query($query)),
        );
    }

    /**
     * Compares only the host and path, because requests behind a TLS-terminating proxy can arrive over `http`.
     * A relative URL matches a site base URL on any host.
     */
    private function isSiteBaseUrl(?string $host, string $path): bool
    {
        foreach ($this->sites->getAllSites() as $site) {
            $baseUrl = $site->getBaseUrl();

            if ($baseUrl === null) {
                continue;
            }

            $baseUri = Uri::new($baseUrl);

            if (rtrim($baseUri->getPath(), '/') === $path && ($host === null || $baseUri->getHost() === $host)) {
                return true;
            }
        }

        return false;
    }
}
