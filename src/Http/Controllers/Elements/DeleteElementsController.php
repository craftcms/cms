<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements;

use CraftCms\Cms\Cp\Html\PreviewHtml;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\DeletionBlocker\BlockerRegistry;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Jobs\ReplaceReferences;
use CraftCms\Cms\Element\Jobs\ReplaceRelations;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use CraftCms\Cms\Field\FieldReferences;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpModalResponse;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Ui;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class DeleteElementsController
{
    use RespondsWithFlash;

    /** @var class-string<ElementInterface> */
    protected string $elementType;

    protected bool $hardDelete;

    /** @var ElementCollection<array-key, ElementInterface> */
    protected ElementCollection $elements;

    public function __construct(
        protected ElementRequest $request,
    ) {
        $this->elementType = $this->request->elementType();
        $this->hardDelete = $this->request->boolean('hardDelete');
        $this->elements = $this->elements();
    }

    public function deletionBlockers(PreviewHtml $previewHtml, BlockerRegistry $blockerRegistry): JsonResponse
    {
        $elements = $this->elements->when(
            // filter out elements that primarily belong to a different element,
            // as they won't actually be getting deleted
            is_subclass_of($this->elementType, NestedElementInterface::class),
            /** @phpstan-ignore-next-line */
            fn (ElementCollection $elements) => $elements->filter(fn (NestedElementInterface $element): bool => $this->elementOwnedByPrimaryOwner($element)),
        );

        $blockers = $blockerRegistry->blockerData(
            $this->elementType::deletionBlockers($elements, $this->hardDelete),
        );

        $elementPreview = $previewHtml->elementPreviewHtml(
            elements: $this->elements->all(),
            showStatus: false,
        );

        return new JsonResponse([
            'blockers' => $blockers,
            'elementPreview' => $elementPreview,
            'totalElements' => $elements->count(),
            'headHtml' => HtmlStack::headHtml(),
            'bodyHtml' => HtmlStack::bodyHtml(),
        ]);
    }

    public function destroy(Elements $elementsService): JsonResponse
    {
        $deleteOwnership = [];
        $elementsToDelete = 0;
        $failureCount = 0;

        // Delete descendants before their ancestors. Otherwise each descendant moves up a level
        // when its parent is deleted, and remembers the wrong parent for when it’s restored.
        foreach ($this->elements->sortByDesc('lft') as $element) {
            if (
                $element instanceof NestedElementInterface &&
                ! $this->elementOwnedByPrimaryOwner($element)
            ) {
                $deleteOwnership[$element->getOwnerId()][] = $element->id;

                continue;
            }

            $elementsToDelete++;
            if (! $elementsService->deleteElement($element, $this->hardDelete)) {
                $failureCount++;
            }
        }

        foreach ($deleteOwnership as $ownerId => $elementIds) {
            DB::table(Table::ELEMENTS_OWNERS)
                ->whereIn('elementId', $elementIds)
                ->where('ownerId', $ownerId)
                ->delete();
        }

        $showAsFailure = $failureCount !== 0 && $failureCount === $elementsToDelete;

        if ($showAsFailure) {
            $message = t('Couldn’t delete {type}.', [
                'type' => $elementsToDelete === 1 ? $this->elementType::lowerDisplayName() : $this->elementType::pluralLowerDisplayName(),
            ]);
        } else {
            $message = t('{type} deleted.', [
                'type' => $elementsToDelete === 1 ? $this->elementType::displayName() : $this->elementType::pluralDisplayName(),
            ]);
        }

        return new JsonResponse([
            'message' => $message,
            'showAsFailure' => $showAsFailure,
        ]);
    }

    public function replaceRelationsModal(): CpModalResponse
    {
        $this->request->validate([
            'sourceElementType' => ['required', 'string', new ElementTypeRule],
        ]);

        /** @var class-string<ElementInterface> $sourceElementType */
        $sourceElementType = $this->request->input('sourceElementType');
        $targetElementIds = $this->elements->ids();
        $supportsEditable = method_exists($this->elementType::find(), 'editable');

        return new CpModalResponse()
            ->action('delete-elements/replace-relations')
            ->ui(Ui::make([
                Field::make(t('Choose a new {type}', [
                    'type' => $this->elementType::lowerDisplayName(),
                ]), ElementSelect::make('newTargetId')
                    ->elementType($this->elementType)
                    ->context(ElementSources::CONTEXT_RESTRICTED_MODAL)
                    ->criteria(array_filter([
                        'id' => ['not', ...$targetElementIds->all()],
                        'editable' => $supportsEditable ? true : null,
                    ]))
                    ->single()),
                HiddenField::make('elementType'),
                ...$targetElementIds->keys()->map(fn (int $index): HiddenField => HiddenField::make(['elementIds', (string) $index]))->all(),
                HiddenField::make('hardDelete'),
                HiddenField::make('sourceElementType'),
            ]), [
                'elementType' => $this->elementType,
                'elementIds' => $targetElementIds->all(),
                'hardDelete' => $this->hardDelete ? '1' : '0',
                'sourceElementType' => $sourceElementType,
            ])
            ->submitButtonLabel(t('Replace'));
    }

    public function replaceRelations(): Response
    {
        $this->request->validate([
            'sourceElementType' => ['required', 'string', new ElementTypeRule],
            'newTargetId' => ['required', 'integer'],
        ]);

        /** @var class-string<ElementInterface> $sourceElementType */
        $sourceElementType = $this->request->input('sourceElementType');
        $newTargetId = $this->request->integer('newTargetId');

        if (! $newTargetId) {
            return $this->asFailure(t('No new {type} selected.', [
                'type' => $this->elementType::lowerDisplayName(),
            ]));
        }

        $job = ReplaceRelations::create($sourceElementType, $this->elementType, $this->elements->ids()->all(), $newTargetId);
        dispatch($job);

        return $this->asSuccess(t('{numRelations, plural, =1{Relation} other{Relations}} queued to be replaced.', [
            'numRelations' => count($job->sourceIds),
        ]));
    }

    public function replaceReferencesModal(): CpModalResponse
    {
        $targetElementIds = $this->elements->ids();
        $supportsEditable = method_exists($this->elementType::find(), 'editable');

        return new CpModalResponse()
            ->action('delete-elements/replace-references')
            ->ui(Ui::make([
                Field::make(t('Choose a new {type}', [
                    'type' => $this->elementType::lowerDisplayName(),
                ]), ElementSelect::make('newTargetId')
                    ->elementType($this->elementType)
                    ->context(ElementSources::CONTEXT_RESTRICTED_MODAL)
                    ->criteria(array_filter([
                        'id' => ['not', ...$targetElementIds->all()],
                        'editable' => $supportsEditable ? true : null,
                    ]))
                    ->single()),
                HiddenField::make('elementType'),
                ...$targetElementIds->keys()->map(fn (int $index): HiddenField => HiddenField::make(['elementIds', (string) $index]))->all(),
                HiddenField::make('hardDelete'),
            ]), [
                'elementType' => $this->elementType,
                'elementIds' => $targetElementIds->all(),
                'hardDelete' => $this->hardDelete ? '1' : '0',
            ])
            ->submitButtonLabel(t('Replace'));
    }

    public function replaceReferences(FieldReferences $fieldReferences): Response
    {
        $this->request->validate([
            'newTargetId' => ['required', 'integer'],
        ]);

        $newTargetId = $this->request->integer('newTargetId');

        if (! $newTargetId) {
            return $this->asFailure(t('No new {type} selected.', [
                'type' => $this->elementType::lowerDisplayName(),
            ]));
        }

        $newTarget = $this->elementType::find()
            ->id($newTargetId)
            ->siteId('*')
            ->unique()
            ->drafts(false)
            ->revisions(false)
            ->trashed(false)
            ->status(null)
            ->one();

        if (! $newTarget) {
            return $this->asFailure(t('The selected {type} could not be found.', [
                'type' => $this->elementType::lowerDisplayName(),
            ]));
        }

        $oldTargetIds = $this->elements->ids()->all();
        $refCount = $fieldReferences->referenceCountForTargets($oldTargetIds);

        foreach ($fieldReferences->replacementGroupsForTargets($oldTargetIds) as $sourceElementType => $typeRefs) {
            foreach ($typeRefs as $sourceSiteId => $siteRefs) {
                $refs = [];

                foreach ($siteRefs as $ref) {
                    $refs[] = [
                        'fieldInstanceUid' => $ref->fieldInstanceUid,
                        'sourceId' => (int) $ref->sourceId,
                    ];
                }

                dispatch(new ReplaceReferences(
                    sourceElementType: $sourceElementType,
                    targetElementType: $this->elementType,
                    sourceSiteId: $sourceSiteId === '*' ? null : (int) $sourceSiteId,
                    refs: $refs,
                    oldTargetIds: $oldTargetIds,
                    newTargetId: $newTargetId,
                ));
            }
        }

        return $this->asSuccess(t('{numReferences, plural, =1{Reference} other{References}} queued to be replaced.', [
            'numReferences' => $refCount,
        ]));
    }

    /** @return ElementCollection<array-key, ElementInterface> */
    private function elements(): ElementCollection
    {
        $this->request->validate([
            'elementIds' => ['required', 'array'],
            'elementIds.*' => ['integer'],
            'siteId' => ['nullable'],
        ]);

        $elementIds = array_map(fn ($id): int => (int) $id, $this->request->array('elementIds'));
        $siteId = $this->request->input('siteId');

        $query = $this->elementType::find()
            ->id($elementIds)
            ->siteId($siteId ?? '*')
            ->unique()
            ->status(null)
            // Elements in the trash can only be deleted permanently
            ->trashed($this->hardDelete ? null : false)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->savedDraftsOnly(false);

        $withDescendants = ! $this->hardDelete && $this->request->boolean('withDescendants');

        if ($withDescendants) {
            $query
                ->with([
                    [
                        'descendants',
                        [
                            'orderBy' => [Table::STRUCTUREELEMENTS.'.lft' => SORT_DESC],
                            'status' => null,
                            'withStructure' => true,
                        ],
                    ],
                ])
                ->withStructure()
                ->orderByDesc(Table::STRUCTUREELEMENTS.'.lft');
        }

        if ($query instanceof NestedElementQueryInterface) {
            $ownerId = $this->request->input('ownerId');
            $query->ownerId($ownerId);
        }

        $elements = [];
        $elementIds = [];

        // Archived elements are only returned by a query for them alone, and an
        // index source can list them
        foreach ([...$query->all(), ...(clone $query)->archived()->all()] as $element) {
            if (! $element instanceof ElementInterface) {
                continue;
            }

            if ($element->isProvisionalDraft) {
                $element = $element->getCanonical(true);
            }

            if (isset($elementIds[$element->id])) {
                continue;
            }

            if (! Gate::check('view', $element)) {
                continue;
            }

            if (! Gate::check('delete', $element)) {
                continue;
            }

            // A canonical nested element is part of its primary owner's content, which a draft can't authorize changing
            // (elements loaded under another owner only lose that ownership; see destroy())
            if (
                $element instanceof NestedElementInterface &&
                $element->getPrimaryOwnerId() &&
                $this->elementOwnedByPrimaryOwner($element) &&
                $element->getIsCanonical() &&
                ! $element->getIsDraft() &&
                ! Gate::check('saveCanonical', $element)
            ) {
                continue;
            }

            $elements[] = $element;
            $elementIds[$element->id] = true;

            if ($withDescendants) {
                foreach ($element->getDescendants()->all() as $descendant) {
                    if (! $descendant instanceof ElementInterface) {
                        continue;
                    }

                    if (isset($elementIds[$descendant->id])) {
                        continue;
                    }

                    if (! Gate::check('view', $descendant)) {
                        continue;
                    }

                    if (! Gate::check('delete', $descendant)) {
                        continue;
                    }

                    $elements[] = $descendant;
                    $elementIds[$descendant->id] = true;
                }
            }
        }

        return ElementCollection::make($elements);
    }

    private function elementOwnedByPrimaryOwner(NestedElementInterface $element): bool
    {
        $ownerId = $element->getOwnerId();

        return ! $ownerId || $element->getPrimaryOwnerId() === $ownerId;
    }
}
