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
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Support\Facades\ElementCaches;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Lists a section’s live entries with URLs, in one sitemap per site. Core registers one for each section.
 *
 * The sitemap also lists nested entries that have their own URLs, when their root owner is in the section. It leaves
 * out entries that don’t match the entry condition on Settings → Sitemaps.
 *
 * @since 6.0.0
 */
class EntriesSitemapSource implements SitemapSourceInterface
{
    /**
     * The `$nestedEntryIds` cache holds nested entries with URLs, keyed by their root owner’s section ID, for each set
     * of sites. Core passes one cache to every section’s source, so they look up nested entries once per sitemap build.
     *
     * @param  ArrayObject<string, array<int, list<int>>>  $nestedEntryIds
     */
    public function __construct(
        public readonly Section $section,
        private readonly ArrayObject $nestedEntryIds = new ArrayObject,
    ) {}

    public function handle(): string
    {
        return "entries-{$this->section->handle}";
    }

    public function elementType(): string
    {
        return Entry::class;
    }

    public function count(Site $site): int
    {
        $sites = [$site];
        $query = $this->query($sites);

        // Nested entries are read without an element query, and saving any entry invalidates its `*` tag
        if (ElementCaches::isCollectingCacheInfo()) {
            ElementCaches::collectCacheTags(['element::'.Entry::class.'::*']);
        }

        if ($query === null) {
            return 0;
        }

        $this->collectCacheInfo($query, $sites);

        return $query->count();
    }

    public function lastModified(Site $site): ?DateTimeInterface
    {
        $query = $this->query([$site]);
        $dates = array_filter([
            $query?->max('elements.dateUpdated'),
            $query?->max('elements_sites.dateUpdated'),
        ]);

        return $dates !== [] ? Date::parse(max($dates), 'UTC') : null;
    }

    public function urls(Site $site, int $offset, int $limit): array
    {
        $sites = [$site];
        $entries = $this->query($sites)
            ?->orderBy('elements.id')
            ->offset($offset)
            ->limit($limit)
            ->all() ?? [];

        if ($entries === []) {
            return [];
        }

        // A URI rewrite updates elements_sites.dateUpdated, and saving a nested entry updates its owner’s
        // elements.dateUpdated, so lastmod is the later of the two
        $siteDates = DB::table(Table::ELEMENTS_SITES)
            ->whereIn('elementId', array_map(fn (Entry $entry) => $entry->id, $entries))
            ->whereIn('siteId', self::siteIds($sites))
            ->get(['elementId', 'siteId', 'dateUpdated'])
            ->mapWithKeys(fn (object $row) => ["$row->elementId:$row->siteId" => Date::parse($row->dateUpdated, 'UTC')])
            ->all();

        $urls = [];

        foreach ($entries as $entry) {
            $url = $entry->getUrl();

            if ($url === null) {
                continue;
            }

            $siteDate = $siteDates["$entry->id:$entry->siteId"] ?? null;
            $lastmod = $siteDate !== null && $entry->dateUpdated !== null && $siteDate > $entry->dateUpdated ? $siteDate : $entry->dateUpdated;
            $urls[] = new SitemapUrl($url, $lastmod, $entry);
        }

        return $urls;
    }

    /**
     * Returns the query for the section’s entries in the sites, or `null` if the section has no URLs in them.
     *
     * @param  list<Site>  $sites
     * @return EntryQuery<Entry>|null
     */
    private function query(array $sites): ?EntryQuery
    {
        $section = $this->section;
        $siteIds = self::siteIds($sites);
        $nestedIds = $this->nestedEntryIds($siteIds)[$section->id] ?? [];

        if ($nestedIds === [] && ! array_any(
            $section->getSiteSettings(),
            fn ($siteSettings) => $siteSettings->hasUrls && in_array($siteSettings->siteId, $siteIds, true),
        )) {
            return null;
        }

        $query = Entry::find()
            ->siteId($siteIds)
            ->where(fn (Builder $query) => $query
                ->where('entries.sectionId', $section->id)
                ->when($nestedIds !== [], fn (Builder $query) => $query->orWhereIn('entries.id', $nestedIds)))
            ->whereNotNull('elements_sites.uri');

        app(SitemapSources::class)->condition(Entry::class)?->modifyQuery($query);

        return $query;
    }

    /**
     * Makes cached sitemaps depend on the section’s entries, and expire when the next entry is published or expires,
     * which changes the sitemap without a save.
     *
     * @param  EntryQuery<Entry>  $query
     * @param  list<Site>  $sites
     */
    private function collectCacheInfo(EntryQuery $query, array $sites): void
    {
        if (! ElementCaches::isCollectingCacheInfo()) {
            return;
        }

        ElementCaches::collectCacheTags($query->getCacheTags());

        $now = now();
        $next = array_filter([
            (clone $this->query($sites))->status(Entry::STATUS_PENDING)->min('entries.postDate'),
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
     * Returns the nested entries with URLs in the sites, keyed by their root owner’s section ID. This leaves out
     * entries whose root owner isn’t a section entry, or whose chain of owners includes a draft or revision.
     *
     * @param  list<int>  $siteIds
     * @return array<int, list<int>>
     */
    private function nestedEntryIds(array $siteIds): array
    {
        $cacheKey = implode(',', $siteIds);

        if (isset($this->nestedEntryIds[$cacheKey])) {
            return $this->nestedEntryIds[$cacheKey];
        }

        // Maps each nested entry to its nearest owner that hasn’t been looked up yet
        $owners = DB::table(Table::ENTRIES, 'entries')
            ->join(Table::ELEMENTS_SITES.' as elements_sites', 'elements_sites.elementId', 'entries.id')
            ->whereNull('entries.sectionId')
            ->whereNotNull('entries.primaryOwnerId')
            ->whereNotNull('elements_sites.uri')
            ->whereIn('elements_sites.siteId', $siteIds)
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

        return $this->nestedEntryIds[$cacheKey] = $sectionIds;
    }

    /**
     * @param  list<Site>  $sites
     * @return list<int>
     */
    private static function siteIds(array $sites): array
    {
        return array_map(fn (Site $site) => (int) $site->id, $sites);
    }
}
