<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementManagerProviderInterface;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\helpers\Db;
use craft\web\Controller;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Nested elements controller.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
class NestedElementsController extends Controller
{
    private ElementInterface $owner;
    private string $attribute;
    private ElementQueryInterface|ElementCollection $nestedElements;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();

        // Get the owner element
        /** @var class-string<ElementInterface> $ownerElementType */
        $ownerElementType = $this->request->getRequiredBodyParam('ownerElementType');
        $ownerId = $this->request->getRequiredBodyParam('ownerId');
        $ownerSiteId = $this->request->getRequiredBodyParam('ownerSiteId');
        $owner = Craft::$app->getElements()->getElementById($ownerId, $ownerElementType, $ownerSiteId);

        if (!$owner) {
            throw new BadRequestHttpException('Invalid owner params');
        }

        $this->owner = $owner;
        $this->attribute = $this->request->getRequiredBodyParam('attribute');

        if ($owner instanceof NestedElementManagerProviderInterface && !str_starts_with($this->attribute, 'field:')) {
            $manager = $owner->getNestedElementManager($this->attribute);
            if (!$manager) {
                throw new BadRequestHttpException('Invalid attribute param');
            }
            $this->nestedElements = $manager->getValue($owner, true);
        } else {
            $this->nestedElements = $owner->{$this->attribute};
        }

        return true;
    }

    /**
     * Moves the given elements to a new starting offset
     */
    public function actionReorder(): Response
    {
        // Make sure they're authorized to reorder elements
        $session = Craft::$app->getSession();
        if (
            !$session->checkAuthorization(sprintf('reorderNestedElements::%s::%s', $this->owner->id, $this->attribute)) &&
            (
                $this->owner->id === $this->owner->getCanonicalId() ||
                !$session->checkAuthorization(sprintf('reorderNestedElements::%s::%s', $this->owner->getCanonicalId(), $this->attribute))
            )
        ) {
            throw new ForbiddenHttpException('User is not authorized to perform this action');
        }

        $ids = array_map(fn ($id): int => (int)$id, $this->request->getRequiredBodyParam('elementIds'));
        $offset = $this->request->getRequiredBodyParam('offset');

        Craft::$app->getElements()->reorderNestedElements($this->owner, $this->nestedElements, $ids, $offset);

        return $this->asSuccess(Craft::t('app', 'New {total, plural, =1{position} other{positions}} saved.', [
            'total' => count($ids),
        ]));
    }

    /**
     * Deletes a given element.
     */
    public function actionDelete(): Response
    {
        $elementId = (int)$this->request->getRequiredBodyParam('elementId');

        if ($this->nestedElements instanceof ElementQueryInterface) {
            $element = $this->nestedElements
                ->id($elementId)
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->one();
        } else {
            $element = $this->nestedElements->first(
                fn (ElementInterface $element): bool => (
                    $element->id === $elementId ||
                    $element->getCanonicalId() === $elementId
                )
            );
        }

        if (!$element) {
            throw new BadRequestHttpException('Invalid elementId param');
        }

        $elementsService = Craft::$app->getElements();

        if (!$elementsService->canDelete($element)) {
            throw new ForbiddenHttpException('User not authorized to delete this element.');
        }

        // If the element primarily belongs to a different element, just delete the ownership
        if ($element->getPrimaryOwnerId() !== $this->owner->id) {
            Db::delete(Table::ELEMENTS_OWNERS, [
                'elementId' => $element->id,
                'ownerId' => $this->owner->id,
            ]);
            $success = true;
        } else {
            // A canonical nested element is part of its primary owner's content, which a draft can't authorize changing
            if (
                $element->getIsCanonical() &&
                !$element->getIsDraft() &&
                !$elementsService->canSaveCanonical($element)
            ) {
                throw new ForbiddenHttpException('User not authorized to delete this element.');
            }

            $success = $elementsService->deleteElement($element);
        }

        if (!$success) {
            return $this->asFailure(Craft::t('app', 'Couldn’t delete {type}.', [
                'type' => $element::lowerDisplayName(),
            ]));
        }

        return $this->asSuccess(Craft::t('app', '{type} deleted.', [
            'type' => $element::displayName(),
        ]));
    }
}
