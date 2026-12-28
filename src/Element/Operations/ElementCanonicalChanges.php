<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Operations;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\BulkOp\BulkOps;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementLocks;
use CraftCms\Cms\Element\Events\CanonicalChangesMerged;
use CraftCms\Cms\Element\Events\CanonicalChangesMerging;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Query;
use Exception;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

use function CraftCms\Cms\currentUser;

/**
 * @internal
 *
 * @since 6.0.0
 */
readonly class ElementCanonicalChanges
{
    public function __construct(
        private BulkOps $bulkOps,
        private ElementWrites $elementWrites,
        private ElementDuplicates $elementDuplicates,
    ) {}

    public function mergeCanonicalChanges(ElementInterface $element): void
    {
        if ($element->getIsCanonical()) {
            throw new InvalidArgumentException('Only a derivative element can be passed to '.__METHOD__);
        }

        if (! $element::trackChanges()) {
            throw new InvalidArgumentException($element::class.' elements don’t track their changes');
        }

        $supportedSites = Arr::keyBy(ElementHelper::supportedSitesForElement($element), 'siteId');
        if (! isset($supportedSites[$element->siteId])) {
            throw new Exception('Attempting to merge source changes for a draft in an unsupported site.');
        }

        event(new CanonicalChangesMerging($element));

        try {
            // Keep the canonical element from changing between reading its values and stamping dateLastMerged
            app(ElementLocks::class)->withLock($element->getCanonicalId(), fn (): mixed => $this->bulkOps->ensure(function () use ($element, $supportedSites): void {
                // The canonical element may have been saved since the draft loaded it
                if ($element instanceof Element) {
                    $element->forgetCanonicalState();
                }

                DB::transaction(function () use ($element, $supportedSites): void {
                    $otherSiteIds = array_keys(Arr::except($supportedSites, $element->siteId));
                    if ($otherSiteIds !== []) {
                        $siteElements = $element->getLocalizedQuery()
                            ->siteId($otherSiteIds)
                            ->status(null)
                            ->all();
                    } else {
                        $siteElements = [];
                    }

                    foreach ($siteElements as $siteElement) {
                        $siteElement->mergeCanonicalChanges();
                        $siteElement->mergingCanonicalChanges = true;
                        $this->elementWrites->save(
                            element: $siteElement,
                            runValidation: false,
                            propagate: false,
                            supportedSites: $supportedSites,
                        );
                    }

                    $element->mergeCanonicalChanges();
                    $duplicateOf = $element->duplicateOf;
                    $element->duplicateOf = null;
                    $element->dateLastMerged = now();
                    $element->mergingCanonicalChanges = true;
                    $this->elementWrites->save(
                        element: $element,
                        runValidation: false,
                        propagate: false,
                        supportedSites: $supportedSites,
                    );
                    $element->duplicateOf = $duplicateOf;

                    $this->elementWrites->afterPropagate($element, false, [...$siteElements, $element]);
                });
            }), waitSeconds: 5);
        } finally {
            $element->mergingCanonicalChanges = false;
        }

        event(new CanonicalChangesMerged($element));
    }

    /**
     * @param  array<string, mixed>  $newAttributes
     */
    public function updateCanonicalElement(ElementInterface $element, array $newAttributes = []): ElementInterface
    {
        if ($element->getIsCanonical()) {
            throw new InvalidArgumentException('Element was already canonical');
        }

        $canonical = $element->getCanonical();

        // Only `entries/move-to-section` can change an entry’s section, and it moves the entry’s drafts and revisions too
        if ($canonical instanceof Entry && $element instanceof Entry && $element->sectionId !== $canonical->sectionId) {
            throw new InvalidArgumentException('Entry drafts and revisions can’t change the entry’s section.');
        }

        if (method_exists($element, 'isEntryTypeCompatible') && ! $element->isEntryTypeCompatible()) {
            throw new InvalidArgumentException('Entry Type is no longer allowed in this section.');
        }

        $changedAttributes = DB::table(Table::CHANGEDATTRIBUTES)
            ->select(['siteId', 'attribute', 'propagated', 'userId'])
            ->where('elementId', $element->id)
            ->get();

        if ($element instanceof Entry && $element->sectionId && $canonical instanceof Entry) {
            $authorIds = $element->getAuthorIds();
            $authorChanges = $changedAttributes->where('attribute', 'authorIds')->pluck('siteId');
            $allowEmpty = $element->getIsDraft()
                ? $authorChanges->isNotEmpty()
                : $element->getSection()->minAuthors === 0;
            if ($authorIds === [] && ! $allowEmpty) {
                $newAttributes['authorIds'] ??= $canonical->getAuthorIds();
            } elseif ($element->getIsRevision() && $authorIds !== $canonical->getAuthorIds()) {
                $siteIds = array_column(ElementHelper::supportedSitesForElement($canonical), 'siteId');
                foreach (array_diff($siteIds, $authorChanges->all()) as $siteId) {
                    $changedAttributes->push((object) [
                        'siteId' => $siteId,
                        'attribute' => 'authorIds',
                        'propagated' => $siteId !== $element->siteId,
                        'userId' => $newAttributes['revisionCreatorId'] ?? currentUser()?->getCraftUserId(),
                    ]);
                }
            }
        }

        $changedFields = DB::table(Table::CHANGEDFIELDS)
            ->select(['siteId', 'fieldId', 'layoutElementUid', 'propagated', 'userId'])
            ->where('elementId', $element->id)
            ->get();

        $newAttributes += [
            'id' => $canonical->id,
            'uid' => $canonical->uid,
            'canonicalId' => $canonical->getCanonicalId(),
            'root' => $canonical->root,
            'lft' => $canonical->lft,
            'rgt' => $canonical->rgt,
            'level' => $canonical->level,
            'dateCreated' => $canonical->dateCreated,
            'dateDeleted' => null,
            'draftId' => null,
            'revisionId' => null,
            'isProvisionalDraft' => false,
            'updatingFromDerivative' => true,
            'dirtyAttributes' => [],
            'dirtyFields' => [],
        ];

        if ($canonical instanceof Entry) {
            $newAttributes['oldStatus'] = $canonical->oldStatus;
        }

        foreach ($changedAttributes as $attribute) {
            $newAttributes['siteAttributes'][$attribute->siteId]['dirtyAttributes'][] = $attribute->attribute;
        }

        foreach ($changedFields as $changedField) {
            $layoutElement = $element->getFieldLayout()?->getElementByUid($changedField->layoutElementUid);
            if ($layoutElement instanceof CustomField) {
                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }
                $newAttributes['siteAttributes'][$changedField->siteId]['dirtyFields'][] = $field->handle;
            }
        }

        if ($element->getIsRevision()) {
            $newAttributes['dirtyFields'] = array_map(
                fn (FieldInterface $field): ?string => $field->handle,
                $element->getFieldLayout()?->getCustomFields() ?? [],
            );
        }

        $updatedCanonical = $this->elementDuplicates->duplicateElement($element, $newAttributes);

        $saveAttribute = static function (object $attribute) use ($canonical, $updatedCanonical): void {
            DB::table(Table::CHANGEDATTRIBUTES)
                ->upsert([
                    'elementId' => $canonical->id,
                    'siteId' => $attribute->siteId,
                    'attribute' => $attribute->attribute,
                    'dateUpdated' => Query::prepareDateForDb($updatedCanonical->dateUpdated),
                    'propagated' => $attribute->propagated,
                    'userId' => $attribute->userId,
                ], ['elementId', 'siteId', 'attribute']);
        };

        if ($element instanceof Entry && $element->getIsRevision()) {
            $changedAttributes->where('attribute', 'authorIds')->each($saveAttribute);
            $changedAttributes = $changedAttributes->where('attribute', '!=', 'authorIds');
        }

        // Written after the transaction commits, so the upserts don't hold locks during the save, and are skipped if it
        // rolls back.
        DB::afterCommit(function () use (
            $canonical,
            $updatedCanonical,
            $saveAttribute,
            $changedAttributes,
            $changedFields
        ): void {
            $changedAttributes->each($saveAttribute);

            foreach ($changedFields as $field) {
                DB::table(Table::CHANGEDFIELDS)
                    ->upsert([
                        'elementId' => $canonical->id,
                        'siteId' => $field->siteId,
                        'fieldId' => $field->fieldId,
                        'layoutElementUid' => $field->layoutElementUid,
                        'dateUpdated' => Query::prepareDateForDb($updatedCanonical->dateUpdated),
                        'propagated' => $field->propagated,
                        'userId' => $field->userId,
                    ], ['elementId', 'siteId', 'fieldId', 'layoutElementUid']);
            }
        });

        return $updatedCanonical;
    }
}
