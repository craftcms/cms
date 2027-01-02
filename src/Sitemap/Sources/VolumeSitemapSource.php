<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use Throwable;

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
class VolumeSitemapSource extends ElementSitemapSource implements ElementSitemapSourceInterface
{
    /** @var array<int, string>|null */
    private ?array $rootUrls = null;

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

    /**
     * Leaves out files that an `AssetUrlResolving` listener moved to another host, such as a CDN.
     */
    protected function elementUrl(ElementInterface $element, Site $site): ?string
    {
        $url = $element->getUrl();
        $rootUrl = $this->rootUrls()[$site->id] ?? null;

        if ($url === null || $rootUrl === null) {
            return null;
        }

        $url = Url::absoluteUrl($url, $rootUrl);

        return str_starts_with($url, $rootUrl) ? $url : null;
    }

    /**
     * Returns the query for the volume’s assets in the site, or `null` if the site’s sitemap doesn’t list them.
     *
     * @return AssetQuery<Asset>|null
     */
    protected function query(Site $site): ?AssetQuery
    {
        if (! isset($this->rootUrls()[$site->id])) {
            return null;
        }

        return Asset::find()
            ->volumeId([$this->volume->id])
            ->siteId($site->id);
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
