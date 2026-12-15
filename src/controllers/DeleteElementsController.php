<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\controllers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Table;
use craft\elements\db\NestedElementQueryInterface;
use craft\elements\deletionblockers\DeletionBlockerInterface;
use craft\elements\ElementCollection;
use craft\helpers\App;
use craft\helpers\Component;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Queue;
use craft\queue\jobs\ReplaceRelations;
use craft\services\ElementSources;
use craft\web\Controller;
use Illuminate\Support\Collection;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * Delete Elements controller.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.10.0
 */
class DeleteElementsController extends Controller
{
    /**
     * @var class-string<ElementInterface>
     */
    protected string $elementType;
    protected ElementCollection $elements;
    protected bool $hardDelete;

    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();

        $this->elementType = $this->request->getRequiredParam('elementType');
        $this->hardDelete = App::normalizeBooleanValue($this->request->getParam('hardDelete')) ?? false;

        if (!Component::validateComponentClass($this->elementType, ElementInterface::class)) {
            throw new BadRequestHttpException("Invalid element type: $this->elementType");
        }

        $this->elements = $this->elements();

        return true;
    }

    private function elements(): ElementCollection
    {
        $elementIds = array_map(fn($id): int => (int)$id, $this->request->getRequiredParam('elementIds'));
        $siteId = $this->request->getParam('siteId');

        $query = $this->elementType::find()
            ->id($elementIds)
            ->siteId($siteId ?? '*')
            ->unique()
            ->status(null)
            ->drafts(null)
            ->savedDraftsOnly(false)
            ->trashed($this->hardDelete);

        $withDescendants = !$this->hardDelete && $this->request->getParam('withDescendants');
        if ($withDescendants) {
            $query
                ->with([
                    [
                        'descendants',
                        [
                            'orderBy' => ['structureelements.lft' => SORT_DESC],
                            'status' => null,
                        ],
                    ],
                ])
                ->orderBy(['structureelements.lft' => SORT_DESC]);
        }

        if ($query instanceof NestedElementQueryInterface) {
            $ownerId = $this->request->getParam('ownerId');
            $query->ownerId($ownerId);
        }

        $elements = [];
        $elementIds = [];
        $user = static::currentUser();
        $elementsService = Craft::$app->getElements();

        foreach ($query->all() as $element) {
            if (
                isset($elementIds[$element->id]) ||
                !$elementsService->canView($element, $user) ||
                !$elementsService->canDelete($element, $user) ||
                // A canonical nested element is part of its primary owner's content, which a draft can't authorize changing
                // (elements loaded under another owner only lose that ownership; see actionDelete())
                (
                    $element instanceof NestedElementInterface &&
                    $element->getPrimaryOwnerId() &&
                    $this->elementOwnedByPrimaryOwner($element) &&
                    $element->getIsCanonical() &&
                    !$element->getIsDraft() &&
                    !$elementsService->canSaveCanonical($element, $user)
                )
            ) {
                continue;
            }

            $elements[] = $element;
            $elementIds[$element->id] = true;

            if ($withDescendants) {
                foreach ($element->getDescendants()->all() as $descendant) {
                    if (
                        isset($elementIds[$descendant->id]) ||
                        !$elementsService->canView($descendant, $user) ||
                        !$elementsService->canDelete($descendant, $user)
                    ) {
                        continue;
                    }

                    $elements[] = $descendant;
                    $elementIds[$descendant->id] = true;
                }
            }
        }

        return ElementCollection::make($elements);
    }

    /**
     * Returns any issues that should block the posted elements from being deleted.
     */
    public function actionDeletionBlockers(): Response
    {
        $this->requirePostRequest();

        $elements = $this->elements;

        if (is_subclass_of($this->elementType, NestedElementInterface::class)) {
            // filter out elements that primarily belong to a different element,
            // as they won't actually be getting deleted
            /** @phpstan-ignore-next-line */
            $elements = $elements->filter(fn(NestedElementInterface $element): bool => $this->elementOwnedByPrimaryOwner($element));
        }

        $blockers = Collection::make($this->elementType::deletionBlockers($elements, $this->hardDelete))
            ->filter(fn(DeletionBlockerInterface $blocker): bool => $blocker->isActive())
            ->map(fn(DeletionBlockerInterface $blocker): array => [
                'summary' => $blocker->getSummary(),
                'details' => $blocker->getDetails(),
                'actions' => $blocker->getActions(),
            ])
            ->values()
            ->all();

        $elementPreview = Cp::elementPreviewHtml(
            elements: $this->elements->all(),
            showStatus: false,
        );

        return $this->asJson([
            'blockers' => $blockers,
            'elementPreview' => $elementPreview,
            'totalElements' => $elements->count(),
            'headHtml' => $this->view->getHeadHtml(),
            'bodyHtml' => $this->view->getBodyHtml(),
        ]);
    }

    /**
     * Deletes the posted elements.
     */
    public function actionDelete(): Response
    {
        $this->requirePostRequest();

        $deleteOwnership = [];
        $elementsService = Craft::$app->getElements();

        $elementsToDelete = 0;
        $failureCount = 0;

        // Delete descendants before their ancestors. Otherwise each descendant moves up a level
        // when its parent is deleted, and remembers the wrong parent for when it’s restored.
        foreach ($this->elements->sortByDesc('lft') as $element) {
            if (
                $element instanceof NestedElementInterface &&
                !$this->elementOwnedByPrimaryOwner($element)
            ) {
                $deleteOwnership[$element->getOwnerId()][] = $element->id;
                continue;
            }

            $elementsToDelete++;
            $success = $elementsService->deleteElement($element, $this->hardDelete);
            if (!$success) {
                $failureCount++;
            }
        }

        foreach ($deleteOwnership as $ownerId => $elementIds) {
            // we're assuming this succeeds
            Db::delete(Table::ELEMENTS_OWNERS, [
                'elementId' => $elementIds,
                'ownerId' => $ownerId,
            ]);
        }

        $showAsFailure = false;
        if ($failureCount !== 0 && $failureCount === $elementsToDelete) {
            $message = Craft::t('app', 'Couldn’t delete {type}.', [
                'type' => $elementsToDelete === 1 ? $this->elementType::lowerDisplayName() : $this->elementType::pluralLowerDisplayName(),
            ]);
            $showAsFailure = true;
        } else {
            $message = Craft::t('app', '{type} deleted.', [
                'type' => $elementsToDelete === 1 ? $this->elementType::displayName() : $this->elementType::pluralDisplayName(),
            ]);
        }

        return $this->asJson([
            'message' => $message,
            'showAsFailure' => $showAsFailure,
        ]);
    }

    private function elementOwnedByPrimaryOwner(NestedElementInterface $element): bool
    {
        $ownerId = $element->getOwnerId();
        return !$ownerId || $element->getPrimaryOwnerId() === $ownerId;
    }

    public function actionReplaceRelationsModal(): Response
    {
        $this->requireAcceptsJson();

        /** @var class-string<ElementInterface> $sourceElementType */
        $sourceElementType = $this->request->getRequiredParam('sourceElementType');
        $targetElementIds = $this->elements->ids();

        $query = $this->elementType::find();
        $supportsEditable = property_exists($query, 'editable');

        return $this->asCpModal()
            ->action('delete-elements/replace-relations')
            ->contentHtml(fn(): string =>
                Cp::elementSelectFieldHtml([
                    'label' => Craft::t('app', 'Choose a new {type}', [
                        'type' => $this->elementType::lowerDisplayName(),
                    ]),
                    'name' => 'newTargetId',
                    'elementType' => $this->elementType,
                    'context' => ElementSources::CONTEXT_RESTRICTED_MODAL,
                    'criteria' => array_filter([
                        'id' => $targetElementIds->map(fn(int $id): string => "not $id")->all(),
                        'editable' => $supportsEditable ?: null,
                    ]),
                    'single' => true,
                ]) .
                Html::hiddenInput('elementType', $this->elementType) .
                $targetElementIds->map(fn(int $id) => Html::hiddenInput('elementIds[]', (string)$id))->join('') .
                Html::hiddenInput('hardDelete', $this->hardDelete ? '1' : '0') .
                Html::hiddenInput('sourceElementType', $sourceElementType)
            )
            ->submitButtonLabel(Craft::t('app', 'Replace'));
    }

    public function actionReplaceRelations(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        /** @var class-string<ElementInterface> $sourceElementType */
        $sourceElementType = $this->request->getRequiredBodyParam('sourceElementType');
        $newTargetId = $this->request->getBodyParam('newTargetId');

        if (!$newTargetId) {
            return $this->asFailure(Craft::t('app', 'No new {type} selected.', [
                'type' => $this->elementType::lowerDisplayName(),
            ]));
        }

        $oldTargetIds = $this->elements->ids()->all();
        $sourceIds = $sourceElementType::find()
            ->siteId('*')
            ->unique()
            ->relatedTo(['targetElement' => $oldTargetIds])
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->revisions(null)
            ->ids();

        Queue::push(new ReplaceRelations([
            'sourceElementType' => $sourceElementType,
            'targetElementType' => $this->elementType,
            'sourceIds' => $sourceIds,
            'oldTargetIds' => $oldTargetIds,
            'newTargetId' => $newTargetId,
        ]));

        return $this->asSuccess(Craft::t('app', '{numRelations, plural, =1{Relation} other{Relations}} queued to be replaced.', [
            'numRelations' => count($sourceIds),
        ]));
    }
}
