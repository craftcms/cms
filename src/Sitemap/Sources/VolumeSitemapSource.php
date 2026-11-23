<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use Throwable;
use Tpetry\QueryExpressions\Function\Aggregate\Count;
use Tpetry\QueryExpressions\Function\Aggregate\Max;
use Tpetry\QueryExpressions\Language\Alias;

/**
 * Lists the files in a volume with public URLs, such as PDFs, leaving out assets that don’t match the volume’s
 * condition on Settings → Sitemaps. The sitemaps leave volumes out until an administrator includes them.
 *
 * A sitemap can only list URLs on its own host, under its own folder, and an asset has the same URL in every site. So
 * on each host, the volume’s files go in the sitemap of the site whose base URL contains the volume’s URL most
 * closely. Files on other hosts, such as a CDN, can’t be listed.
 *
 * @since 6.0.0
 */
class VolumeSitemapSource implements ElementSitemapSourceInterface
{
    /** How many assets {@see urls()} loads at a time. */
    private const int CHUNK_SIZE = 500;

    /** @var array<int, string>|null */
    private ?array $rootUrls = null;

    /** @var array<int, array{count: int, lastModified: DateTimeInterface|null}> */
    private array $stats = [];

    public function __construct(
        public readonly Volume $volume,
    ) {}

    public function handle(): string
    {
        return "assets-{$this->volume->handle}";
    }

    public function name(): string
    {
        return $this->volume->getUiLabel();
    }

    public function elementType(): string
    {
        return Asset::class;
    }

    public function enabledByDefault(): bool
    {
        return false;
    }

    /**
     * Returns whether any site’s sitemap can list the volume’s files.
     */
    public function hasSitemaps(): bool
    {
        return $this->rootUrls() !== [];
    }

    public function count(Site $site): int
    {
        $query = $this->query($site);

        if ($query === null) {
            return 0;
        }

        if (ElementCaches::isCollectingCacheInfo()) {
            ElementCaches::collectCacheTags($query->getCacheTags());
        }

        return $this->stats($query, $site)['count'];
    }

    public function lastModified(Site $site): ?DateTimeInterface
    {
        $query = $this->query($site);

        return $query !== null ? $this->stats($query, $site)['lastModified'] : null;
    }

    /**
     * Loads the assets a chunk at a time, so a large page doesn’t hold all of them in memory at once.
     *
     * @return iterable<SitemapUrl>
     */
    public function urls(Site $site, int $offset, int $limit): iterable
    {
        $query = $this->query($site)?->orderBy('elements.id');
        $rootUrl = $this->rootUrls()[$site->id] ?? '';
        $lastId = null;

        while ($query !== null && $limit > 0) {
            // The first chunk skips to the page, and later ones continue after the last asset, which avoids a growing offset
            $assets = (clone $query)
                ->when($lastId !== null, fn (AssetQuery $query) => $query->where('elements.id', '>', $lastId), fn (AssetQuery $query) => $query->offset($offset))
                ->limit(min(self::CHUNK_SIZE, $limit))
                ->all();

            if ($assets === []) {
                return;
            }

            foreach ($assets as $asset) {
                $url = $asset->getUrl();

                // An AssetUrlResolving listener can move a file to another host, such as a CDN
                if ($url !== null && str_starts_with($url = Url::absoluteUrl($url, $rootUrl), $rootUrl)) {
                    yield new SitemapUrl($url, $asset->dateUpdated, $asset);
                }
            }

            $lastId = end($assets)->id;
            $limit -= count($assets);
        }
    }

    /**
     * Counts the assets in a site and finds when the newest changed, in one query, since the index needs both.
     *
     * @return array{count: int, lastModified: DateTimeInterface|null}
     */
    private function stats(AssetQuery $query, Site $site): array
    {
        if (isset($this->stats[$site->id])) {
            return $this->stats[$site->id];
        }

        $row = $query->toBase()->reorder()->select([
            new Alias(new Count('*'), 'total'),
            new Alias(new Max('elements.dateUpdated'), 'lastModified'),
        ])->first();

        return $this->stats[$site->id] = [
            'count' => (int) $row->total,
            'lastModified' => $row->lastModified !== null ? Date::parse($row->lastModified, 'UTC') : null,
        ];
    }

    /**
     * Returns the query for the volume’s assets in the site, or `null` if the site’s sitemap doesn’t list them.
     */
    private function query(Site $site): ?AssetQuery
    {
        if (! isset($this->rootUrls()[$site->id])) {
            return null;
        }

        $query = Asset::find()
            ->volumeId([$this->volume->id])
            ->siteId($site->id);

        app(SitemapSources::class)->condition($this)?->modifyQuery($query);

        return $query;
    }

    /**
     * Returns the absolute URL of the volume’s root folder, keyed by the ID of the site whose sitemap lists its files.
     * That’s the site on the URL’s host with the longest base URL that contains it, or none if no site has the host.
     *
     * @return array<int, string>
     */
    private function rootUrls(): array
    {
        if ($this->rootUrls !== null) {
            return $this->rootUrls;
        }

        try {
            $rootUrl = rtrim($this->volume->sourceDisk()->url(''), '/').'/';
        } catch (Throwable) {
            return $this->rootUrls = [];
        }

        // The longest matching site base URL for each host, with its site ID and the volume's URL on that host
        $matches = [];

        foreach (Sites::getAllSites(false) as $site) {
            if (! $site->hasUrls) {
                continue;
            }

            $siteUrl = rtrim(Url::siteUrl(siteId: $site->id), '/').'/';
            $url = Url::absoluteUrl($rootUrl, $siteUrl);
            $host = strtolower(Url::hostInfo($siteUrl));

            if (
                strcasecmp(Url::hostInfo($url), $host) === 0 &&
                str_starts_with(substr($url, strlen($host)), substr($siteUrl, strlen($host))) &&
                strlen($siteUrl) > ($matches[$host]['length'] ?? -1)
            ) {
                $matches[$host] = ['length' => strlen($siteUrl), 'siteId' => (int) $site->id, 'url' => $url];
            }
        }

        return $this->rootUrls = array_column($matches, 'url', 'siteId');
    }
}
