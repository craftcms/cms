<?php

declare(strict_types=1);

namespace CraftCms\Cms\Sitemap\Sources;

use ArrayObject;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\ElementCaches;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Lists a section’s live entries with URLs, in one sitemap per site. Core registers a {@see SingleSitemapSource} for
 * each single and an {@see EntriesSitemapSource} for each other section.
 *
 * The sitemap also lists nested entries that have their own URLs, when their root owner is in the section.
 *
 * @since 6.0.0
 */
abstract class SectionSitemapSource extends ElementSitemapSource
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

    public function handle(): string
    {
        return "entries-{$this->section->handle}";
    }

    public function name(): string
    {
        return $this->section->getUiLabel();
    }

    /**
     * Returns the query for the section’s entries in the site, or `null` if the section has no URLs in it.
     *
     * @return EntryQuery<Entry>|null
     */
    protected function query(Site $site): ?EntryQuery
    {
        $section = $this->section;
        $nestedIds = $this->nestedEntryIds((int) $site->id)[$section->id] ?? [];

        if ($nestedIds === [] && ! array_any(
            $section->getSiteSettings(),
            fn (SectionSiteSettings $siteSettings): bool => $siteSettings->hasUrls && $siteSettings->siteId === $site->id,
        )) {
            return null;
        }

        return Entry::find()
            ->siteId($site->id)
            ->where(fn (Builder $query) => $query
                ->where('entries.sectionId', $section->id)
                ->when($nestedIds !== [], fn (Builder $query) => $query->orWhereIn('entries.id', $nestedIds)))
            ->whereNotNull('elements_sites.uri');
    }

    /**
     * Makes cached sitemaps depend on the section’s entries, and expire when the next entry is published or expires,
     * which changes the sitemap without a save.
     *
     * @param  ElementQuery<covariant ElementInterface>|null  $query
     */
    protected function collectCacheInfo(?ElementQuery $query, Site $site): void
    {
        // Nested entries are read without an element query, and saving any entry invalidates its `*` tag
        ElementCaches::collectCacheTags(['element::'.Entry::class.'::*']);

        if (! $query instanceof EntryQuery) {
            return;
        }

        parent::collectCacheInfo($query, $site);

        $now = now();
        $next = array_filter([
            (clone $query)->status(Entry::STATUS_PENDING)->min('entries.postDate'),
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
