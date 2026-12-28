<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Codeception\Stub\Expected;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\errors\AssetDisallowedExtensionException;
use craft\errors\AssetOperationException;
use craft\errors\FsException;
use craft\events\ModelEvent;
use craft\fs\Local;
use craft\helpers\Assets;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\VolumeFolder;
use craft\services\Elements;
use craft\test\TestCase;
use crafttests\fixtures\VolumesFolderFixture;
use Exception;
use RuntimeException;
use yii\base\Event;

class AssetsTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['folders' => ['class' => VolumesFolderFixture::class]];
    }

    public function testFindFolderByNameZero(): void
    {
        $assets = Craft::$app->getAssets();
        $this->storeFolder(1000, 'Photos/');
        $criteria = ['parentId' => 1000, 'name' => '0'];
        self::assertNull($assets->findFolder($criteria));

        $id = $this->storeFolder(1000, '0/');
        self::assertSame([$id], array_keys($assets->findFolders($criteria)));
    }

    public function testDescendantsFollowFolderParents(): void
    {
        $assets = Craft::$app->getAssets();
        $parent = $this->storeFolder(1000, 'café%/');
        $child = $this->storeFolder($parent, 'café%/sub/');
        $nested = $this->storeFolder($child, 'CAFÉ%/sub/nested/');
        $other = $this->storeFolder(1000, 'caféXYZ/');
        $this->storeFolder($other, 'caféXYZ/other/');

        $descendants = $assets->getAllDescendantFolders($assets->getFolderById($parent), withParent: false);

        self::assertEqualsCanonicalizing([$child, $nested], array_keys($descendants));

        $tree = $assets->getAllDescendantFolders($assets->getFolderById($parent), orderBy: 'name', withParent: false, asTree: true);
        self::assertSame([$child], array_column($tree, 'id'));
        self::assertSame([$nested], array_column($tree[0]->getChildren(), 'id'));
    }

    public function testMirroredFoldersKeepTheirParentsWhenPathsDifferInCase(): void
    {
        $assets = Craft::$app->getAssets();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $source = $this->storeFolder(1000, 'source/');
        $parent = $this->storeFolder($source, 'source/photos/');
        $child = $this->storeFolder($parent, 'source/Photos/trip/');
        $destination = $this->storeFolder(1000, 'destination/');

        try {
            $ids = Assets::mirrorFolderStructure($assets->getFolderById($parent), $assets->getFolderById($destination));
            $copy = $assets->getFolderById($ids[$child]);
            self::assertSame($ids[$parent], $copy->parentId);
            self::assertSame('destination/photos/trip/', $copy->path);
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testMergeReusesChildrenWhoseStoredPathsDifferInCase(): void
    {
        $assets = Craft::$app->getAssets();
        $source = $this->storeFolder(1000, 'photos/');
        $trip = $this->storeFolder($source, 'photos/trip/');
        $destination = $this->storeFolder(1000, 'archive/');
        $target = $this->storeFolder($destination, 'archive/photos/');
        $existing = $this->storeFolder($target, 'archive/Photos/trip/');

        $ids = Assets::mirrorFolderStructure($assets->getFolderById($source), $assets->getFolderById($destination), [
            'photos/' => $target,
            'Photos/trip/' => $existing,
        ]);

        self::assertSame($existing, $ids[$trip]);
    }

    public function testRenameFolderUpdatesSubfoldersWithDifferentlyCasedPaths(): void
    {
        $assets = Craft::$app->getAssets();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));

        // `uploads/moved/` lives inside `Uploads/`, as it would on case-insensitive storage, while
        // `uploads/separate/` is a separate directory on case-sensitive storage
        $volume->createDirectory('Uploads/moved/nested');
        $volume->createDirectory('Uploads/photos/trip');
        $volume->createDirectory('Uploads/separate/inside');
        $volume->createDirectory('uploads/separate');
        $volume->createDirectory('Ⱥ/moved');
        $volume->createDirectory('Straße/moved');

        $folder = $this->storeFolder(1000, 'Uploads/');
        $folderIds = [
            'moved' => $movedId = $this->storeFolder($folder, 'uploads/moved/'),
            'nested' => $this->storeFolder($movedId, 'uploads/moved/nested/'),
            'photos' => $photosId = $this->storeFolder($folder, 'Uploads/Photos/'),
            'trip' => $this->storeFolder($photosId, 'Uploads/photos/trip/'),
            'separate' => $separateId = $this->storeFolder($folder, 'uploads/separate/'),
            'inside' => $this->storeFolder($separateId, 'Uploads/separate/inside/'),
            'recordOnly' => $this->storeFolder($folder, 'Uploads/record-only/'),
            // `Ⱥ` and `ⱥ` differ in byte length, and `ß` and `SS` in character count
            'unicodeMoved' => $this->storeFolder($unicodeFolder = $this->storeFolder(1000, 'Ⱥ/'), 'ⱥ/moved/'),
            'foldedMoved' => $this->storeFolder($foldedFolder = $this->storeFolder(1000, 'Straße/'), 'STRASSE/moved/'),
        ];

        try {
            $assets->renameFolderById($folder, 'Renamed');
            $assets->renameFolderById($unicodeFolder, 'Unicode');
            $assets->renameFolderById($foldedFolder, 'Folded');

            $paths = (new Query())
                ->select(['path', 'id'])
                ->from(Table::VOLUMEFOLDERS)
                ->where(['id' => $folderIds])
                ->pairs();

            self::assertSame([
                'moved' => 'Renamed/moved/',
                'nested' => 'Renamed/moved/nested/',
                'photos' => 'Renamed/Photos/',
                'trip' => 'Renamed/photos/trip/',
                // On case-insensitive storage, `uploads/separate` was inside `Uploads` and moved along with it
                'separate' => $volume->directoryExists('uploads/separate') ? 'uploads/separate/' : 'Renamed/separate/',
                'inside' => 'Renamed/separate/inside/',
                'recordOnly' => 'Renamed/record-only/',
                'unicodeMoved' => 'Unicode/moved/',
                'foldedMoved' => 'Folded/moved/',
            ], array_map(fn (int $id): int|string|false => array_search($id, $paths), $folderIds));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testRenameFolderChangesOnlyItsCase(): void
    {
        $assets = Craft::$app->getAssets();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $volume->createDirectory('testfolder');
        $folder = $this->storeFolder(1000, 'testfolder/');

        try {
            self::assertSame('Testfolder', $assets->renameFolderById($folder, 'Testfolder'));
            self::assertSame('Testfolder/', $assets->getFolderById($folder)->path);
            self::assertTrue($volume->directoryExists('Testfolder'));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testRenameAssetChangesOnlyItsCase(): void
    {
        $assets = Craft::$app->getAssets();
        $elements = Craft::$app->getElements();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $createAsset = function (string $filename) use ($elements): Asset {
            $tempPath = Craft::$app->getPath()->getTempPath() . '/' . StringHelper::randomString(6) . '.txt';
            file_put_contents($tempPath, $filename);
            $asset = new Asset();
            $asset->tempFilePath = $tempPath;
            $asset->setFilename($filename);
            $asset->newFolderId = 1000;
            $asset->setVolumeId(1000);
            $asset->setScenario(Asset::SCENARIO_CREATE);
            self::assertTrue($elements->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            return $asset;
        };

        try {
            // A trashed asset with a case variant of the name doesn’t block the rename
            self::assertTrue($elements->deleteElement($createAsset('REPORT.txt')));
            $report = $assets->getAssetById($createAsset('report.txt')->id);

            self::assertTrue($assets->moveAsset($report, $report->getFolder(), 'Report.txt'), implode(', ', $report->getFirstErrors()));
            $report = $assets->getAssetById($report->id);
            self::assertSame('Report.txt', $report->getFilename());
            self::assertSame('report.txt', $report->getContents());
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testHardDeletingTrashedAssetLeavesFileThatTookItsPlace(): void
    {
        $elements = Craft::$app->getElements();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $tempPath = Craft::$app->getPath()->getTempPath() . '/report-' . StringHelper::randomString(6) . '.txt';
        file_put_contents($tempPath, 'old');

        $asset = new Asset();
        $asset->tempFilePath = $tempPath;
        $asset->setFilename('report.txt');
        $asset->newFolderId = 1000;
        $asset->setVolumeId(1000);
        $asset->setScenario(Asset::SCENARIO_CREATE);

        try {
            self::assertTrue($elements->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            self::assertTrue($elements->deleteElement($asset));
            $volume->write($asset->getPath(), 'new');
            self::assertTrue($elements->deleteElement($asset, true));

            self::assertTrue($volume->fileExists($asset->getPath()));
            self::assertSame('new', $volume->read($asset->getPath()));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testRetryingFailedHardDeleteOfTrashedAssetDeletesKeptFile(): void
    {
        $elements = Craft::$app->getElements();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $tempPath = Craft::$app->getPath()->getTempPath() . '/report-' . StringHelper::randomString(6) . '.txt';
        file_put_contents($tempPath, 'old');

        $asset = new Asset();
        $asset->tempFilePath = $tempPath;
        $asset->setFilename('report.txt');
        $asset->newFolderId = 1000;
        $asset->setVolumeId(1000);
        $asset->setScenario(Asset::SCENARIO_CREATE);
        $fail = fn (): never => throw new Exception('Nope');

        try {
            self::assertTrue($elements->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            $asset->keepFileOnDelete = true;
            self::assertTrue($elements->deleteElement($asset));

            Event::on(Elements::class, Elements::EVENT_INVALIDATE_CACHES, $fail);
            try {
                $elements->deleteElement(Asset::find()->id($asset->id)->trashed()->one(), true);
                self::fail('The hard delete should have failed.');
            } catch (Exception $e) {
                self::assertSame('Nope', $e->getMessage());
            } finally {
                Event::off(Elements::class, Elements::EVENT_INVALIDATE_CACHES, $fail);
            }

            self::assertTrue($volume->fileExists($asset->getPath()));
            self::assertTrue($elements->deleteElement(Asset::find()->id($asset->id)->trashed()->one(), true));
            self::assertFalse($volume->fileExists($asset->getPath()));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testRetryingHardDeleteAfterFileDeletionFailedDeletesFile(): void
    {
        $elements = Craft::$app->getElements();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $fs = new class(['handle' => 'assetsTest', 'path' => $fsPath]) extends Local {
            public bool $fail = false;

            public function deleteFile(string $path): void
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new FsException('Nope');
                }
                parent::deleteFile($path);
            }
        };
        $volume->setFs($fs);
        $tempPath = Craft::$app->getPath()->getTempPath() . '/report-' . StringHelper::randomString(6) . '.txt';
        file_put_contents($tempPath, 'old');

        $asset = new Asset();
        $asset->tempFilePath = $tempPath;
        $asset->setFilename('report.txt');
        $asset->newFolderId = 1000;
        $asset->setVolumeId(1000);
        $asset->setScenario(Asset::SCENARIO_CREATE);

        try {
            self::assertTrue($elements->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            $fs->fail = true;

            try {
                $elements->deleteElement($asset, true);
                self::fail('The hard delete should have failed.');
            } catch (FsException $e) {
                self::assertSame('Nope', $e->getMessage());
            }

            self::assertTrue($volume->fileExists($asset->getPath()));
            self::assertTrue($elements->deleteElement($asset, true));
            self::assertFalse($volume->fileExists($asset->getPath()));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    #[DataProvider('interruptedFolderDeletionDataProvider')]
    public function testInterruptedFolderDeletionKeepsFilesOfRemainingAssets(callable $handler, string $exceptionClass): void
    {
        $elements = Craft::$app->getElements();
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        $volume->createDirectory('Photos');
        $folderId = $this->storeFolder(1000, 'Photos/');
        $assets = [];

        foreach (['a.txt', 'b.txt'] as $filename) {
            $tempPath = Craft::$app->getPath()->getTempPath() . '/' . StringHelper::randomString(6) . '.txt';
            file_put_contents($tempPath, $filename);
            $asset = new Asset();
            $asset->tempFilePath = $tempPath;
            $asset->setFilename($filename);
            $asset->newFolderId = $folderId;
            $asset->setVolumeId(1000);
            $asset->setScenario(Asset::SCENARIO_CREATE);
            self::assertTrue($elements->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            $assets[] = $asset;
        }

        Event::on(Asset::class, Asset::EVENT_BEFORE_DELETE, $handler);

        try {
            Craft::$app->getAssets()->deleteFoldersByIds($folderId);
            self::fail('The folder deletion should have been interrupted.');
        } catch (Exception $e) {
            self::assertInstanceOf($exceptionClass, $e);
        } finally {
            Event::off(Asset::class, Asset::EVENT_BEFORE_DELETE, $handler);
        }

        try {
            foreach ($assets as $asset) {
                self::assertNotNull(Asset::find()->id($asset->id)->one());
                self::assertTrue($volume->fileExists($asset->getPath()), "{$asset->getPath()} was deleted");
            }
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public static function interruptedFolderDeletionDataProvider(): array
    {
        return [
            // A request that dies partway through, such as at PHP's max execution time
            'interrupted' => [fn (): never => throw new RuntimeException('Interrupted'), RuntimeException::class],
            // A listener that prevents an asset from being deleted
            'vetoed' => [fn (ModelEvent $e): false => $e->isValid = false, AssetOperationException::class],
        ];
    }

    public function testReplacingAnImageWithTextClearsItsFocalPoint(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetsTest', 'path' => $fsPath]));
        FileHelper::createDirectory($fsPath);

        try {
            copy(CRAFT_TESTS_PATH . '/_data/assets/files/google.png', $fsPath . '/upload.png');
            $asset = new Asset([
                'tempFilePath' => $fsPath . '/upload.png',
                'filename' => 'original.png',
                'newFolderId' => 1000,
                'volumeId' => 1000,
                'focalPoint' => ['x' => 0.25, 'y' => 0.75],
                'scenario' => Asset::SCENARIO_CREATE,
            ]);
            self::assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));
            $asset = Asset::findOne($asset->id);
            self::assertTrue($asset->getHasFocalPoint());

            file_put_contents($fsPath . '/upload.txt', 'Some text');
            Craft::$app->getAssets()->replaceAssetFile($asset, $fsPath . '/upload.txt', 'replaced.txt');
            self::assertFalse($asset->getHasFocalPoint());

            $updated = Asset::findOne($asset->id);
            self::assertSame('replaced.txt', $updated->getFilename());
            self::assertFalse($updated->getHasFocalPoint());
            self::assertSame('Some text', $volume->read($updated->getPath()));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    #[DataProvider('replaceAssetFileDataProvider')]
    public function testReplaceAssetFileChecksTheExtension(string $filename, bool $allowed): void
    {
        // Created with make() so the expectation is verified when the test ends
        Craft::$app->set('elements', $this->make(Elements::class, [
            'saveElement' => $allowed ? Expected::once(true) : Expected::never(),
        ]));

        $tempPath = Craft::$app->getPath()->getTempPath() . '/replace-' . StringHelper::randomString(6) . '.txt';
        file_put_contents($tempPath, 'test');

        // The stored filename isn't changing, so the asset's own validation wouldn't check its extension
        $asset = new Asset(['filename' => $filename]);

        if (!$allowed) {
            $this->expectException(AssetDisallowedExtensionException::class);
        }

        try {
            Craft::$app->getAssets()->replaceAssetFile($asset, $tempPath, $asset->getFilename());
        } finally {
            FileHelper::unlink($tempPath);
        }

        self::assertSame($tempPath, $asset->tempFilePath);
    }

    public static function replaceAssetFileDataProvider(): array
    {
        return [
            ['Test.txt', true],
            ['Test.PDF', true],
            ['Test.php', false],
            ['Test.txt.php', false],
            ['Test', false],
        ];
    }

    private function storeFolder(int $parentId, string $path): int
    {
        $folder = new VolumeFolder([
            'name' => basename($path),
            'parentId' => $parentId,
            'volumeId' => 1000,
            'path' => $path,
        ]);
        Craft::$app->getAssets()->storeFolderRecord($folder);
        return $folder->id;
    }
}
