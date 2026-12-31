<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\ElementSitemapSourceInterface;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Support\Facades\ElementCaches;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\Aggregate\Count;
use Tpetry\QueryExpressions\Function\Aggregate\Max;
use Tpetry\QueryExpressions\Language\Alias;

/**
 * A base for sitemap sources that list elements. A source returns its element query for a site from {@see query()},
 * and this class counts the elements, finds when the newest changed, and lists their URLs a chunk at a time.
 *
 * A source that also implements {@see ElementSitemapSourceInterface} gets a condition on Settings → Sitemaps, which
 * this class applies to the query. Element queries record their own cache dependencies.
 *
 * @since 6.0.0
 */
abstract class ElementSitemapSource implements SitemapSourceInterface
{
    /** How many elements {@see urls()} loads at a time. */
    protected const int CHUNK_SIZE = 500;

    /** @var array<int, array{count: int, lastModified: DateTimeInterface|null}> */
    private array $stats = [];

    /**
     * Returns the query for the elements the source lists in a site, or `null` if it lists none there. The query
     * should only match elements with URLs in the site.
     *
     * @return ElementQuery<covariant ElementInterface>|null
     */
    abstract protected function query(Site $site): ?ElementQuery;

    public function enabledByDefault(): bool
    {
        return true;
    }

    public function count(Site $site): int
    {
        $query = $this->sitemapQuery($site);

        if (ElementCaches::isCollectingCacheInfo()) {
            $this->collectCacheInfo($query, $site);
        }

        return $query !== null ? $this->stats($query, $site)['count'] : 0;
    }

    public function lastModified(Site $site): ?DateTimeInterface
    {
        $query = $this->sitemapQuery($site);

        return $query !== null ? $this->stats($query, $site)['lastModified'] : null;
    }

    /**
     * Loads the elements a chunk at a time, so a large page doesn’t hold all of them in memory at once.
     *
     * @return iterable<SitemapUrl>
     */
    public function urls(Site $site, int $offset, int $limit): iterable
    {
        $query = $this->sitemapQuery($site)?->orderBy('elements.id');
        $lastId = null;

        while ($query !== null && $limit > 0) {
            // The first chunk skips to the page, and later ones continue after the last element, which avoids a growing offset
            $elements = (clone $query)
                ->when($lastId !== null, fn (ElementQuery $query): ElementQuery => $query->where('elements.id', '>', $lastId), fn (ElementQuery $query): ElementQuery => $query->offset($offset))
                ->limit(min(static::CHUNK_SIZE, $limit))
                ->all();

            if ($elements === []) {
                return;
            }

            yield from $this->chunkUrls($elements, $site);

            $lastId = end($elements)->id;
            $limit -= count($elements);
        }
    }

    /**
     * Returns an element’s URL in the sitemap, or `null` to leave it out.
     */
    protected function elementUrl(ElementInterface $element, Site $site): ?string
    {
        return $element->getUrl();
    }

    /**
     * Records what cached sitemaps depend on, besides the elements the query matches. `$query` is `null` when the
     * source lists nothing in the site.
     *
     * @param  ElementQuery<covariant ElementInterface>|null  $query
     */
    protected function collectCacheInfo(?ElementQuery $query, Site $site): void
    {
        if ($query !== null) {
            ElementCaches::collectCacheTags($query->getCacheTags());
        }
    }

    /**
     * Returns the query with the source’s condition from Settings → Sitemaps applied.
     *
     * @return ElementQuery<covariant ElementInterface>|null
     */
    protected function sitemapQuery(Site $site): ?ElementQuery
    {
        $query = $this->query($site);

        if ($query !== null && $this instanceof ElementSitemapSourceInterface) {
            app(SitemapSources::class)->condition($this)?->modifyQuery($query);
        }

        return $query;
    }

    /**
     * @param  non-empty-list<ElementInterface>  $elements
     * @return list<SitemapUrl>
     */
    private function chunkUrls(array $elements, Site $site): array
    {
        // A URI rewrite updates elements_sites.dateUpdated, and saving a nested element updates its owner’s
        // elements.dateUpdated, so lastmod is the later of the two
        $siteDates = DB::table(Table::ELEMENTS_SITES)
            ->whereIn('elementId', array_map(fn (ElementInterface $element): ?int => $element->id, $elements))
            ->where('siteId', $site->id)
            ->pluck('dateUpdated', 'elementId')
            ->all();

        $urls = [];

        foreach ($elements as $element) {
            $url = $this->elementUrl($element, $site);

            if ($url === null) {
                continue;
            }

            $siteDate = isset($siteDates[$element->id]) ? Date::parse($siteDates[$element->id], 'UTC') : null;
            $lastmod = $siteDate !== null && $element->dateUpdated !== null && $siteDate > $element->dateUpdated ? $siteDate : $element->dateUpdated;
            $urls[] = new SitemapUrl($url, $lastmod, $element);
        }

        return $urls;
    }

    /**
     * Counts the elements in a site and finds when the newest changed, in one query, since the index needs both.
     *
     * @param  ElementQuery<covariant ElementInterface>  $query
     * @return array{count: int, lastModified: DateTimeInterface|null}
     */
    private function stats(ElementQuery $query, Site $site): array
    {
        if (isset($this->stats[$site->id])) {
            return $this->stats[$site->id];
        }

        $row = $query->toBase()->reorder()->select([
            new Alias(new Count('*'), 'total'),
            new Alias(new Max('elements.dateUpdated'), 'elementDate'),
            new Alias(new Max('elements_sites.dateUpdated'), 'siteDate'),
        ])->first();
        $dates = array_filter([$row->elementDate, $row->siteDate]);

        return $this->stats[$site->id] = [
            'count' => (int) $row->total,
            'lastModified' => $dates !== [] ? Date::parse(max($dates), 'UTC') : null,
        ];
    }
}
