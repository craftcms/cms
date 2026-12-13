<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\EntriesController;
use craft\elements\Entry;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;

class EntriesControllerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testDuplicateOnlyPersistsOnSuccessfulSave(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        $source = Entry::find()->title('Theories of life')->one();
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
        $request->getHeaders()->set('Accept', 'application/json');
        $params = ['entryId' => $source->id, 'title' => 'Copy'];
        $controller = new EntriesController('entries', Craft::$app);
        $entries = fn(): array => Entry::find()->sectionId($section->id)->status(null)->orderBy('id')->ids();
        $before = $entries();

        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $request->setBodyParams($params + ['fields' => ['plainTextField' => '']]);
            $response = $controller->actionSaveEntry(true);
            self::assertSame(400, $response->statusCode);
            self::assertNotEmpty($response->data['errors']['plainTextField']);
            self::assertSame($before, $entries());

            $response->clear();
            $request->setBodyParams($params + ['fields' => ['plainTextField' => 'Copy body']]);
            $response = $controller->actionSaveEntry(true);
            self::assertSame(200, $response->statusCode);
            $copyId = $response->data['id'];
            self::assertSame([...$before, $copyId], $entries());
            $copy = Entry::find()->id($copyId)->one();
            self::assertInstanceOf(Entry::class, $copy);
            self::assertSame('Copy', $copy->title);
            self::assertSame('Copy body', $copy->getFieldValue('plainTextField'));
            $original = Entry::find()->id($source->id)->one();
            self::assertInstanceOf(Entry::class, $original);
            self::assertSame('Theories of life', $original->title);
            self::assertSame('foo', $original->getFieldValue('plainTextField'));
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
