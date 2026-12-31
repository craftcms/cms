<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves XML sitemaps, as a fallback for site requests that would otherwise 404.
 *
 * Each host gets one index at `sitemap.xml`, which lists the sitemaps of every site on the host. Each site gets its own
 * sitemaps, one per source, split into pages at `sitemap-{site}-{source}-{page}.xml` under the site’s base URL, so a site at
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

    /** The most URLs a sitemap page can list, which is the limit search engines accept. */
    public const int MAX_PAGE_SIZE = 50000;

    public function __construct(
        private SitemapSources $sources,
        private Sites $sites,
    ) {}

    /**
     * Returns the response for a request for a sitemap, or `null` if it isn’t one.
     */
    public function respond(Request $request): ?Response
    {
        $path = ResolveSite::requestPath($request);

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
     *
     * Pass `$siteIds` to limit the index and the files it serves to those sites, such as the sites a GraphQL schema
     * can query.
     *
     * @param  list<int>|null  $siteIds
     */
    public function xml(Site $site, string $file, Request $request, ?array $siteIds = null): ?string
    {
        if (! $this->served() || ! $site->hasUrls) {
            return null;
        }

        $url = parse_url(Url::siteUrl(siteId: $site->id));
        $host = isset($url['host']) ? $this->host($url['host'], $url['scheme'] ?? 'https') : null;

        if ($host !== null && $siteIds !== null) {
            $host['sites'] = array_values(array_filter($host['sites'], fn (Site $hostSite): bool => in_array($hostSite->id, $siteIds, true)));
            $host['sitePaths'] = array_intersect_key($host['sitePaths'], array_flip($siteIds));
        }

        $sitemap = $host !== null ? $this->file($request, $host, $file) : null;

        return match (true) {
            $sitemap instanceof Response => $sitemap->isSuccessful() ? (string) $sitemap->getContent() : null,
            $sitemap !== null => $sitemap['xml'],
            default => null,
        };
    }

    /**
     * Returns whether Craft serves sitemaps: they’re turned on in Settings → Sitemaps, and `disallowRobots` is off. In
     * headless mode, front ends serve them through the `sitemap` GraphQL query instead.
     */
    public function served(): bool
    {
        return $this->enabled() && ! Cms::config()->disallowRobots && app(Experiments::class)->isInstalled('sitemaps');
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

        if (! preg_match('/^sitemap-([a-zA-Z][a-zA-Z0-9_]*)-([a-zA-Z][a-zA-Z0-9_-]*)-([1-9][0-9]*)\.xml$/', $file, $match)) {
            return null;
        }

        $site = array_find($host['sites'], fn (Site $site): bool => $site->handle === $match[1]);

        // A site's sitemaps are only served under its own base URL
        if ($site === null || ($directory !== null && $directory !== $host['sitePaths'][$site->id])) {
            return null;
        }

        return $this->page($request, $host, $site, $match[2], (int) $match[3]);
    }

    /**
     * Returns whether Settings → Sitemaps has sitemaps turned on, which is the default.
     */
    public function enabled(): bool
    {
        return (bool) (app(ProjectConfig::class)->get(ProjectConfig::PATH_SITEMAPS.'.enabled') ?? true);
    }

    /**
     * Saves the Settings → Sitemaps settings to the `sitemaps` project config. Only settings that differ from the
     * defaults are stored, and a source that `$sources` leaves out gets the defaults: its `enabledByDefault()` value,
     * with no condition.
     *
     * @param  array<string, array{enabled?: bool, condition?: array<string, mixed>|null}>  $sources  Settings for each
     *                                                                                                source, keyed by handle
     *
     * @throws InvalidArgumentException if a condition isn’t valid for its source
     */
    public function saveSettings(bool $enabled, int $pageSize, array $sources): void
    {
        $settings = [];
        $sourceSettings = [];

        foreach ($this->sources->sources() as $handle => $source) {
            $sourceSetting = [];

            $sourceEnabled = $sources[$handle]['enabled'] ?? $source->enabledByDefault();

            if ($sourceEnabled !== $source->enabledByDefault()) {
                $sourceSetting['enabled'] = $sourceEnabled;
            }

            $config = $sources[$handle]['condition'] ?? null;

            if ($source instanceof ElementSitemapSourceInterface && is_array($config) && isset($config['class'])) {
                $config = $this->sources->createCondition($source, $config)->getConfig();

                // A condition without rules matches every element, so there's nothing to store
                if (($config['conditionRules']['rules'] ?? []) !== []) {
                    $sourceSetting['condition'] = $config;
                }
            }

            if ($sourceSetting !== []) {
                $sourceSettings[$handle] = $sourceSetting;
            }
        }

        if (! $enabled) {
            $settings['enabled'] = false;
        }

        if ($pageSize !== self::DEFAULT_PAGE_SIZE) {
            $settings['pageSize'] = $pageSize;
        }

        if ($sourceSettings !== []) {
            $settings['sources'] = $sourceSettings;
        }

        if ($settings !== []) {
            app(ProjectConfig::class)->set(ProjectConfig::PATH_SITEMAPS, $settings, 'Update sitemap settings.');
        } else {
            app(ProjectConfig::class)->remove(ProjectConfig::PATH_SITEMAPS, 'Update sitemap settings.');
        }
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

        return $this->cached($host, 'sitemap.xml', function () use ($host): array {
            $sitemaps = [];
            $sources = $this->sources->sources();

            foreach ($host['sites'] as $site) {
                $baseUrl = $host['origin'].'/'.($host['sitePaths'][$site->id] !== '' ? $host['sitePaths'][$site->id].'/' : '');

                foreach ($sources as $handle => $source) {
                    if (! $this->sources->enabled($source)) {
                        continue;
                    }

                    $pages = (int) ceil($source->count($site) / self::pageSize());
                    $lastmod = $pages > 0 ? $source->lastModified($site) : null;

                    for ($page = 1; $page <= $pages; $page++) {
                        $sitemaps[] = ['loc' => $baseUrl."sitemap-$site->handle-$handle-$page.xml", 'lastmod' => $lastmod];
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
    private function page(Request $request, array $host, Site $site, string $handle, int $page): Response|array|null
    {
        event($event = new SitemapRendering($request, $host['sites'], $site, $handle, $page));

        if ($event->handled) {
            return $event->response;
        }

        return $this->cached($host, "sitemap-$site->handle-$handle-$page.xml", function () use ($site, $handle, $page): ?array {
            $source = $this->sources->sources()->get($handle);

            if ($source !== null && ! $this->sources->enabled($source)) {
                return null;
            }

            $offset = ($page - 1) * self::pageSize();
            $listed = false;
            $urls = [];
            $lastModified = null;

            foreach ($source?->urls($site, $offset, self::pageSize()) ?? [] as $url) {
                $listed = true;
                event($urlEvent = new SitemapUrlResolving($url, $handle, $site));

                if (! $urlEvent->include) {
                    continue;
                }

                // Keep strings rather than the URL, so a source that yields its URLs a chunk at a time doesn't keep
                // every element in memory, and a 50,000-URL page doesn't keep 50,000 dates
                $lastmod = $urlEvent->url->lastmod;
                $urls[] = ['loc' => $urlEvent->url->loc, 'lastmod' => $lastmod?->format(DATE_ATOM)];

                if ($lastmod !== null && ($lastModified === null || $lastmod > $lastModified)) {
                    $lastModified = $lastmod;
                }
            }

            // An unknown source, or a page past the end of the sitemap, has no URLs
            if (! $listed) {
                return null;
            }

            return [
                'xml' => view('c::sitemaps.sitemap', ['urls' => $urls])->render(),
                'lastModified' => $lastModified !== null ? Date::instance($lastModified) : null,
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
            $paths[] = array_values(array_filter(explode('/', $url['path'] ?? ''), fn (string $segment): bool => $segment !== ''));
            $origin ??= sprintf('%s://%s%s', $url['scheme'] ?? $scheme, $url['host'], isset($url['port']) ? ":{$url['port']}" : '');
        }

        if ($sites === []) {
            return null;
        }

        $sitePaths = array_combine(
            array_map(fn (Site $site): int => (int) $site->id, $sites),
            array_map(fn (array $segments): string => implode('/', $segments), $paths),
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
        $siteIds = implode(',', array_map(fn (Site $site): ?int => $site->id, $host['sites']));
        $cacheKey = 'sitemap:'.sha1($host['baseUrl'].$file.":$siteIds:".self::pageSize());
        $cached = DependencyCache::get($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        ElementCaches::startCollectingCacheInfo();

        // Saving Settings → Sitemaps invalidates all element caches, including when no element query ran, such as
        // when every source is turned off
        ElementCaches::collectCacheTags(['element']);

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
                return $this->guards['guest'] ??= new RequestGuard(fn (): null => null, $this->request);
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
     * Returns the number of URLs on each sitemap page.
     */
    public static function pageSize(): int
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
