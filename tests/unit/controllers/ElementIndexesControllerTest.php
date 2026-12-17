<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\ElementIndexesController;
use craft\elements\Entry;
use craft\elements\User;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * Unit tests for ElementIndexesController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.5
 */
class ElementIndexesControllerTest extends TestCase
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

    public function testSaveElements(): void
    {
        $entry = $this->entry('Theories of life');

        $response = $this->saveElements([
            "element-$entry->id" => ['title' => 'Changed'],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('Changed', $this->entry('Changed')->title);
    }

    #[DataProvider('forgedIdDataProvider')]
    public function testSaveElementsWithForgedId(string $attribute): void
    {
        $entry = $this->entry('Theories of life');
        $target = $this->entry('With URL 1');
        $value = $attribute === 'uid' ? $target->uid : $target->id;

        try {
            $this->saveElements([
                "element-$entry->id" => [
                    $attribute => $value,
                    'title' => 'Changed',
                ],
            ]);
            self::fail('Posting an element ID wasn’t rejected.');
        } catch (BadRequestHttpException $e) {
            self::assertSame('Changing an element’s ID is not allowed.', $e->getMessage());
        }

        // Neither entry was changed
        self::assertInstanceOf(Entry::class, $this->entry('Theories of life'));
        self::assertInstanceOf(Entry::class, $this->entry('With URL 1'));
        self::assertNull($this->entry('Changed'));
    }

    public static function forgedIdDataProvider(): array
    {
        return [
            'id' => ['id'],
            'uid' => ['uid'],
            'canonicalId' => ['canonicalId'],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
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

    private function entry(string $title): ?Entry
    {
        return Entry::find()->title($title)->status(null)->one();
    }

    private function saveElements(array $data): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams([
            'elementType' => Entry::class,
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            'namespace' => 'ns',
            'ns' => $data,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new ElementIndexesController('element-indexes', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save-elements')));
        return $controller->actionSaveElements();
    }
}
