<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\DB;
use Override;

/**
 * Merges the site-specific relations of a field that has changed from site-specific to global.
 *
 * Each source element keeps the relations and field value it has in the primary site, or in the first site
 * it exists in when it isn’t in the primary site, and loses those in its other sites. Relations already
 * saved globally since the change take precedence over all site-specific ones.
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

            $this->copyFieldValues($sourceId, $keepSiteId);
        }
    }

    /**
     * Copies the field’s stored values from the given site to the source’s other sites,
     * so they match the relations that were kept.
     */
    private function copyFieldValues(int $sourceId, int $fromSiteId): void
    {
        $fieldLayoutId = DB::table(Table::ELEMENTS)->where('id', $sourceId)->value('fieldLayoutId');
        $fieldLayout = $fieldLayoutId ? Fields::getLayoutById($fieldLayoutId) : null;

        $uids = collect($fieldLayout?->getCustomFieldElements())
            ->filter(fn (CustomField $layoutElement) => $layoutElement->getField()->id === $this->fieldId)
            ->map(fn (CustomField $layoutElement) => $layoutElement->uid)
            ->all();

        if ($uids === []) {
            return;
        }

        $siteRows = DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $sourceId)
            ->lockForUpdate()
            ->get(['id', 'siteId', 'content'])
            ->keyBy('siteId');

        $decode = fn (?string $content): array => $content ? Json::decode($content) : [];
        $fromContent = $decode($siteRows->get($fromSiteId)?->content);

        foreach ($siteRows->except([$fromSiteId]) as $row) {
            $content = $decode($row->content);

            foreach ($uids as $uid) {
                if (array_key_exists((string) $uid, $fromContent)) {
                    $content[$uid] = $fromContent[$uid];
                } else {
                    unset($content[$uid]);
                }
            }

            DB::table(Table::ELEMENTS_SITES)
                ->where('id', $row->id)
                ->update(['content' => $content ? Json::encode($content) : null]);
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Delocalizing relations');
    }
}
