<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Sitemap\Contracts\SitemapSourceInterface;
use CraftCms\Cms\Sitemap\Data\SitemapUrl;
use CraftCms\Cms\Sitemap\SitemapSources;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sections;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Lists live entries with URLs, in one sitemap per section and site, keyed by the section’s handle.
 *
 * A section’s sitemap also lists nested entries that have their own URLs, when their root owner is in the section. It
 * leaves out entries that don’t match the source’s condition on Settings → Sitemaps.
 *
 * @since 6.0.0
 */
class EntriesSitemapSource implements SitemapSourceInterface
{
    /**
     * Nested entries with URLs, keyed by their root owner’s section ID, for each set of sites.
     *
     * @var array<string, array<int, list<int>>>
     */
    private array $nestedEntryIds = [];

    public static function handle(): string
    {
        return 'entries';
    }

    public static function elementType(): string
    {
        return Entry::class;
    }

    public function keys(Site $site): array
    {
        $siteIds = [(int) $site->id];
        $nested = $this->nestedEntryIds($siteIds);

        // Sections and nested entries are read without an element query. Saving a section invalidates the entry type's
        // caches, and saving any entry invalidates its `*` tag.
        if (ElementCaches::isCollectingCacheInfo()) {
            ElementCaches::collectCacheTags(['element::'.Entry::class, 'element::'.Entry::class.'::*']);
        }

        return Sections::getAllSections()
            ->filter(fn (Section $section) => isset($nested[$section->id]) || array_any(
                $section->getSiteSettings(),
                fn ($siteSettings) => $siteSettings->hasUrls && in_array($siteSettings->siteId, $siteIds, true),
            ))
            ->map(fn (Section $section) => $section->handle)
            ->values()
            ->all();
    }

    public function count(string $key, Site $site): int
    {
        $sites = [$site];
        $query = $this->query($key, $sites);

        if ($query === null) {
            return 0;
        }

        $this->collectCacheInfo($query, $key, $sites);

        return $query->count();
    }

    public function lastModified(string $key, Site $site): ?DateTimeInterface
    {
        $query = $this->query($key, [$site]);
        $dates = array_filter([
            $query?->max('elements.dateUpdated'),
            $query?->max('elements_sites.dateUpdated'),
        ]);

        return $dates !== [] ? Date::parse(max($dates), 'UTC') : null;
    }

    public function urls(string $key, Site $site, int $offset, int $limit): array
    {
        $sites = [$site];
        $entries = $this->query($key, $sites)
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
     * @param  list<Site>  $sites
     * @return EntryQuery<Entry>|null
     */
    private function query(string $key, array $sites): ?EntryQuery
    {
        $section = Sections::getSectionByHandle($key);

        if ($section === null) {
            return null;
        }

        $siteIds = self::siteIds($sites);
        $nestedIds = $this->nestedEntryIds($siteIds)[$section->id] ?? [];

        $query = Entry::find()
            ->siteId($siteIds)
            ->where(fn (Builder $query) => $query
                ->where('entries.sectionId', $section->id)
                ->when($nestedIds !== [], fn (Builder $query) => $query->orWhereIn('entries.id', $nestedIds)))
            ->whereNotNull('elements_sites.uri');

        app(SitemapSources::class)->condition(self::handle())?->modifyQuery($query);

        return $query;
    }

    /**
     * Makes cached sitemaps depend on the section’s entries, and expire when the next entry is published or expires,
     * which changes the sitemap without a save.
     *
     * @param  EntryQuery<Entry>  $query
     * @param  list<Site>  $sites
     */
    private function collectCacheInfo(EntryQuery $query, string $key, array $sites): void
    {
        if (! ElementCaches::isCollectingCacheInfo()) {
            return;
        }

        ElementCaches::collectCacheTags($query->getCacheTags());

        $now = now();
        $next = array_filter([
            (clone $this->query($key, $sites))->status(Entry::STATUS_PENDING)->min('entries.postDate'),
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
