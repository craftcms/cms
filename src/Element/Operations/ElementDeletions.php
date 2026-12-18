<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Activity\Data\ActivitySubject;
use CraftCms\Cms\Activity\ElementActivity;
use CraftCms\Cms\Activity\EventTypes\ElementDeleted as ElementDeletedActivity;
use CraftCms\Cms\Activity\EventTypes\ElementRestored as ElementRestoredActivity;
use CraftCms\Cms\Activity\EventTypes\ElementSiteRemoved;
use CraftCms\Cms\Activity\EventTypes\ElementTrashed;
use CraftCms\Cms\Activity\StructuralElementActivity;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementDeletedForSite;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementDeletingForSite;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Element\Events\ElementRestoring;
use CraftCms\Cms\Element\Events\ElementsMerged;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Jobs\UpdateElementSlugsAndUris;
use CraftCms\Cms\Element\Queries\Exceptions\ElementNotFoundException;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Table as TableField;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Structure\Models\StructureElement as StructureElementModel;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Activities;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Query;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * @internal
 *
 * @since 6.0.0
 */
readonly class ElementDeletions
{
    public function __construct(
        private Elements $elements,
        private ElementWrites $elementWrites,
        private ElementCaches $elementCaches,
        private CacheInvalidator $cacheInvalidator,
        private Search $search,
        private Releases $releases,
    ) {}

    public function mergeElementsByIds(int $mergedElementId, int $prevailingElementId): bool
    {
        if (! $mergedElement = $this->elements->getElementById($mergedElementId)) {
            throw new ElementNotFoundException("No element exists with the ID '$mergedElementId'");
        }

        if (! $prevailingElement = $this->elements->getElementById($prevailingElementId)) {
            throw new ElementNotFoundException("No element exists with the ID '$prevailingElementId'");
        }

        return $this->mergeElements($mergedElement, $prevailingElement);
    }

    public function mergeElements(ElementInterface $mergedElement, ElementInterface $prevailingElement): bool
    {
        $mergedSubject = ActivitySubject::fromElement($mergedElement);
        $prevailingSubject = ActivitySubject::fromElement($prevailingElement);

        return DB::transaction(function () use ($mergedElement, $prevailingElement, $mergedSubject, $prevailingSubject): bool {
            $data = DB::table(Table::RELATIONS, 'r')
                ->select(['r.sourceId', 'r.sourceSiteId', 'e.type'])
                ->join(Table::ELEMENTS.' as e', 'e.id', 'r.sourceId')
                ->where('r.targetId', $mergedElement->id)
                ->get()
                ->groupBy(['type', fn ($relation) => $relation->sourceSiteId ?? '*']);

            foreach ($data as $elementType => $typeData) {
                foreach ($typeData as $siteId => $relations) {
                    /** @var class-string<ElementInterface> $elementType */
                    $query = $elementType::find()
                        ->id($relations->pluck('sourceId'))
                        ->siteId($siteId)
                        ->drafts(null)
                        ->revisions(null)
                        ->trashed(null)
                        ->status(null);

                    if ($siteId === '*') {
                        $query->unique();
                    }

                    $query->cursor()->each(function (ElementInterface $element) use ($prevailingElement, $mergedElement): void {
                        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                            $fieldValue = $element->getCustomFieldRawValue($field->handle);
                            if (
                                $field instanceof BaseRelationField &&
                                is_array($fieldValue) &&
                                in_array($mergedElement->id, $fieldValue)
                            ) {
                                if (in_array($prevailingElement->id, $fieldValue)) {
                                    $value = array_values(array_filter($fieldValue, fn ($value): bool => $value !== $mergedElement->id));
                                } else {
                                    $value = array_map(fn ($value): mixed => $value === $mergedElement->id ? $prevailingElement->id : $value, $fieldValue);
                                }

                                $element->setFieldValue($field->handle, $value);
                            } elseif ($field instanceof TableField) {
                                $field->replaceRelations($element, [$mergedElement->id], $prevailingElement->id);
                            }
                        }

                        if (! empty($element->getDirtyFields())) {
                            $element->resaving = true;
                            $this->elementWrites->saveElement($element, false);
                        }
                    });
                }
            }

            $relations = DB::table(Table::RELATIONS)
                ->select(['id', 'fieldId', 'sourceId', 'sourceSiteId'])
                ->where('targetId', $mergedElement->id)
                ->get();

            if ($relations->isNotEmpty()) {
                $relationKey = fn (object $relation): string => "{$relation->fieldId}:{$relation->sourceId}:{$relation->sourceSiteId}";
                $prevailingRelations = DB::table(Table::RELATIONS)
                    ->select(['fieldId', 'sourceId', 'sourceSiteId'])
                    ->where('targetId', $prevailingElement->id)
                    ->whereIn('fieldId', $relations->pluck('fieldId'))
                    ->whereIn('sourceId', $relations->pluck('sourceId'))
                    ->get()
                    ->keyBy($relationKey);
                $relationIds = $relations
                    ->reject(fn (object $relation) => $prevailingRelations->has($relationKey($relation)))
                    ->pluck('id');

                if ($relationIds->isNotEmpty()) {
                    DB::table(Table::RELATIONS)
                        ->whereIn('id', $relationIds)
                        ->update([
                            'targetId' => $prevailingElement->id,
                            'dateUpdated' => Query::prepareDateForDb(now()),
                        ]);
                }
            }

            $structureElements = DB::table(Table::STRUCTUREELEMENTS)
                ->select(['id', 'structureId', 'lft', 'rgt', 'level'])
                ->where('elementId', $mergedElement->id)
                ->get();

            if ($structureElements->isNotEmpty()) {
                $prevailingStructureIds = DB::table(Table::STRUCTUREELEMENTS)
                    ->where('elementId', $prevailingElement->id)
                    ->whereIn('structureId', $structureElements->pluck('structureId'))
                    ->pluck('structureId', 'structureId');
                $takenOverStructureElements = $structureElements
                    ->reject(fn (object $structureElement) => $prevailingStructureIds->has($structureElement->structureId));

                if ($takenOverStructureElements->isNotEmpty()) {
                    DB::table(Table::STRUCTUREELEMENTS)
                        ->whereIn('id', $takenOverStructureElements->pluck('id'))
                        ->update([
                            'elementId' => $prevailingElement->id,
                            'dateUpdated' => Query::prepareDateForDb(now()),
                        ]);

                    // The children now have a different parent, so their URIs may change
                    $childIds = $takenOverStructureElements
                        ->flatMap(fn (object $structureElement) => DB::table(Table::STRUCTUREELEMENTS)
                            ->where('structureId', $structureElement->structureId)
                            ->where('lft', '>', $structureElement->lft)
                            ->where('rgt', '<', $structureElement->rgt)
                            ->where('level', $structureElement->level + 1)
                            ->pluck('elementId'))
                        ->unique()
                        ->values()
                        ->all();

                    if (! empty($childIds)) {
                        // Update each site separately, so a URI change in any site reaches the children’s descendants
                        $this->updateSlugsAndUrisInEachSite($mergedElement::class, $childIds);
                    }
                }
            }

            $elementType = $this->elements->getElementTypeById($prevailingElement->id);

            if ($elementType !== null && ($refHandle = $elementType::refHandle()) !== null) {
                $refTagPrefix = '{'.$refHandle.':';

                dispatch(new FindAndReplace(
                    find: $refTagPrefix.$mergedElement->id.':',
                    replace: $refTagPrefix.$prevailingElement->id.':',
                    description: I18N::prep('Updating element references'),
                ))->afterCommit();

                dispatch(new FindAndReplace(
                    find: $refTagPrefix.$mergedElement->id.'}',
                    replace: $refTagPrefix.$prevailingElement->id.'}',
                    description: I18N::prep('Updating element references'),
                ))->afterCommit();
            }

            event(new ElementsMerged($mergedElement->id, $prevailingElement->id));

            if (! $this->deleteElement($mergedElement, recordActivity: false)) {
                return false;
            }

            StructuralElementActivity::recordMerged($mergedSubject, $prevailingSubject);

            return true;
        });
    }

    /**
     * @param  class-string<ElementInterface>|null  $elementType
     */
    public function deleteElementById(
        int $elementId,
        ?string $elementType = null,
        ?int $siteId = null,
        bool $hardDelete = false,
    ): bool {
        $elementType ??= $this->elements->getElementTypeById($elementId);

        if ($elementType === null) {
            return false;
        }

        if ($siteId === null && $elementType::isLocalized() && Sites::isMultiSite()) {
            $siteId = (int) DB::table(Table::ELEMENTS_SITES)
                ->where('elementId', $elementId)
                ->value('siteId');

            if ($siteId === 0) {
                return false;
            }
        }

        $element = $this->elements->getElementById($elementId, $elementType, $siteId);

        if (! $element) {
            return false;
        }

        return $this->deleteElement($element, $hardDelete);
    }

    public function deleteElement(
        ElementInterface $element,
        bool $hardDelete = false,
        bool $recordActivity = true,
    ): bool {
        return $this->cacheInvalidator->deferInvalidations(
            fn (): bool => $this->deleteElementInScope($element, $hardDelete, $recordActivity),
        );
    }

    /**
     * Deletes an element while cache invalidations are deferred.
     *
     * @see deleteElement()
     */
    private function deleteElementInScope(
        ElementInterface $element,
        bool $hardDelete,
        bool $recordActivity,
    ): bool {
        event($event = new ElementDeleting($element, $hardDelete));

        $element->hardDelete = $hardDelete || $event->hardDelete;

        if (! $event->isValid) {
            return false;
        }

        if (! $element->beforeDelete()) {
            return false;
        }

        $recordActivity = $recordActivity &&
            $this->shouldRecordLifecycleActivity($element);

        $delete = function () use ($element, $recordActivity): bool {
            DB::beginTransaction();
            DateTimeHelper::pause();

            try {
                $elementRecord = DB::table(Table::ELEMENTS)
                    ->select('dateDeleted')
                    ->where('id', $element->id)
                    ->lockForUpdate()
                    ->first();

                if ($elementRecord === null) {
                    DB::rollBack();

                    return false;
                }

                if (! $element->hardDelete && $elementRecord->dateDeleted !== null) {
                    DB::commit();

                    return true;
                }

                if (
                    $element instanceof NestedElementInterface &&
                    ! $element->deletedWithOwner &&
                    $elementRecord->dateDeleted === null &&
                    ($owner = $element->getOwner()) !== null &&
                    (
                        (! $element->getIsDraft() && ! $element->getIsRevision()) ||
                        $owner->getIsDraft() ||
                        $owner->getIsRevision()
                    )
                ) {
                    $this->elements->touchElementAndOwners($owner);
                }

                $movedChildIds = [];
                // Use locking reads, which see other deletions' committed shifts even in an older transaction snapshot
                while (($record = StructureElementModel::where('elementId', $element->id)->lockForUpdate()->first()) !== null) {
                    while (($child = $record->children(1)->lockForUpdate()->first()) !== null) {
                        /** @var StructureElementModel $child */
                        $child->insertBefore($record);
                        $movedChildIds[] = $child->elementId;
                        $record->refreshForUpdate();
                    }
                    $record->deleteWithChildren();
                }

                // The children moved up a level, so their URIs (and their descendants’) may have changed.
                // Update each site on its own, since the children may not exist in this element’s site,
                // and their URIs may only depend on their parent in some sites.
                if (! empty($movedChildIds)) {
                    $this->updateSlugsAndUrisInEachSite($element::class, array_values(array_unique($movedChildIds)));
                }

                // After commit, so another process can't cache the element as it was before the delete
                $this->elementCaches->invalidateForElementAfterCommit($element);

                if ($element->hardDelete) {
                    // Remove drafts and revisions first. Otherwise PostgreSQL can null their elements' canonicalId after
                    // cascading away their draft or revision rows, which violates the draftId or revisionId foreign key.
                    DB::table(Table::DRAFTS)->where('canonicalId', $element->id)->delete();
                    DB::table(Table::REVISIONS)->where('canonicalId', $element->id)->delete();
                    DB::table(Table::ELEMENTS)->delete($element->id);
                    // Forget any memoized element types, as their elements could have been cascade-deleted
                    $this->elements->forgetElementTypes();
                    DB::table(Table::SEARCHINDEX)
                        ->where('elementId', $element->id)
                        ->delete();
                } else {
                    DB::table(Table::ELEMENTS)
                        ->where('id', $element->id)
                        ->update([
                            'dateUpdated' => $now = Query::prepareDateForDb(now()),
                            'dateDeleted' => $now,
                            'deletedWithOwner' => $element->deletedWithOwner,
                        ]);

                    $this->setDraftAndRevisionDeletionState($element->id);

                    $wasTrashed = $element->trashed;
                    $previousDateDeleted = $element->dateDeleted;
                    DB::afterRollBack(static function () use ($element, $wasTrashed, $previousDateDeleted): void {
                        $element->trashed = $wasTrashed;
                        $element->dateDeleted = $previousDateDeleted;
                    });

                    $element->trashed = true;
                }

                $element->dateDeleted = now();
                $element->afterDelete();

                if ($recordActivity) {
                    $event = $element->hardDelete
                        ? new ElementDeletedActivity(
                            subject: $element,
                            site: Sites::getSiteById($element->siteId),
                        )
                        : new ElementTrashed(
                            subject: $element,
                            site: Sites::getSiteById($element->siteId),
                        );

                    Activities::record($event);
                }

                if (! $element->hardDelete) {
                    BulkOps::trackElement($element);
                }

                DB::commit();
            } catch (Throwable $throwable) {
                DB::rollBack();

                throw $throwable;
            } finally {
                DateTimeHelper::resume();
            }

            event(new ElementDeleted($element));

            return true;
        };

        // Hold each structure's lock until the node is gone and the tree is shifted, so another delete or move in
        // the structure can't act on bounds this one is changing. Lock the structures in ID order to avoid deadlocks,
        // and after the release's row locks, as publishing a release takes them in that order too.
        $structureIds = StructureElementModel::where('elementId', $element->id)
            ->orderByDesc('structureId')
            ->pluck('structureId')
            ->unique();

        foreach ($structureIds as $structureId) {
            $delete = fn () => Structures::withLock($structureId, $delete);
        }

        return BulkOps::ensure(fn (): bool => $this->releases->withElementDeletion($element, $delete));
    }

    public function deleteElementForSite(ElementInterface $element): void
    {
        $this->deleteElementsForSite([$element]);
    }

    /**
     * @param  ElementInterface[]  $elements
     */
    public function deleteElementsForSite(array $elements): void
    {
        if (empty($elements)) {
            return;
        }

        $firstElement = reset($elements);
        $elementType = $firstElement::class;

        foreach ($elements as $element) {
            if ($element::class !== $elementType || $element->siteId !== $firstElement->siteId) {
                throw new InvalidArgumentException('All elements must have the same type and site ID.');
            }
        }

        DB::transaction(function () use ($elements, $firstElement): void {
            $this->releases->lockElements(...array_values($elements));

            $siteElementIds = DB::table(Table::ELEMENTS_SITES)
                ->whereIn('elementId', Arr::pluck($elements, 'id'))
                ->where('siteId', $firstElement->siteId)
                ->lockForUpdate()
                ->pluck('elementId')
                ->flip();

            $elements = array_filter(
                $elements,
                fn (ElementInterface $element) => $siteElementIds->has($element->id),
            );

            if ($elements === []) {
                return;
            }

            // (element queries ignore the siteId param when there's only one site, so check that first)
            if (Sites::isMultiSite(withTrashed: true)) {
                $multiSiteElementIds = $firstElement::find()
                    ->id(Arr::pluck($elements, 'id'))
                    ->status(null)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->siteId(['not', $firstElement->siteId])
                    ->unique()
                    ->pluck('elements.id')
                    ->all();
            } else {
                $multiSiteElementIds = [];
            }

            $multiSiteElementIdsIdx = array_flip($multiSiteElementIds);
            $multiSiteElements = [];
            $singleSiteElements = [];

            foreach ($elements as $element) {
                if (isset($multiSiteElementIdsIdx[$element->id])) {
                    $multiSiteElements[] = $element;
                } else {
                    $singleSiteElements[] = $element;
                }
            }

            if (! empty($multiSiteElements)) {
                foreach ($multiSiteElements as $element) {
                    event(new ElementDeletingForSite($element));
                }

                foreach ($multiSiteElements as $element) {
                    $element->beforeDeleteForSite();
                }

                DB::table(Table::ELEMENTS_SITES)
                    ->whereIn('elementId', $multiSiteElementIds)
                    ->where('siteId', $firstElement->siteId)
                    ->delete();

                $this->elementWrites->resaveElements(
                    query: $firstElement::find()
                        ->id($multiSiteElementIds)
                        ->status(null)
                        ->drafts(null)
                        ->provisionalDrafts(null)
                        ->site('*')
                        ->unique(),
                    continueOnError: true,
                    updateSearchIndex: false,
                );

                foreach ($multiSiteElements as $element) {
                    $element->afterDeleteForSite();

                    if ($this->shouldRecordLifecycleActivity($element)) {
                        Activities::record(new ElementSiteRemoved(
                            subject: $element,
                            site: Sites::getSiteById($element->siteId),
                        ));
                    }
                }

                foreach ($multiSiteElements as $element) {
                    event(new ElementDeletedForSite($element));
                }
            }

            // Delete any single-site elements the same way they'd be deleted normally (soft-deleted),
            // except for drafts, which are always hard-deleted, and nested elements, which get deleted for a site
            // along with their owners and couldn't be restored on their own
            foreach ($singleSiteElements as $element) {
                $hardDelete = (
                    $element->getIsDraft() ||
                    ($element instanceof NestedElementInterface && $element->getPrimaryOwnerId() !== null)
                );
                $this->deleteElement($element, $hardDelete);
            }
        });
    }

    public function restoreElement(ElementInterface $element): bool
    {
        return $this->restoreElements([$element]);
    }

    /**
     * @param  ElementInterface[]  $elements
     */
    public function restoreElements(array $elements): bool
    {
        return $this->cacheInvalidator->deferInvalidations(fn (): bool => $this->restoreElementsInScope($elements));
    }

    /**
     * Restores elements while cache invalidations are deferred.
     *
     * @param  ElementInterface[]  $elements
     *
     * @see restoreElements()
     */
    private function restoreElementsInScope(array $elements): bool
    {
        foreach ($elements as $element) {
            event(new ElementRestoring($element));

            if (! $element->beforeRestore()) {
                return false;
            }
        }

        DB::beginTransaction();

        try {
            $recordActivity = [];
            $otherSiteElements = [];
            $elementStates = DB::table(Table::ELEMENTS)
                ->whereIn('id', Arr::pluck($elements, 'id'))
                ->lockForUpdate()
                ->pluck('dateDeleted', 'id');

            foreach ($elements as $element) {
                if (! $elementStates->has($element->id) && $element->uid !== null) {
                    DB::rollBack();

                    return false;
                }

                $recordActivity[spl_object_id($element)] = $this->shouldRecordLifecycleActivity($element) &&
                    $elementStates->get($element->id) !== null;
            }

            /** @var Element $element */
            foreach ($elements as $element) {
                $supportedSites = Arr::keyBy(ElementHelper::supportedSitesForElement($element), 'siteId');
                if (empty($supportedSites)) {
                    throw new UnsupportedSiteException($element, $element->siteId,
                        "Element $element->id has no supported sites.");
                }

                if (! isset($supportedSites[$element->siteId])) {
                    throw new UnsupportedSiteException($element, $element->siteId,
                        'Attempting to restore an element in an unsupported site.');
                }

                $otherSiteIds = array_keys(Arr::except($supportedSites, $element->siteId));

                if (! empty($otherSiteIds)) {
                    $siteElements = $element->getLocalizedQuery()
                        ->siteId($otherSiteIds)
                        ->status(null)
                        ->archived($element->archived)
                        ->trashed(null)
                        ->ignorePlaceholders()
                        ->all();
                } else {
                    $siteElements = [];
                }

                $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                if (! $element->validate()) {
                    Log::warning("Unable to restore element $element->id: doesn't pass essential validation: ".print_r($element->errors()->all(), true), [__METHOD__]);
                    DB::rollBack();

                    return false;
                }

                foreach ($siteElements as $siteElement) {
                    if ($siteElement === $element) {
                        continue;
                    }

                    $siteElement->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

                    if (! $siteElement->validate()) {
                        Log::warning("Unable to restore element $element->id: doesn't pass essential validation for site $siteElement->siteId: ".print_r($siteElement->errors()->all(), true), [__METHOD__]);
                        throw new Exception("Element $element->id doesn't pass essential validation for site $siteElement->siteId.");
                    }
                }

                DB::table(Table::ELEMENTS)
                    ->where('id', $element->id)
                    ->update([
                        'dateDeleted' => null,
                        'dateUpdated' => Query::prepareDateForDb(now()),
                        'deletedWithOwner' => null,
                    ]);

                $this->setDraftAndRevisionDeletionState($element->id, false);

                $otherSiteElements[spl_object_id($element)] = $siteElements;

                // After commit, so another process can't cache the element as it was before the restore
                $this->elementCaches->invalidateForElementAfterCommit($element);
            }

            foreach ($elements as $element) {
                $element->afterRestore();
            }

            // After every afterRestore(), so fields that own nested elements index them once they're restored,
            // including nested elements restored in the same batch as their owner
            $restoredElements = [];
            foreach ($elements as $element) {
                $restoredElements[] = $element;
                array_push($restoredElements, ...array_values($otherSiteElements[spl_object_id($element)]));
            }

            foreach ($this->freshElements($restoredElements) as $element) {
                // The URI format may have changed, or another element may have taken the URI, while this one was in
                // the trash. Elements are only back in their structures now, so their URIs can use their parents.
                if ($element::hasUris()) {
                    $oldUri = $element->uri;

                    try {
                        $this->elements->setElementUri($element);
                    } catch (OperationAbortedException) {
                        // Restoring validation only allows this for disabled elements, which keep their current URI
                        if ($element->enabled && $element->getEnabledForSite()) {
                            Log::warning("Unable to restore element $element->id: couldn’t generate a unique URI for site $element->siteId.", [__METHOD__]);
                            DB::rollBack();

                            return false;
                        }
                    }

                    DB::table(Table::ELEMENTS_SITES)
                        ->where('elementId', $element->id)
                        ->where('siteId', $element->siteId)
                        ->update(['slug' => $element->slug, 'uri' => $element->uri]);

                    // Descendants restored before the element still have URIs based on its old one
                    if ($element->uri !== $oldUri) {
                        try {
                            $this->elements->updateDescendantSlugsAndUris($element, false);
                        } catch (OperationAbortedException) {
                            // Keep the descendants’ current URIs
                        }
                    }
                }

                $this->search->indexElementAttributes($element);
            }

            foreach ($elements as $element) {
                $element->trashed = false;
                $element->dateDeleted = null;
                $element->deletedWithOwner = null;

                if ($recordActivity[spl_object_id($element)]) {
                    Activities::record(new ElementRestoredActivity(
                        subject: $element,
                        site: Sites::getSiteById($element->siteId),
                    ));
                }

                event(new ElementRestored($element));
            }

            DB::commit();
        } catch (Throwable $throwable) {
            DB::rollBack();

            throw $throwable;
        }

        return true;
    }

    /**
     * Loads restored elements as they're saved, without the field values they cached while they were in the trash,
     * such as nested elements that hadn't been restored yet.
     *
     * Elements are loaded in batches that share an element type, site, archived state, and revision state, since
     * fields such as Content Block load their values for a whole batch based on its first element.
     *
     * @param  ElementInterface[]  $elements
     * @return iterable<ElementInterface>
     */
    private function freshElements(array $elements): iterable
    {
        $groups = [];
        foreach ($elements as $element) {
            $key = implode(':', [$element::class, $element->siteId, (int) $element->archived, (int) $element->getIsRevision()]);
            $groups[$key][] = $element;
        }

        foreach ($groups as $group) {
            foreach (array_chunk($group, 100) as $chunk) {
                $first = $chunk[0];
                $loaded = $first::find()
                    ->id(Arr::pluck($chunk, 'id'))
                    ->siteId($first->siteId)
                    ->status(null)
                    ->archived($first->archived)
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->revisions(null)
                    ->ignorePlaceholders()
                    ->indexBy('id')
                    ->all();

                foreach ($chunk as $element) {
                    yield $loaded[$element->id] ?? $element;
                }
            }
        }
    }

    private function shouldRecordLifecycleActivity(ElementInterface $element): bool
    {
        return $element->uid !== null &&
            ElementActivity::shouldRecord($element);
    }

    private function setDraftAndRevisionDeletionState(int $canonicalId, bool $delete = true): void
    {
        foreach (['draftId' => Table::DRAFTS, 'revisionId' => Table::REVISIONS] as $foreignKey => $table) {
            DB::table(Table::ELEMENTS, 'e')
                ->whereIn(
                    "e.$foreignKey",
                    DB::table($table, 't')
                        ->select('t.id')
                        ->where('t.canonicalId', $canonicalId),
                )
                ->update([
                    'dateDeleted' => $delete ? Query::prepareDateForDb(now()) : null,
                ]);
        }
    }

    /**
     * Queues slug and URI updates for elements (and their descendants) in every site, including disabled ones.
     *
     * @param  class-string<ElementInterface>  $elementType
     * @param  int[]  $elementIds
     */
    private function updateSlugsAndUrisInEachSite(string $elementType, array $elementIds): void
    {
        foreach (Sites::getAllSiteIds(true) as $siteId) {
            dispatch(new UpdateElementSlugsAndUris(
                elementType: $elementType,
                elementId: $elementIds,
                siteId: $siteId,
                updateOtherSites: false,
            ))->afterCommit();
        }
    }
}
