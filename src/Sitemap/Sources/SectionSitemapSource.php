<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use ArrayObject;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Support\Facades\ElementCaches;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\Aggregate\Count;
use Tpetry\QueryExpressions\Function\Aggregate\Max;
use Tpetry\QueryExpressions\Language\Alias;

/**
 * Lists a section’s live entries with URLs, in one sitemap per site. Core registers a {@see SingleSitemapSource} for
 * each single and an {@see EntriesSitemapSource} for each other section.
 *
 * The sitemap also lists nested entries that have their own URLs, when their root owner is in the section.
 *
 * @since 6.0.0
 */
abstract class SectionSitemapSource implements SitemapSourceInterface
{
    /**
     * The `$nestedEntryIds` cache holds nested entries with URLs, keyed by their root owner’s section ID, for each
     * site. Core passes one cache to every section’s source, so they look up nested entries once per sitemap build.
     *
     * @param  ArrayObject<int, array<int, list<int>>>  $nestedEntryIds
     */
    public function __construct(
        public readonly Section $section,
        private readonly ArrayObject $nestedEntryIds = new ArrayObject,
    ) {}

    /** How many entries {@see urls()} loads at a time. */
    private const int CHUNK_SIZE = 500;

    /** @var array<int, array{count: int, lastModified: DateTimeInterface|null}> */
    private array $stats = [];

    public function handle(): string
    {
        return "entries-{$this->section->handle}";
    }

    public function name(): string
    {
        return $this->section->getUiLabel();
    }

    public function enabledByDefault(): bool
    {
        return true;
    }

    public function count(Site $site): int
    {
        $query = $this->query($site);

        // Nested entries are read without an element query, and saving any entry invalidates its `*` tag
        if (ElementCaches::isCollectingCacheInfo()) {
            ElementCaches::collectCacheTags(['element::'.Entry::class.'::*']);
        }

        if ($query === null) {
            return 0;
        }

        $this->collectCacheInfo($query, $site);

        return $this->stats($query, $site)['count'];
    }

    public function lastModified(Site $site): ?DateTimeInterface
    {
        $query = $this->query($site);

        return $query !== null ? $this->stats($query, $site)['lastModified'] : null;
    }

    /**
     * Loads the entries a chunk at a time, so a large page doesn’t hold all of them in memory at once.
     *
     * @return iterable<SitemapUrl>
     */
    public function urls(Site $site, int $offset, int $limit): iterable
    {
        $query = $this->query($site)?->orderBy('elements.id');
        $lastId = null;

        while ($query !== null && $limit > 0) {
            // The first chunk skips to the page, and later ones continue after the last entry, which avoids a growing offset
            $entries = (clone $query)
                ->when($lastId !== null, fn (EntryQuery $query) => $query->where('elements.id', '>', $lastId), fn (EntryQuery $query) => $query->offset($offset))
                ->limit(min(self::CHUNK_SIZE, $limit))
                ->all();

            if ($entries === []) {
                return;
            }

            yield from $this->chunkUrls($entries, $site);

            $lastId = end($entries)->id;
            $limit -= count($entries);
        }
    }

    /**
     * @param  non-empty-list<Entry>  $entries
     * @return list<SitemapUrl>
     */
    private function chunkUrls(array $entries, Site $site): array
    {
        // A URI rewrite updates elements_sites.dateUpdated, and saving a nested entry updates its owner’s
        // elements.dateUpdated, so lastmod is the later of the two
        $siteDates = DB::table(Table::ELEMENTS_SITES)
            ->whereIn('elementId', array_map(fn (Entry $entry) => $entry->id, $entries))
            ->where('siteId', $site->id)
            ->pluck('dateUpdated', 'elementId')
            ->all();

        $urls = [];

        foreach ($entries as $entry) {
            $url = $entry->getUrl();

            if ($url === null) {
                continue;
            }

            $siteDate = isset($siteDates[$entry->id]) ? Date::parse($siteDates[$entry->id], 'UTC') : null;
            $lastmod = $siteDate !== null && $entry->dateUpdated !== null && $siteDate > $entry->dateUpdated ? $siteDate : $entry->dateUpdated;
            $urls[] = new SitemapUrl($url, $lastmod, $entry);
        }

        return $urls;
    }

    /**
     * Counts the entries in a site and finds when the newest changed, in one query, since the index needs both.
     *
     * @param  EntryQuery<Entry>  $query
     * @return array{count: int, lastModified: DateTimeInterface|null}
     */
    private function stats(EntryQuery $query, Site $site): array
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

    /**
     * Returns the query for the section’s entries in the site, or `null` if the section has no URLs in it.
     *
     * @return EntryQuery<Entry>|null
     */
    private function query(Site $site): ?EntryQuery
    {
        $section = $this->section;
        $nestedIds = $this->nestedEntryIds((int) $site->id)[$section->id] ?? [];

        if ($nestedIds === [] && ! array_any(
            $section->getSiteSettings(),
            fn ($siteSettings) => $siteSettings->hasUrls && $siteSettings->siteId === $site->id,
        )) {
            return null;
        }

        $query = Entry::find()
            ->siteId($site->id)
            ->where(fn (Builder $query) => $query
                ->where('entries.sectionId', $section->id)
                ->when($nestedIds !== [], fn (Builder $query) => $query->orWhereIn('entries.id', $nestedIds)))
            ->whereNotNull('elements_sites.uri');

        $this->modifyQuery($query);

        return $query;
    }

    /**
     * Narrows the query for the entries the sitemap lists.
     *
     * @param  EntryQuery<Entry>  $query
     */
    protected function modifyQuery(EntryQuery $query): void {}

    /**
     * Makes cached sitemaps depend on the section’s entries, and expire when the next entry is published or expires,
     * which changes the sitemap without a save.
     *
     * @param  EntryQuery<Entry>  $query
     */
    private function collectCacheInfo(EntryQuery $query, Site $site): void
    {
        if (! ElementCaches::isCollectingCacheInfo()) {
            return;
        }

        ElementCaches::collectCacheTags($query->getCacheTags());

        $now = now();
        $next = array_filter([
            (clone $this->query($site))->status(Entry::STATUS_PENDING)->min('entries.postDate'),
            (clone $query)->whereNotNull('entries.expiryDate')->min('entries.expiryDate'),
        ]);

        foreach ($next as $date) {
            $date = Date::parse($date, 'UTC');

            if ($date > $now) {
                ElementCaches::setCacheExpiryDate($date);
            }
        }
    }

    /**
     * Returns the nested entries with URLs in the site, keyed by their root owner’s section ID. This leaves out
     * entries whose root owner isn’t a section entry, or whose chain of owners includes a draft or revision.
     *
     * @return array<int, list<int>>
     */
    private function nestedEntryIds(int $siteId): array
    {
        if (isset($this->nestedEntryIds[$siteId])) {
            return $this->nestedEntryIds[$siteId];
        }

        // Maps each nested entry to its nearest owner that hasn’t been looked up yet
        $owners = DB::table(Table::ENTRIES, 'entries')
            ->join(Table::ELEMENTS_SITES.' as elements_sites', 'elements_sites.elementId', 'entries.id')
            ->whereNull('entries.sectionId')
            ->whereNotNull('entries.primaryOwnerId')
            ->whereNotNull('elements_sites.uri')
            ->where('elements_sites.siteId', $siteId)
            ->distinct()
            ->pluck('entries.primaryOwnerId', 'entries.id')
            ->all();

        $sectionIds = [];

        while ($owners !== []) {
            $rows = DB::table(Table::ENTRIES, 'entries')
                ->join(Table::ELEMENTS.' as elements', 'elements.id', 'entries.id')
                ->whereIn('entries.id', array_unique($owners))
                ->get(['entries.id', 'entries.sectionId', 'entries.primaryOwnerId', 'elements.draftId', 'elements.revisionId'])
                ->keyBy('id');

            foreach ($owners as $entryId => $ownerId) {
                $owner = $rows[$ownerId] ?? null;

                if ($owner === null || $owner->draftId !== null || $owner->revisionId !== null) {
                    unset($owners[$entryId]);
                } elseif ($owner->sectionId !== null) {
                    $sectionIds[(int) $owner->sectionId][] = (int) $entryId;
                    unset($owners[$entryId]);
                } elseif ($owner->primaryOwnerId !== null) {
                    $owners[$entryId] = $owner->primaryOwnerId;
                } else {
                    unset($owners[$entryId]);
                }
            }
        }

        return $this->nestedEntryIds[$siteId] = $sectionIds;
    }
}
