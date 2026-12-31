<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\controllers\AssetsController;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Assets as AssetsField;
use craft\models\VolumeFolder;
use craft\services\Assets;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\SectionsFixture;
use UnitTester;
use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Unit tests for AssetsController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.11.6
 */
class AssetsControllerTest extends TestCase
{
    protected UnitTester $tester;

    private ?string $originalRequestMethod = null;

    public function _fixtures(): array
    {
        return [
            'assets' => [
                'class' => AssetFixture::class,
            ],
            'sections' => [
                'class' => SectionsFixture::class,
            ],
        ];
    }

    public function testMoveAssetRejectsInvalidAssetId(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->moveAsset(['assetId' => 'x']);
    }

    public function testMoveInfoRejectsInvalidFolderId(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams(['folderIds' => ['x']]);
        try {
            $this->expectException(BadRequestHttpException::class);
            (new AssetsController('assets', Craft::$app))->actionMoveInfo();
        } finally {
            $request->setIsCpRequest(null);
        }
    }

    public function testEditImageRejectsZeroSize(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();
        Craft::$app->getRequest()->setQueryParams(['assetId' => $asset->id, 'size' => 0]);

        $this->expectException(BadRequestHttpException::class);
        (new AssetsController('assets', Craft::$app))->actionEditImage();
    }

    #[DataProvider('invalidEditProvider')]
    public function testSaveImageRejectsInvalidEdits(string $filename, array $params): void
    {
        if ($filename === 'drawing.svg') {
            $folder = Craft::$app->getAssets()->getFolderById(1000);
            $asset = $this->createAsset($folder, $filename, '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><circle cx="50" cy="50" r="40"/></svg>');
        } else {
            $asset = Asset::find()->filename($filename)->one();
        }

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams($params + [
            'assetId' => $asset->id,
            'viewportRotation' => 0,
            'imageRotation' => 0,
            'replace' => false,
            'cropData' => ['offsetX' => 0, 'offsetY' => 0, 'width' => 50, 'height' => 100],
            'imageDimensions' => ['width' => 100, 'height' => 100],
        ]);
        $controller = new AssetsController('assets', Craft::$app);
        $controller->on(AssetsController::EVENT_BEFORE_SAVE_IMAGE, static function (): void {
        });
        $this->expectException(BadRequestHttpException::class);
        $controller->actionSaveImage();
    }

    public static function invalidEditProvider(): array
    {
        return [
            'SVG' => ['drawing.svg', []],
            'flip' => ['shinybrad.png', ['flipData' => 'x']],
            'zoom' => ['shinybrad.png', ['zoom' => 'x']],
        ];
    }

    public function testUpdateFocalPositionRejectsMissingCoordinate(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams(['assetUid' => $asset->uid, 'focal' => ['x' => 0.25], 'focalEnabled' => true]);

        $this->expectException(BadRequestHttpException::class);
        (new AssetsController('assets', Craft::$app))->actionUpdateFocalPosition();
    }

    public function testMoveAssetReplacesConflictingAssetInAnotherVolume(): void
    {
        $assetsService = Craft::$app->getAssets();
        $asset = Asset::find()->filename('shinybrad.png')->one();
        $conflictingAsset = Asset::find()->filename('shinybrad2.png')->one();
        $targetFolder = $assetsService->getFolderById(1001);

        // Give the asset in the other volume the same filename
        self::assertTrue($assetsService->moveAsset($conflictingAsset, $targetFolder, 'shinybrad.png'));

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'assetId' => $asset->id,
            'folderId' => $targetFolder->id,
            'force' => true,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new AssetsController('assets', Craft::$app);
        $response = $controller->actionMoveAsset();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        $movedAsset = Asset::find()->id($asset->id)->one();
        self::assertSame($targetFolder->id, $movedAsset->folderId);
        self::assertSame(1003, $movedAsset->volumeId);
        self::assertNull(Asset::find()->id($conflictingAsset->id)->one(), 'The conflicting asset was replaced.');
    }

    public function testForcedMoveReplacesAnImageInARestrictedAssetsField(): void
    {
        $assets = Craft::$app->getAssets();
        $volume = Craft::$app->getVolumes()->getVolumeById(1003);
        $press = $assets->ensureFolderByFullPathAndVolume('Press', $volume, false);
        $replacement = Asset::find()->filename('shinybrad.png')->one();
        $contents = $replacement->getVolume()->read($replacement->getPath());
        $original = $this->createAsset($press, 'shinybrad.png', file_get_contents(CRAFT_TESTS_PATH . '/_data/assets/files/google.png'));

        $field = new AssetsField([
            'name' => 'Cover',
            'handle' => 'cover',
            'restrictLocation' => true,
            'restrictedLocationSource' => "volume:$volume->uid",
            'restrictedLocationSubpath' => 'Press',
        ]);
        $fields = Craft::$app->getFields();
        self::assertTrue($fields->saveField($field));
        try {
            $entry = new Entry(['sectionId' => 1000, 'typeId' => 1000, 'title' => 'Press release']);
            $layout = $entry->getFieldLayout();
            $tab = $layout->getTabs()[0];
            $tab->setElements([...$tab->getElements(), new CustomField($field)]);
            self::assertTrue($fields->saveLayout($layout));
            $entry->setFieldValue('cover', [$original->id]);
            self::assertTrue(Craft::$app->getElements()->saveElement($entry));
            self::assertSame($original->id, Entry::findOne($entry->id)->getFieldValue('cover')->one()->id);

            $response = $this->moveAsset([
                'assetId' => $replacement->id,
                'folderId' => $press->id,
                'force' => true,
            ]);
            self::assertSame(200, $response->getStatusCode());
            self::assertArrayNotHasKey('conflict', (array)$response->data);
            self::assertNull(Asset::findOne($original->id));

            $assertReplaced = function () use ($entry, $replacement, $press, $volume, $contents): Entry {
                $saved = Entry::findOne($entry->id);
                $moved = $saved->getFieldValue('cover')->one();
                self::assertSame($replacement->id, $moved->id);
                self::assertSame($press->id, $moved->folderId);
                self::assertSame($volume->id, $moved->volumeId);
                self::assertSame('Press/shinybrad.png', $moved->getPath());
                self::assertSame($contents, $volume->read('Press/shinybrad.png'));
                self::assertFalse($replacement->getVolume()->fileExists($replacement->getPath()));
                return $saved;
            };

            $saved = $assertReplaced();
            self::assertTrue(Craft::$app->getElements()->saveElement($saved));
            $assertReplaced();
        } finally {
            $fields->deleteField($field);
        }
    }

    public function testForcedMoveReplacesOnlyTheAssetWithTheNewFilename(): void
    {
        $assetsService = Craft::$app->getAssets();
        $root = $assetsService->getFolderById(1000);
        $banners = $assetsService->ensureFolderByFullPathAndVolume('Banners', $root->getVolume(), false);
        $asset = $this->createAsset($banners, 'photo.txt', 'moved');
        $sameName = $this->createAsset($root, 'photo.txt', 'same name');
        $newName = $this->createAsset($root, 'My-Photo.txt', 'new name');

        $response = $this->moveAsset([
            'assetId' => $asset->id,
            'folderId' => $root->id,
            'filename' => 'My Photo.txt',
            'force' => true,
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertArrayNotHasKey('conflict', (array)$response->data);

        $movedAsset = Asset::find()->id($asset->id)->one();
        self::assertSame($root->id, $movedAsset->folderId);
        self::assertSame('My-Photo.txt', $movedAsset->getFilename());
        self::assertNotNull(Asset::find()->id($sameName->id)->one());
        self::assertNull(Asset::find()->id($newName->id)->one());
        self::assertSame('same name', $root->getVolume()->read($root->path . 'photo.txt'));
        self::assertSame('moved', $root->getVolume()->read($root->path . 'My-Photo.txt'));
    }

    public function testForcedMoveRenamesAnAssetWithinItsFolder(): void
    {
        $root = Craft::$app->getAssets()->getFolderById(1000);
        $asset = $this->createAsset($root, 'photo.txt', 'contents');

        $response = $this->moveAsset([
            'assetId' => $asset->id,
            'folderId' => $root->id,
            'filename' => 'renamed.txt',
            'force' => true,
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('renamed.txt', Asset::find()->id($asset->id)->one()?->getFilename());
        self::assertSame('contents', $root->getVolume()->read($root->path . 'renamed.txt'));
        self::assertFalse($root->getVolume()->fileExists($root->path . 'photo.txt'));
    }

    /**
     * @see https://github.com/craftcms/cms/issues/20601
     */
    public function testSaveImageClampsCropToImageBounds(): void
    {
        // 460×460, shown at 100×100 in the editor
        $asset = Asset::find()->filename('shinybrad.png')->one();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'assetId' => $asset->id,
            'viewportRotation' => 0,
            'imageRotation' => 0,
            'replace' => false,
            // The left half of the image, with the crop box 0.5px past its left edge (2.3px at full size)
            'cropData' => [
                'offsetX' => -25.5,
                'offsetY' => 0,
                'width' => 50,
                'height' => 100,
            ],
            'imageDimensions' => [
                'width' => 100,
                'height' => 100,
            ],
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new AssetsController('assets', Craft::$app);
        $response = $controller->actionSaveImage();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        // The crop keeps its right edge (49.5px on screen = 227.7px at full size) and starts at the image's left edge
        $newAsset = Asset::find()->id($response->data['newAssetId'])->one();
        self::assertSame(227, $newAsset->width);
        self::assertSame(460, $newAsset->height);
    }

    public function testSaveAssetRejectsGetRequests(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();
        $originalTitle = $asset->title;

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $request = Craft::$app->getRequest();
        $request->setQueryParams([
            'assetId' => $asset->id,
            'title' => 'Changed by GET',
        ]);
        $request->setBodyParams([]);

        $controller = new AssetsController('assets', Craft::$app);

        try {
            $controller->actionSaveAsset();
            self::fail('assets/save-asset accepted a GET request.');
        } catch (MethodNotAllowedHttpException) {
        }

        self::assertSame($originalTitle, Asset::find()->id($asset->id)->one()->title);
    }

    public function testSaveAssetAcceptsPostRequests(): void
    {
        $asset = Asset::find()->filename('shinybrad.png')->one();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setQueryParams([]);
        $request->setBodyParams([
            'assetId' => $asset->id,
            'title' => 'Changed by POST',
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new AssetsController('assets', Craft::$app);
        $response = $controller->actionSaveAsset();
        $this->assertInstanceOf(Response::class, $response);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('Changed by POST', Asset::find()->id($asset->id)->one()->title);
    }

    #[DataProvider('renameFolderFailureDataProvider')]
    public function testRenameFolderReturnsFailureResponse(string $folder, string $newName, string $error): void
    {
        $assetsService = Craft::$app->getAssets();
        $root = $assetsService->getFolderById(1000);
        $folders = [
            'root' => $root,
            'subfolder' => $assetsService->ensureFolderByFullPathAndVolume('subfolder', $root->getVolume()),
        ];
        $assetsService->ensureFolderByFullPathAndVolume('sibling', $root->getVolume());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'folderId' => $folders[$folder]->id,
            'newName' => $newName,
        ]);
        $request->getHeaders()->set('Accept', 'application/json');

        $response = (new AssetsController('assets', Craft::$app))->actionRenameFolder();

        self::assertSame(400, $response->getStatusCode());
        self::assertSame($error, $response->data['message'] ?? null);
        self::assertSame($folders[$folder]->name, $assetsService->getFolderById($folders[$folder]->id)->name);
    }

    public static function renameFolderFailureDataProvider(): array
    {
        return [
            'sibling name' => ['subfolder', 'sibling', 'A folder with the name “sibling” already exists in the folder.'],
            'volume root' => ['root', 'Renamed Root', 'It’s not possible to rename the top folder of a Volume.'],
        ];
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22230
     */
    #[DataProvider('failedReplacementDataProvider')]
    public function testReplaceFileKeepsTheSourceAssetWhenTheReplacementFails(string $eventName, callable $handler, string $message): void
    {
        $root = Craft::$app->getAssets()->getFolderById(1000);
        $target = $this->createAsset($root, 'target.txt', 'original');
        $source = $this->createAsset($root, 'source.txt', 'reject me');
        $replaced = false;

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams(['assetId' => $target->id, 'sourceAssetId' => $source->id]);
        $request->getHeaders()->set('Accept', 'application/json');

        Event::on(Asset::class, $eventName, $handler);
        Event::on(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, $onReplace = function () use (&$replaced): void {
            $replaced = true;
        });

        try {
            $response = (new AssetsController('assets', Craft::$app))->actionReplaceFile();
        } finally {
            Event::off(Asset::class, $eventName, $handler);
            Event::off(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, $onReplace);
        }

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame($message, $response->data['message'] ?? null);
        self::assertArrayNotHasKey('model', $response->data, 'The failure response includes the asset and its control panel URL.');
        self::assertFalse($replaced, 'EVENT_AFTER_REPLACE_ASSET fired.');
        self::assertNotNull(Asset::find()->id($source->id)->one(), 'The source asset was deleted.');
        self::assertSame('reject me', $root->getVolume()->read($root->path . 'source.txt'));
        self::assertSame('original', $root->getVolume()->read($root->path . 'target.txt'));
    }

    /**
     * @see https://github.com/craftcms/cms/issues/22230
     */
    public function testReplaceFileKeepsTheTargetFileWhenRenamingTheSourceAssetFails(): void
    {
        $root = Craft::$app->getAssets()->getFolderById(1000);
        $volume = $root->getVolume();
        $source = $this->createAsset($root, 'source.txt', 'replacement');
        $volume->write($root->path . 'target.txt', 'original');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams(['sourceAssetId' => $source->id, 'targetFilename' => 'target.txt']);
        $request->getHeaders()->set('Accept', 'application/json');

        $handler = function (ModelEvent $e): void {
            $e->isValid = false;
        };
        Event::on(Asset::class, Element::EVENT_BEFORE_SAVE, $handler);

        try {
            $response = (new AssetsController('assets', Craft::$app))->actionReplaceFile();
        } finally {
            Event::off(Asset::class, Element::EVENT_BEFORE_SAVE, $handler);
        }

        self::assertSame(400, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('Couldn’t save asset.', $response->data['message'] ?? null);
        self::assertSame('source.txt', Asset::find()->id($source->id)->one()?->getFilename());
        self::assertSame('replacement', $volume->read($root->path . 'source.txt'));
        self::assertSame('original', $volume->read($root->path . 'target.txt'));

        $files = array_map(fn ($listing) => $listing->getBasename(), iterator_to_array($volume->getFileList($root->path, false), false));
        self::assertEmpty(preg_grep('/\.bak$/', $files), 'The moved-aside file was left behind.');
    }

    public function testReplaceFileKeepsAnUnindexedFileWhoseNameDiffersFromTheCleanedTargetFilename(): void
    {
        $root = Craft::$app->getAssets()->getFolderById(1000);
        $volume = $root->getVolume();
        $source = $this->createAsset($root, 'source.txt', 'replacement');
        $volume->write($root->path . 'In Progress.txt', 'unindexed');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams(['sourceAssetId' => $source->id, 'targetFilename' => 'In Progress.txt']);
        $request->getHeaders()->set('Accept', 'application/json');

        $response = (new AssetsController('assets', Craft::$app))->actionReplaceFile();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame('In-Progress.txt', Asset::find()->id($source->id)->one()?->getFilename());
        self::assertSame('replacement', $volume->read($root->path . 'In-Progress.txt'));
        self::assertSame('unindexed', $volume->read($root->path . 'In Progress.txt'));
    }

    public function testReplaceFileRejectsAFolderAsTheTarget(): void
    {
        $root = Craft::$app->getAssets()->getFolderById(1000);
        $volume = $root->getVolume();
        $source = $this->createAsset($root, 'source.txt', 'replacement');
        $volume->write($root->path . 'target.txt/child.txt', 'child');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams(['sourceAssetId' => $source->id, 'targetFilename' => 'target.txt']);
        $request->getHeaders()->set('Accept', 'application/json');

        try {
            (new AssetsController('assets', Craft::$app))->actionReplaceFile();
            self::fail('The folder was accepted as the target.');
        } catch (BadRequestHttpException) {
        }

        self::assertSame('child', $volume->read($root->path . 'target.txt/child.txt'));
        self::assertSame('source.txt', Asset::find()->id($source->id)->one()?->getFilename());
    }

    public static function failedReplacementDataProvider(): array
    {
        return [
            'validation error' => [Model::EVENT_AFTER_VALIDATE, function (Event $e): void {
                /** @var Asset $asset */
                $asset = $e->sender;
                if ($asset->tempFilePath && file_get_contents($asset->tempFilePath) === 'reject me') {
                    $asset->addError('tempFilePath', 'Rejected.');
                }
            }, 'Rejected.'],
            'cancelled save' => [Element::EVENT_BEFORE_SAVE, function (ModelEvent $e): void {
                /** @var Asset $asset */
                $asset = $e->sender;
                if ($asset->tempFilePath) {
                    $e->isValid = false;
                }
            }, 'Couldn’t save asset.'],
        ];
    }

    private function createAsset(VolumeFolder $folder, string $filename, string $contents): Asset
    {
        $tempPath = Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR . uniqid() . '.' . pathinfo($filename, PATHINFO_EXTENSION);
        file_put_contents($tempPath, $contents);

        $asset = new Asset();
        $asset->tempFilePath = $tempPath;
        $asset->setFilename($filename);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->setScenario(Asset::SCENARIO_CREATE);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));

        return $asset;
    }

    private function moveAsset(array $params): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($params);
        $request->getHeaders()->set('Accept', 'application/json');

        return (new AssetsController('assets', Craft::$app))->actionMoveAsset();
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

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }
}
