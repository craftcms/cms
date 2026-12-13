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
use craft\fields\Matrix;
use craft\test\TestCase;
use crafttests\fixtures\EntryWithFieldsFixture;

class EntriesControllerTest extends TestCase
{
    private Entry $source;
    private ?string $originalRequestMethod = null;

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

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->edition = CmsEdition::Pro;
        $this->source = Entry::find()->title('Theories of matrix')->one();
        $section = $this->source->getSection();
        $editor = new User(['username' => 'editor', 'email' => 'editor@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($editor));
        Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, [
            'editSite:' . $this->source->getSite()->uid,
            "viewEntries:$section->uid",
            "createEntries:$section->uid",
            "saveEntries:$section->uid",
        ]);
        Craft::$app->getUser()->setIdentity($editor);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->getHeaders()->set('Accept', 'text/html');
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->logout(false);
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    public function testFailedDuplicatePreservesProvisionalDraftAndSharedEntries(): void
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->source, Craft::$app->getUser()->getId(), provisional: true);
        $nestedIds = $this->source->getFieldValue('matrixFirst')->ids();
        Craft::$app->getRequest()->setBodyParams([
            'entryId' => $this->source->id,
            'provisional' => true,
            'fields' => [
                'plainTextField' => '',
                'matrixFirst' => ['entries' => [$nestedIds[0] => ['fields' => ['firstSubfield' => 'Changed']]]],
            ],
        ]);
        self::assertNull((new EntriesController('entries', Craft::$app))->actionSaveEntry(true));
        $failed = Craft::$app->getUrlManager()->getRouteParams()['entry'];
        self::assertSame($draft->draftId, $failed->draftId);
        self::assertTrue($failed->isProvisionalDraft);
        self::assertSame($this->source->id, $failed->getCanonicalId());
        self::assertSame($nestedIds, Entry::find()->owner($draft)->drafts(null)->status(null)->ids());
        self::assertSame('Changed', $failed->getFieldValue('matrixFirst')->one()->getFieldValue('firstSubfield'));
    }

    public function testFailedDuplicateShowsInlineMatrixErrors(): void
    {
        $this->source->getFieldValue('matrixFirst')->one()->getFieldLayout()->getCustomFieldElements()[0]->required = true;
        Craft::$app->getRequest()->setBodyParams([
            'entryId' => $this->source->id,
            'fields' => [
                'matrixFirst' => ['new1' => ['type' => 'matrixLayout1', 'fields' => ['firstSubfield' => '']]],
            ],
        ]);
        self::assertNull((new EntriesController('entries', Craft::$app))->actionSaveEntry(true));
        $failed = Craft::$app->getUrlManager()->getRouteParams()['entry'];
        self::assertTrue($failed->hasErrors('matrixFirst.*'));
        self::assertTrue($failed->getFieldValue('matrixFirst')->one()->hasErrors('firstSubfield'));
    }

    public function testFailedDuplicateReturnsMatrixErrorsForOriginalUids(): void
    {
        $matrix = $this->source->getFieldLayout()->getFieldByHandle('matrixFirst');
        self::assertInstanceOf(Matrix::class, $matrix);
        $matrix->viewMode = Matrix::VIEW_MODE_BLOCKS;
        $blocks = $this->source->getFieldValue('matrixFirst')->all();
        $blocks[0]->getFieldLayout()->getFieldByHandle('firstSubfield')->charLimit = 3;
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams([
            'entryId' => $this->source->id,
            'fields' => ['matrixFirst' => '*', 'plainTextField' => ''],
        ]);
        $response = (new EntriesController('entries', Craft::$app))->actionSaveEntry(true);
        self::assertSame(400, $response->statusCode);
        self::assertEqualsCanonicalizing([
            "matrixFirst[{$blocks[0]->uid}].firstSubfield",
            "matrixFirst[{$blocks[1]->uid}].firstSubfield",
            'plainTextField',
        ], array_keys($response->data['errors']));
    }

    #[DataProvider('responseFormats')]
    public function testDuplicateOnlyPersistsOnSuccessfulSave(bool $json): void
    {
        $source = $this->source;
        $nestedIds = $source->getFieldValue('matrixFirst')->ids();
        self::assertCount(2, $nestedIds);
        $section = $source->getSection();
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', $json ? 'application/json' : 'text/html');
        $params = ['entryId' => $source->id, 'title' => 'Copy'];
        $controller = new EntriesController('entries', Craft::$app);
        $entries = fn(): array => Entry::find()->sectionId($section->id)->status(null)->orderBy('id')->ids();
        $before = $entries();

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
    }
}
