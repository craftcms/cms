<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\ElementSearchController;
use craft\elements\conditions\entries\AuthorConditionRule;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Json;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Unit tests for ElementSearchController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class ElementSearchControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testReferenceElementIsAppliedForAuthorizedUser(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        $reference = $this->entry('Theories of life');

        // The template only selects an existing author when it's rendered against the reference entry.
        // Without the reference element it fails to render, and the author rule doesn't filter at all.
        $matching = $this->search($reference->id, '{{ object.title == "Theories of life" ? object.authorId : 999999 }}');
        self::assertNotEmpty($matching->data['elements']);

        $notMatching = $this->search($reference->id, '{{ object.title == "Theories of life" ? 999999 : object.authorId }}');
        self::assertSame([], $notMatching->data['elements']);
    }

    public function testReferenceElementMustBeViewable(): void
    {
        // A control panel user with no permissions to view the entry
        Craft::$app->getUser()->setIdentity(new User(['id' => 999999, 'admin' => false]));
        $reference = $this->entry('Theories of life');

        $this->expectException(ForbiddenHttpException::class);
        $this->expectExceptionMessage('User not authorized to view the reference element.');
        $this->search($reference->id, '{{ object.authorId }}');
    }

    public function testSearchWithoutReferenceElement(): void
    {
        Craft::$app->getUser()->setIdentity(new User(['id' => 999999, 'admin' => false]));

        $response = $this->search(null, '1', false);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUnsignedConditionTemplateIsRejected(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        $reference = $this->entry('Theories of life');

        // Templates posted with the request could reach other elements, e.g. via getNext()
        $this->expectException(BadRequestHttpException::class);
        $this->search($reference->id, '{{ object.getNext({id: [object.id, 1]}).id ?? 999999 }}', false);
    }

    public function testTamperedSignedConditionIsRejected(): void
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        $reference = $this->entry('Theories of life');

        $this->expectException(BadRequestHttpException::class);
        $this->search($reference->id, '{{ object.authorId }}', true, '{{ object.title }}');
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    private function entry(string $title): Entry
    {
        return Entry::find()->title($title)->status(null)->one();
    }

    private function search(?int $referenceElementId, string $elementIds, bool $signed = true, ?string $tamperedElementIds = null): Response
    {
        $condition = [
            'class' => EntryCondition::class,
            'conditionRules' => [
                [
                    'class' => AuthorConditionRule::class,
                    'operator' => 'in',
                    'elementIds' => $elementIds,
                ],
            ],
        ];

        if ($signed) {
            // As element select inputs post it
            $condition = Craft::$app->getSecurity()->hashData(Json::encode($condition));
            if ($tamperedElementIds !== null) {
                $condition = str_replace(Json::encode($elementIds), Json::encode($tamperedElementIds), $condition);
            }
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams(array_filter([
            'elementType' => Entry::class,
            'search' => '',
            'referenceElementId' => $referenceElementId,
            'condition' => $condition,
        ], fn ($value): bool => $value !== null));
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementSearchController('element-search', Craft::$app);
        $controller->enableCsrfValidation = false;
        return $controller->actionSearch();
    }
}
