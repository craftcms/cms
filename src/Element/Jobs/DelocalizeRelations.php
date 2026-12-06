<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * Merges the site-specific relations of a field that has changed from site-specific to global.
 *
 * Each source element keeps the relations it has in the primary site, or in the first site it exists in
 * when it isn’t in the primary site, and loses those in its other sites. Relations already saved globally
 * since the change take precedence over all site-specific ones.
 *
 * @since 6.0.0
 */
class DelocalizeRelations extends Job
{
    public function __construct(
        public int $fieldId,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        $sourceIds = DB::table(Table::RELATIONS)
            ->where('fieldId', $this->fieldId)
            ->whereNotNull('sourceSiteId')
            ->distinct()
            ->orderBy('sourceId')
            ->pluck('sourceId');

        $totalSources = $sourceIds->count();
        $primarySiteId = Sites::getPrimarySite()->id;
        $siteIds = Sites::getAllSiteIds(withDisabled: true)
            ->reject(fn (int $siteId) => $siteId === $primarySiteId)
            ->prepend($primarySiteId)
            ->all();

        foreach ($sourceIds as $i => $sourceId) {
            $this->setProgress((int) (($i / max($totalSources, 1)) * 100));

            DB::transaction(fn () => $this->delocalizeSource($sourceId, $siteIds));
        }
    }

    /**
     * @param  int[]  $siteIds  All site IDs, primary site first
     */
    private function delocalizeSource(int $sourceId, array $siteIds): void
    {
        $relations = DB::table(Table::RELATIONS)
            ->where('fieldId', $this->fieldId)
            ->where('sourceId', $sourceId);

        $relationSiteIds = (clone $relations)->distinct()->pluck('sourceSiteId');

        if ($relationSiteIds->contains(null)) {
            $keepSiteId = null;
        } else {
            $sourceSiteIds = DB::table(Table::ELEMENTS_SITES)
                ->where('elementId', $sourceId)
                ->pluck('siteId');

            $keepSiteId = collect($siteIds)->first(fn (int $siteId) => $sourceSiteIds->contains($siteId))
                ?? collect($siteIds)->first(fn (int $siteId) => $relationSiteIds->contains($siteId));
        }

        (clone $relations)
            ->whereNotNull('sourceSiteId')
            ->when($keepSiteId !== null, fn ($query) => $query->where('sourceSiteId', '!=', $keepSiteId))
            ->delete();

        if ($keepSiteId !== null) {
            (clone $relations)
                ->where('sourceSiteId', $keepSiteId)
                ->update([
                    'sourceSiteId' => null,
                    'dateUpdated' => Query::prepareDateForDb(now()),
                ]);
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Delocalizing relations');
    }
}
