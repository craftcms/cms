<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\EntriesController;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\test\TestCase;
use crafttests\fixtures\EntryWithFieldsFixture;

class EntriesControllerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryWithFieldsFixture::class]];
    }

    public static function responseFormats(): array
    {
        return [
            'JSON' => [true],
            'HTML' => [false],
        ];
    }

    #[DataProvider('responseFormats')]
    public function testDuplicateOnlyPersistsOnSuccessfulSave(bool $json): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        $source = Entry::find()->title('Theories of matrix')->one();
        $nestedIds = $source->getFieldValue('matrixFirst')->ids();
        self::assertCount(2, $nestedIds);
        $section = $source->getSection();
        $editor = new User(['username' => 'editor', 'email' => 'editor@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($editor));
        Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, [
            'editSite:' . $source->getSite()->uid,
            "viewEntries:$section->uid",
            "createEntries:$section->uid",
            "saveEntries:$section->uid",
        ]);
        Craft::$app->getUser()->setIdentity($editor);

        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', $json ? 'application/json' : 'text/html');
        $params = ['entryId' => $source->id, 'title' => 'Copy'];
        $controller = new EntriesController('entries', Craft::$app);
        $entries = fn(): array => Entry::find()->sectionId($section->id)->status(null)->orderBy('id')->ids();
        $before = $entries();

        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $request->setBodyParams($params + ['fields' => ['plainTextField' => '', 'matrixFirst' => '*']]);
            $response = $controller->actionSaveEntry(true);
            if ($json) {
                self::assertSame(400, $response->statusCode);
                self::assertNotEmpty($response->data['errors']['plainTextField']);
                $params['entryId'] = $response->data['entry']['id'];
                $response->clear();
            } else {
                self::assertNull($response);
                $failed = Craft::$app->getUrlManager()->getRouteParams()['entry'];
                self::assertTrue($failed->hasErrors('plainTextField'));
                self::assertSame('Copy', $failed->title);
                self::assertSame($nestedIds, array_column($failed->getFieldValue('matrixFirst')->all(), 'id'));
                $params['entryId'] = $failed->id;
            }
            self::assertSame($before, $entries());

            $request->setBodyParams($params + ['fields' => ['plainTextField' => 'Copy body']]);
            $response = $controller->actionSaveEntry(true);
            self::assertSame($json ? 200 : 302, $response->statusCode);
            $copyId = $json ? $response->data['id'] : Entry::find()->sectionId($section->id)->title('Copy')->one()->id;
            self::assertSame([...$before, $copyId], $entries());
            $copy = Entry::find()->id($copyId)->one();
            self::assertInstanceOf(Entry::class, $copy);
            self::assertSame('Copy', $copy->title);
            self::assertSame('Copy body', $copy->getFieldValue('plainTextField'));
            $original = Entry::find()->id($source->id)->one();
            self::assertInstanceOf(Entry::class, $original);
            self::assertSame($source->title, $original->title);
            self::assertSame($source->getFieldValue('plainTextField'), $original->getFieldValue('plainTextField'));
        } finally {
            Craft::$app->getUser()->logout(false);
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }
}
