<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\Events\SitemapRendering;
use CraftCms\Cms\Sitemap\Events\SitemapUrlResolving;
use CraftCms\Cms\Support\Config;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Url;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use DateTimeInterface;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves XML sitemaps, as a fallback for site requests that would otherwise 404.
 *
 * Each host gets one index at `sitemap.xml`, which lists the sitemaps of every site on the host. Each site gets its own
 * sitemaps, split into pages at `sitemap-{site}-{source}-{key}-{page}.xml` under the site’s base URL, so a site at
 * `https://example.com/de/` has `https://example.com/de/sitemap-de-entries-blog-1.xml`. The index sits at the path the
 * host’s sites share, usually the host’s root, because an index can only list sitemaps below its own directory.
 *
 * Craft serves no sitemaps when they’re turned off on Settings → Sitemaps, or when `disallowRobots` or `headlessMode`
 * is on. In headless mode, front ends can get them through the `sitemap` GraphQL query instead. It renders them with the `c::sitemaps.index`
 * and `c::sitemaps.sitemap` Blade views, and caches them until the elements they list change.
 *
 * @since 6.0.0
 */
readonly class Sitemaps
{
    /** The number of URLs on each sitemap page, unless Settings → Sitemaps sets another. */
    public const int DEFAULT_PAGE_SIZE = 1000;

    /** How many seconds browsers and shared caches, such as CDNs, can keep a sitemap before they revalidate it. */
    public const int MAX_AGE = 3600;

    public function __construct(
        private SitemapSources $sources,
        private Sites $sites,
        private Container $container,
    ) {}

    /**
     * Returns the response for a request for a sitemap, or `null` if it isn’t one.
     */
    public function respond(Request $request): ?Response
    {
        $path = trim($request->decodedPath(), '/');

        if (
            ! preg_match('/(^|\/)sitemap(-[^\/]+)?\.xml$/', $path) ||
            ! Cms::isInstalled() ||
            ! $request->isSiteRequest() ||
            ! $this->served() ||
            Cms::config()->headlessMode
        ) {
            return null;
        }

        $host = $this->host($request->getHost(), $request->getScheme());

        if ($host === null) {
            return null;
        }

        $slash = strrpos($path, '/');
        $directory = $slash === false ? '' : substr($path, 0, $slash);
        $file = $slash === false ? $path : substr($path, $slash + 1);
        $sitemap = $this->file($request, $host, $file, $directory);

        return $sitemap instanceof Response ? $sitemap : $this->response($request, $sitemap);
    }

    /**
     * Returns the XML of a sitemap file on the host a site is on, for front ends that serve sitemaps themselves, such as
     * through GraphQL in headless mode. `$file` is `sitemap.xml` for the index, or the name of a file the index lists,
     * such as `sitemap-de-entries-blog-1.xml`.
     *
     * Returns `null` when sitemaps are turned off, `disallowRobots` is on, the site has no URLs, or there’s no such
     * file. If a {@see SitemapRendering} listener sets a response, this returns that response’s content.
     */
    public function xml(Site $site, string $file, Request $request): ?string
    {
        if (! $this->served() || ! $site->hasUrls) {
            return null;
        }

        $url = parse_url(Url::siteUrl(siteId: $site->id));
        $host = isset($url['host']) ? $this->host($url['host'], $url['scheme'] ?? 'https') : null;
        $sitemap = $host !== null ? $this->file($request, $host, $file) : null;

        return match (true) {
            $sitemap instanceof Response => $sitemap->isSuccessful() ? (string) $sitemap->getContent() : null,
            $sitemap !== null => $sitemap['xml'],
            default => null,
        };
    }

    /**
     * Returns whether Craft serves sitemaps at all: they’re turned on in Settings → Sitemaps, and `disallowRobots` is
     * off.
     */
    private function served(): bool
    {
        return $this->enabled() && ! Cms::config()->disallowRobots;
    }

    /**
     * @param  array{origin: string, baseUrl: string, path: string, sites: list<Site>, sitePaths: array<int, string>}  $host
     * @return Response|array{xml: string, lastModified: DateTimeInterface|null}|null
     */
    private function file(Request $request, array $host, string $file, ?string $directory = null): Response|array|null
    {
        if ($file === 'sitemap.xml') {
            return $directory === null || $directory === $host['path'] ? $this->index($request, $host) : null;
        }

        if (! preg_match('/^sitemap-([a-zA-Z][a-zA-Z0-9_]*)-([a-zA-Z][a-zA-Z0-9_]*)-([a-zA-Z0-9_-]+)-([1-9][0-9]*)\.xml$/', $file, $match)) {
            return null;
        }

        $site = array_find($host['sites'], fn (Site $site) => $site->handle === $match[1]);

        // A site's sitemaps are only served under its own base URL
        if ($site === null || ($directory !== null && $directory !== $host['sitePaths'][$site->id])) {
            return null;
        }

        return $this->page($request, $host, $site, $match[2], $match[3], (int) $match[4]);
    }

    /**
     * Returns whether Settings → Sitemaps has sitemaps turned on, which is the default.
     */
    public function enabled(): bool
    {
        return (bool) (app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.'.enabled') ?? true);
    }

    /**
     * Returns the URL of the sitemap index that lists a site, or `null` if the site has no URLs. Several sites can share
     * one index, so a site at `https://example.com/nl/` gets `https://example.com/sitemap.xml`.
     */
    public function indexUrl(Site $site): ?string
    {
        if (! $site->hasUrls) {
            return null;
        }

        $url = parse_url(Url::siteUrl(siteId: $site->id));
        $host = isset($url['host']) ? $this->host($url['host'], $url['scheme'] ?? 'https') : null;

        return $host !== null ? $host['baseUrl'].'sitemap.xml' : null;
    }

    /**
     * @param  array{origin: string, baseUrl: string, path: string, sites: list<Site>, sitePaths: array<int, string>}  $host
     * @return Response|array{xml: string, lastModified: DateTimeInterface|null}|null
     */
    private function index(Request $request, array $host): Response|array|null
    {
        event($event = new SitemapRendering($request, $host['sites']));

        if ($event->handled) {
            return $event->response;
        }

        return $this->cached($host, 'sitemap.xml', function () use ($host) {
            $sitemaps = [];

            foreach ($host['sites'] as $site) {
                $baseUrl = $host['origin'].'/'.($host['sitePaths'][$site->id] !== '' ? $host['sitePaths'][$site->id].'/' : '');

                foreach ($this->sources->sourcesByHandle() as $handle => $class) {
                    $source = $this->source($class);

                    foreach ($source->keys($site) as $key) {
                        $pages = (int) ceil($source->count($key, $site) / self::pageSize());
                        $lastmod = $pages > 0 ? $source->lastModified($key, $site) : null;

                        for ($page = 1; $page <= $pages; $page++) {
                            $sitemaps[] = ['loc' => $baseUrl."sitemap-$site->handle-$handle-$key-$page.xml", 'lastmod' => $lastmod];
                        }
                    }
                }
            }

            return [
                'xml' => view('c::sitemaps.index', ['sitemaps' => $sitemaps])->render(),
                'lastModified' => self::newest(array_column($sitemaps, 'lastmod')),
            ];
        });
    }

    /**
     * @param  array{origin: string, baseUrl: string, path: string, sites: list<Site>, sitePaths: array<int, string>}  $host
     * @return Response|array{xml: string, lastModified: DateTimeInterface|null}|null
     */
    private function page(Request $request, array $host, Site $site, string $handle, string $key, int $page): Response|array|null
    {
        $class = $this->sources->sourcesByHandle()->get($handle);

        if ($class === null) {
            return null;
        }

        event($event = new SitemapRendering($request, $host['sites'], $site, $handle, $key, $page));

        if ($event->handled) {
            return $event->response;
        }

        return $this->cached($host, "sitemap-$site->handle-$handle-$key-$page.xml", function () use ($class, $site, $handle, $key, $page) {
            $source = $this->source($class);
            $offset = ($page - 1) * self::pageSize();

            $sourceUrls = $source->urls($key, $site, $offset, self::pageSize());

            // A page past the end of the sitemap has no URLs
            if ($sourceUrls === []) {
                return null;
            }

            $urls = [];

            foreach ($sourceUrls as $url) {
                event($urlEvent = new SitemapUrlResolving($url, $handle, $key, $site));

                if ($urlEvent->include) {
                    $urls[] = $urlEvent->url;
                }
            }

            return [
                'xml' => view('c::sitemaps.sitemap', ['urls' => $urls])->render(),
                'lastModified' => self::newest(array_map(fn (SitemapUrl $url) => $url->lastmod, $urls)),
            ];
        });
    }

    /**
     * Returns the sites with URLs on a host, each site’s path, and the base URL and path they share, which is where the
     * host’s sitemap index lives. Returns `null` if no site with URLs is on the host.
     *
     * @return array{origin: string, baseUrl: string, path: string, sites: list<Site>, sitePaths: array<int, string>}|null
     */
    private function host(string $hostName, string $scheme): ?array
    {
        $sites = [];
        $paths = [];
        $origin = null;

        foreach ($this->sites->getAllSites(false) as $site) {
            if (! $site->hasUrls) {
                continue;
            }

            $url = parse_url(Url::siteUrl(siteId: $site->id));

            if (strcasecmp($url['host'] ?? '', $hostName) !== 0) {
                continue;
            }

            $sites[] = $site;
            $paths[] = array_values(array_filter(explode('/', $url['path'] ?? ''), fn (string $segment) => $segment !== ''));
            $origin ??= sprintf('%s://%s%s', $url['scheme'] ?? $scheme, $url['host'], isset($url['port']) ? ":{$url['port']}" : '');
        }

        if ($sites === []) {
            return null;
        }

        $sitePaths = array_combine(
            array_map(fn (Site $site) => (int) $site->id, $sites),
            array_map(fn (array $segments) => implode('/', $segments), $paths),
        );
        $shared = array_shift($paths);

        foreach ($paths as $segments) {
            $length = 0;

            while (isset($shared[$length], $segments[$length]) && $shared[$length] === $segments[$length]) {
                $length++;
            }

            $shared = array_slice($shared, 0, $length);
        }

        $path = implode('/', $shared);

        return [
            'origin' => $origin,
            'baseUrl' => $origin.'/'.($path !== '' ? "$path/" : ''),
            'path' => $path,
            'sites' => $sites,
            'sitePaths' => $sitePaths,
        ];
    }

    /**
     * Returns a cached sitemap, or builds one and caches it with the element cache dependencies its queries record.
     *
     * @param  array{origin: string, baseUrl: string, path: string, sites: list<Site>, sitePaths: array<int, string>}  $host
     * @param  Closure(): (array{xml: string, lastModified: DateTimeInterface|null}|null)  $build
     * @return array{xml: string, lastModified: DateTimeInterface|null}|null
     */
    private function cached(array $host, string $file, Closure $build): ?array
    {
        $siteIds = implode(',', array_map(fn (Site $site) => $site->id, $host['sites']));
        $cacheKey = 'sitemap:'.sha1($host['baseUrl'].$file.":$siteIds:".self::pageSize());
        $cached = DependencyCache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        ElementCaches::startCollectingCacheInfo();

        try {
            $sitemap = $this->asGuest($build);
        } finally {
            [$dependency, $expiresIn] = ElementCaches::stopCollectingCacheInfo();
        }

        $ttl = Config::durationInSeconds(Cms::config()->cacheDuration) ?: null;

        if ($expiresIn !== null) {
            $ttl = $ttl !== null ? min($ttl, $expiresIn) : $expiresIn;
        }

        if ($sitemap !== null && $ttl !== 0) {
            DependencyCache::put($cacheKey, $sitemap, $ttl, $dependency);
        }

        return $sitemap;
    }

    /**
     * Runs a callback with no logged-in user, the way a crawler requests sitemaps, so condition rules and listeners
     * that depend on the current user give the same answer whoever's request builds the cached sitemap. The visitor's
     * session isn't changed.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asGuest(Closure $callback): mixed
    {
        $auth = app(Factory::class);
        $request = app('request');

        app()->instance('auth', new class(app(), $request) extends AuthManager
        {
            public function __construct($app, private readonly Request $request)
            {
                parent::__construct($app);
            }

            public function guard($name = null)
            {
                return $this->guards['guest'] ??= new RequestGuard(fn () => null, $this->request);
            }
        });
        Facade::clearResolvedInstance('auth');

        try {
            return $callback();
        } finally {
            app()->instance('auth', $auth);
            Facade::clearResolvedInstance('auth');
        }
    }

    /**
     * @param  array{xml: string, lastModified: DateTimeInterface|null}|null  $sitemap
     */
    private function response(Request $request, ?array $sitemap): ?Response
    {
        if ($sitemap === null) {
            return null;
        }

        // Shared caches, such as CDNs, can keep a sitemap for an hour, and revalidate it with its ETag after that
        $response = response($sitemap['xml'], 200, ['Content-Type' => 'application/xml; charset=UTF-8'])
            ->setEtag(sha1($sitemap['xml']))
            ->setPublic()
            ->setMaxAge(self::MAX_AGE);

        if ($sitemap['lastModified'] !== null) {
            $response->setLastModified($sitemap['lastModified']);
        }

        $response->isNotModified($request);

        return $response;
    }

    /**
     * @param  class-string<SitemapSourceInterface>  $class
     */
    private function source(string $class): SitemapSourceInterface
    {
        return $this->container->make($class);
    }

    private static function pageSize(): int
    {
        return max(1, (int) (app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.'.pageSize') ?? self::DEFAULT_PAGE_SIZE));
    }

    /**
     * @param  array<DateTimeInterface|null>  $dates
     */
    private static function newest(array $dates): ?DateTimeInterface
    {
        $dates = array_filter($dates);

        return $dates !== [] ? Date::instance(max($dates)) : null;
    }
}
