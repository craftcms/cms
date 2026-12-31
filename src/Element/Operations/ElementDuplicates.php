<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Activity\StructuralElementActivity;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Exceptions\UnsupportedSiteException;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use UnitEnum;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @internal
 *
 * @since 6.0.0
 */
readonly class ElementDuplicates
{
    public function __construct(
        private ElementWrites $elementWrites,
        private ElementUris $elementUris,
        private ElementDeletions $elementDeletions,
        private Drafts $drafts,
        private Structures $structures,
    ) {}

    /**
     * @param  array<string, mixed>  $newAttributes
     *
     * @throws UnsupportedSiteException
     * @throws InvalidElementException
     * @throws HttpException
     * @throws Throwable
     */
    public function duplicateElement(
        ElementInterface $element,
        array $newAttributes = [],
        bool $placeInStructure = true,
        bool $asUnpublishedDraft = false,
        bool $checkAuthorization = false,
        bool $copyModifiedFields = false,
    ): ElementInterface {
        if (! $element->id) {
            throw new Exception('Attempting to duplicate an unsaved element.');
        }

        $element->getFieldValues();
        if ($element instanceof Entry && $element->sectionId && ! isset($newAttributes['id'])) {
            $element->getAuthorIds();
        }

        $mainClone = clone $element;
        $mainClone->id = null;
        $mainClone->uid = Str::uuid()->toString();
        $mainClone->draftId = null;
        $mainClone->siteSettingsId = null;
        $mainClone->root = null;
        $mainClone->lft = null;
        $mainClone->rgt = null;
        $mainClone->level = null;
        $mainClone->dateCreated = null;
        $mainClone->dateUpdated = null;
        $mainClone->dateLastMerged = null;
        $mainClone->duplicateOf = $element;
        $mainClone->setCanonicalId(null);

        Arr::pull($newAttributes, 'behaviors', []);
        $mainClone->setRevisionNotes(Arr::pull($newAttributes, 'revisionNotes'));

        $siteAttributes = Arr::pull($newAttributes, 'siteAttributes', []);

        Typecast::configure($mainClone, Arr::merge(
            $newAttributes,
            $siteAttributes[$mainClone->siteId] ?? [],
        ));

        $supportedSites = Arr::keyBy(ElementHelper::supportedSitesForElement($mainClone), 'siteId');
        if (! isset($supportedSites[$mainClone->siteId])) {
            throw new UnsupportedSiteException($element, $mainClone->siteId,
                'Attempting to duplicate an element in an unsupported site.');
        }

        $dirtyFields = $mainClone->getDirtyFields();
        foreach ($mainClone->getFieldValues() as $handle => $value) {
            if (is_object($value) && ! $value instanceof UnitEnum) {
                $mainClone->setFieldValue($handle, clone $value);
            }
        }
        $mainClone->setDirtyFields($dirtyFields, false);

        if ($checkAuthorization && ! (Gate::check($asUnpublishedDraft ? 'duplicateAsDraft' : 'duplicate', $mainClone) && Gate::check('save', $mainClone))) {
            abort(403, 'User not authorized to duplicate this element.');
        }

        if (! $asUnpublishedDraft && $mainClone->draftId && $mainClone->draftId === $element->draftId) {
            if ($element->getIsDerivative()) {
                $mainClone->draftName = $this->drafts->generateDraftName($element->getCanonicalId());
            } else {
                $mainClone->draftName = t('First draft');
            }
            $mainClone->draftNotes = null;
            $mainClone->setCanonicalId($element->getCanonicalId());
            $mainClone->draftCreatorId = currentUser()?->getCraftUserId();
            $mainClone->draftId = $this->drafts->insertDraftRow(
                name: $mainClone->draftName,
                creatorId: $mainClone->draftCreatorId,
                canonicalId: $element->getCanonicalId(),
                trackChanges: $mainClone->trackDraftChanges,
            );
        }

        if ($asUnpublishedDraft) {
            $mainClone->draftName = t('First draft');
            $mainClone->draftNotes = null;
            $mainClone->setCanonicalId(null);
            $mainClone->draftCreatorId = currentUser()?->getCraftUserId();
            $mainClone->draftId = $this->drafts->insertDraftRow(
                name: $mainClone->draftName,
                creatorId: $mainClone->draftCreatorId,
                trackChanges: $mainClone->trackDraftChanges,
            );
        }

        $restrictedSiteIds = $this->restrictedSiteIds($mainClone, $supportedSites);
        foreach ($restrictedSiteIds as $siteId) {
            $supportedSites[$siteId]['propagate'] = false;
        }

        $mainClone->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $mainClone->validate();

        if ($mainClone->errors()->has('uri') && $mainClone->enabled) {
            $mainClone->enabled = false;
            $mainClone->validate();
        }

        if ($mainClone->errors()->isNotEmpty()) {
            throw new InvalidElementException($mainClone,
                'Element '.$element->id.' could not be duplicated because it doesn\'t validate.');
        }

        BulkOps::ensure(function () use (
            $mainClone,
            $supportedSites,
            $restrictedSiteIds,
            $element,
            $copyModifiedFields,
            $placeInStructure,
            $newAttributes,
            $siteAttributes,
            $asUnpublishedDraft,
        ): void {
            DB::beginTransaction();
            try {
                $savedSiteElements = [$mainClone->siteId => $mainClone];
                if (! $this->elementWrites->save(
                    $mainClone,
                    false,
                    false,
                    null,
                    $supportedSites,
                    saveContent: true,
                )) {
                    throw new InvalidElementException($mainClone,
                        'Element '.$element->id.' could not be duplicated for site '.$element->siteId);
                }

                if ($copyModifiedFields) {
                    $this->copyModifiedFields($element, $mainClone);
                }

                StructuralElementActivity::recordDuplicated($element, $mainClone);

                if (
                    $placeInStructure &&
                    $mainClone->getIsCanonical() &&
                    ! $mainClone->root &&
                    (! $mainClone->structureId || ! $element->structureId || $mainClone->structureId === $element->structureId)
                ) {
                    $canonical = $element->getCanonical(true);
                    if ($canonical->structureId && $canonical->root) {
                        $mode = isset($newAttributes['id']) ? Mode::Auto : Mode::Insert;
                        $this->structures->moveAfter($canonical->structureId, $mainClone, $canonical, $mode);
                    }
                }

                $propagatedTo = [$mainClone->siteId => true];
                $mainClone->newSiteIds = [];

                $otherSiteIds = array_keys(Arr::except($supportedSites, [$mainClone->siteId, ...$restrictedSiteIds]));
                if ($element->id && $otherSiteIds !== []) {
                    $siteElements = $this->elementWrites->otherSiteElements($element)
                        ->siteId($otherSiteIds)
                        ->all();

                    foreach ($siteElements as $siteElement) {
                        $siteElement->getFieldValues();

                        $siteClone = clone $siteElement;
                        $siteClone->duplicateOf = $siteElement;
                        $siteClone->id = $mainClone->id;
                        $siteClone->uid = $mainClone->uid;
                        $siteClone->structureId = $mainClone->structureId;
                        $siteClone->root = $mainClone->root;
                        $siteClone->lft = $mainClone->lft;
                        $siteClone->rgt = $mainClone->rgt;
                        $siteClone->level = $mainClone->level;
                        $siteClone->enabled = $mainClone->enabled;
                        $siteClone->siteSettingsId = null;
                        $siteClone->dateCreated = $mainClone->dateCreated;
                        $siteClone->dateUpdated = $mainClone->dateUpdated;
                        $siteClone->dateLastMerged = null;
                        $siteClone->setCanonicalId(null);

                        Typecast::configure($siteClone, Arr::merge(
                            $newAttributes,
                            $siteAttributes[$siteElement->siteId] ?? [],
                        ));
                        $siteClone->siteId = $siteElement->siteId;
                        // Set these after $newAttributes, which may have set `propagating` to `false` for $mainClone
                        // (see https://github.com/craftcms/cms/issues/20151)
                        $siteClone->propagating = true;
                        $siteClone->propagatingFrom = $mainClone;

                        if ($asUnpublishedDraft) {
                            $siteClone->draftId = $mainClone->draftId;
                            $siteClone->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                        }

                        $dirtyFields = $siteClone->getDirtyFields();
                        foreach ($siteClone->getFieldValues() as $handle => $value) {
                            if (is_object($value) && ! $value instanceof UnitEnum) {
                                $siteClone->setFieldValue($handle, clone $value);
                            }
                        }
                        $siteClone->setDirtyFields($dirtyFields, false);

                        if ($element::hasUris()) {
                            $siteClone->validate(['slug']);

                            if ($siteClone->errors()->has('slug')) {
                                throw new InvalidElementException($siteClone,
                                    "Element $element->id could not be duplicated for site $siteElement->siteId: ".$siteClone->errors()->first('slug'));
                            }

                            try {
                                $this->elementUris->setElementUri($siteClone);
                            } catch (OperationAbortedException) {
                                // Oh well, not worth bailing over
                            }
                        }

                        if (! $this->elementWrites->save(
                            $siteClone,
                            false,
                            false,
                            supportedSites: $supportedSites,
                            saveContent: true,
                        )) {
                            throw new InvalidElementException($siteClone,
                                "Element $element->id could not be duplicated for site $siteElement->siteId: ".implode(', ',
                                    $siteClone->getFirstErrors()));
                        }

                        if ($copyModifiedFields) {
                            $this->copyModifiedFields($siteElement, $siteClone);
                        }

                        StructuralElementActivity::recordDuplicated($siteElement, $siteClone);

                        $propagatedTo[$siteClone->siteId] = true;
                        $savedSiteElements[$siteClone->siteId] = $siteClone;
                        if ($siteClone->isNewForSite) {
                            $mainClone->newSiteIds[] = $siteClone->siteId;
                        }
                    }

                    foreach ($supportedSites as $siteId => $siteInfo) {
                        if (! isset($propagatedTo[$siteId]) && $siteInfo['propagate']) {
                            $siteClone = $element->getIsDerivative() ? null : false;
                            if (! $this->elementWrites->propagate($mainClone, $supportedSites, $siteId, $siteClone)) {
                                throw $siteClone
                                    ? new InvalidElementException($siteClone,
                                        "Element $siteClone->id could not be propagated to site $siteId: ".implode(', ',
                                            $siteClone->getFirstErrors()))
                                    : new InvalidElementException($mainClone,
                                        "Element $mainClone->id could not be propagated to site $siteId.");
                            }
                            $propagatedTo[$siteId] = true;
                            $savedSiteElements[$siteId] = $siteClone;
                            $mainClone->newSiteIds[] = $siteId;

                            if ($siteClone instanceof ElementInterface) {
                                StructuralElementActivity::recordDuplicated($element, $siteClone);
                            }
                        }
                    }
                }

                $this->elementWrites->afterPropagate($mainClone, empty($newAttributes['id']), $savedSiteElements);

                DB::commit();
            } catch (Throwable $throwable) {
                DB::rollBack();
                throw $throwable;
            }

            $mainClone->duplicateOf = null;

            if ($asUnpublishedDraft && $element->isProvisionalDraft) {
                $this->elementDeletions->deleteElementById($element->id);
            }
        });

        return $mainClone;
    }

    /**
     * Returns the IDs of sites the current user can't edit, which the duplicate shouldn't be added to.
     *
     * A duplicate normally goes to every site its source is in, along with that site's content. In sites the user
     * can't edit, a new, independent copy only goes where a new element would propagate to from its own site. Drafts,
     * revisions, and updates to an existing element keep every site, and nested elements only go to sites their owner
     * has been saved to.
     *
     * @param  array<int, array{siteId: int, propagate: bool}>  $supportedSites
     * @return int[]
     */
    private function restrictedSiteIds(ElementInterface $mainClone, array $supportedSites): array
    {
        $user = currentUser();

        if (
            ! $user ||
            ! Sites::isMultiSite() ||
            $mainClone->getCanonicalId() !== null
        ) {
            return [];
        }

        $ownerId = $mainClone instanceof NestedElementInterface ? $mainClone->getPrimaryOwnerId() : null;
        $ownerSiteIds = null;
        $newElementSites = null;
        $restrictedSiteIds = [];

        foreach ($supportedSites as $siteId => $siteInfo) {
            if ($siteId === $mainClone->siteId || $user->can('editSite:'.Sites::getSiteById($siteId, true)?->uid)) {
                continue;
            }

            if ($ownerId !== null) {
                // Nested elements follow their owner, whose supported sites still include its source's sites at this point
                $ownerSiteIds ??= DB::table(Table::ELEMENTS_SITES)
                    ->where('elementId', $ownerId)
                    ->pluck('siteId')
                    ->mapWithKeys(fn ($siteId): array => [(int) $siteId => true])
                    ->all();

                if (! isset($ownerSiteIds[$siteId])) {
                    $restrictedSiteIds[] = $siteId;
                }

                continue;
            }

            if ($siteInfo['propagate']) {
                $newElement = clone $mainClone;
                $newElement->duplicateOf = null;
                $newElementSites ??= Arr::keyBy(ElementHelper::supportedSitesForElement($newElement), 'siteId');

                if ($newElementSites[$siteId]['propagate'] ?? false) {
                    continue;
                }
            }

            $restrictedSiteIds[] = $siteId;
        }

        return $restrictedSiteIds;
    }

    private function copyModifiedFields(ElementInterface $from, ElementInterface $to): void
    {
        $modifiedAttributes = [
            ...$from->getModifiedAttributes(),
            ...$from->getDirtyAttributes(),
        ];
        $modifiedFields = [
            ...$from->getModifiedFields(),
            ...$from->getDirtyFields(),
        ];

        if ($from->duplicateOf?->getIsDraft()) {
            $modifiedAttributes = [
                ...$modifiedAttributes,
                ...$from->duplicateOf->getModifiedAttributes(),
                ...$from->duplicateOf->getDirtyAttributes(),
            ];
            $modifiedFields = [
                ...$modifiedFields,
                ...$from->duplicateOf->getModifiedFields(),
                ...$from->duplicateOf->getDirtyFields(),
            ];
        }

        $modifiedAttributes = array_unique($modifiedAttributes);
        $modifiedFields = array_unique($modifiedFields);

        $userId = currentUser()?->getCraftUserId();

        if ($modifiedAttributes !== []) {
            $data = [];

            foreach ($modifiedAttributes as $attribute) {
                $data[] = [
                    'elementId' => $to->id,
                    'siteId' => $to->siteId,
                    'attribute' => $attribute,
                    'dateUpdated' => Query::prepareDateForDb($to->dateUpdated),
                    'propagated' => false,
                    'userId' => $userId,
                ];
            }

            DB::table(Table::CHANGEDATTRIBUTES)->insert($data);
        }

        if ($modifiedFields !== []) {
            $data = [];
            $fieldLayout = $to->getFieldLayout();

            foreach ($modifiedFields as $handle) {
                $field = $fieldLayout->getFieldByHandle($handle);
                if ($field) {
                    $data[] = [
                        'elementId' => $to->id,
                        'siteId' => $to->siteId,
                        'fieldId' => $field->id,
                        'layoutElementUid' => $field->layoutElement->uid,
                        'dateUpdated' => Query::prepareDateForDb($to->dateUpdated),
                        'propagated' => false,
                        'userId' => $userId,
                    ];
                }
            }

            DB::table(Table::CHANGEDFIELDS)->insert($data);
        }
    }
}
