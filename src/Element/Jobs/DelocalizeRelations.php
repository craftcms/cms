<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Override;
use stdClass;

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
    /**
     * @var array<class-string<ElementInterface>, array{ids: int[], handles: string[]}> Sources whose stored values changed, by element type
     */
    private array $changedSources = [];

    public function __construct(
        public int $fieldId,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        // Leave the relations alone if the field has been made translatable again since this job was queued
        if (DB::table(Table::FIELDS)->where('id', $this->fieldId)->value('translationMethod') !== TranslationMethod::None->value) {
            return;
        }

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

        try {
            foreach ($sourceIds as $i => $sourceId) {
                $this->setProgress((int) (($i / max($totalSources, 1)) * 100));

                DB::transaction(fn () => $this->delocalizeSource($sourceId, $siteIds));
            }
        } finally {
            if ($totalSources > 0) {
                app(ElementCaches::class)->invalidateAll();
            }

            $this->updateSearchIndexes();
        }
    }

    /**
     * @param  int[]  $siteIds  All site IDs, primary site first
     */
    private function delocalizeSource(int $sourceId, array $siteIds): void
    {
        // Lock the source’s site rows before its relations, in the same order element saves write them
        $siteRows = DB::table(Table::ELEMENTS_SITES)
            ->where('elementId', $sourceId)
            ->lockForUpdate()
            ->get(['id', 'siteId', 'content'])
            ->keyBy('siteId');

        $relations = DB::table(Table::RELATIONS)
            ->where('fieldId', $this->fieldId)
            ->where('sourceId', $sourceId);

        $relationSiteIds = (clone $relations)->distinct()->pluck('sourceSiteId');

        if ($relationSiteIds->contains(null)) {
            $keepSiteId = null;
        } else {
            $keepSiteId = collect($siteIds)->first(fn (int $siteId) => $siteRows->has($siteId))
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

            $this->copyFieldValues($sourceId, $siteRows, $keepSiteId);
        }
    }

    /**
     * Copies the field’s stored values from the given site to the source’s other sites,
     * so they match the relations that were kept.
     *
     * @param  Collection<int|string, stdClass>  $siteRows  The source’s site rows, indexed by site ID
     */
    private function copyFieldValues(int $sourceId, Collection $siteRows, int $fromSiteId): void
    {
        $element = DB::table(Table::ELEMENTS)->where('id', $sourceId)->first(['type', 'fieldLayoutId']);
        $fieldLayout = $element?->fieldLayoutId ? Fields::getLayoutById($element->fieldLayoutId) : null;

        $instances = collect($fieldLayout?->getCustomFieldElements())
            ->filter(fn (CustomField $layoutElement) => $layoutElement->getField()->id === $this->fieldId);

        if ($instances->isEmpty()) {
            return;
        }

        $decode = fn (?string $content): array => $content ? Json::decode($content) : [];
        $fromContent = $decode($siteRows->get($fromSiteId)?->content);
        $changed = false;

        foreach ($siteRows->except([$fromSiteId]) as $row) {
            $oldContent = $decode($row->content);
            $content = $oldContent;

            foreach ($instances as $layoutElement) {
                if (array_key_exists($layoutElement->uid, $fromContent)) {
                    $content[$layoutElement->uid] = $fromContent[$layoutElement->uid];
                } else {
                    unset($content[$layoutElement->uid]);
                }
            }

            if ($content === $oldContent) {
                continue;
            }

            DB::table(Table::ELEMENTS_SITES)
                ->where('id', $row->id)
                ->update(['content' => $content ? Json::encode($content) : null]);
            $changed = true;
        }

        if ($changed) {
            $this->changedSources[$element->type] ??= ['ids' => [], 'handles' => []];
            $this->changedSources[$element->type]['ids'][] = $sourceId;
            foreach ($instances as $layoutElement) {
                $this->changedSources[$element->type]['handles'][] = $layoutElement->getField()->handle;
            }
        }
    }

    /**
     * Reindexes the field’s values on sources whose stored values changed, if the field is searchable.
     */
    private function updateSearchIndexes(): void
    {
        if ($this->changedSources === [] || ! Fields::getFieldById($this->fieldId)?->searchable) {
            return;
        }

        foreach ($this->changedSources as $elementType => ['ids' => $ids, 'handles' => $handles]) {
            dispatch(new UpdateSearchIndex(
                elementType: $elementType,
                elementId: $ids,
                fieldHandles: array_values(array_unique($handles)),
            ));
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Delocalizing relations');
    }
}
