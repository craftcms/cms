<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\AssetIndexingSession;
use craft\test\mockclasses\fs\MockNonLocalFs;
use craft\test\TestCase;
use crafttests\fixtures\VolumesFolderFixture;
use DateTime;

class AssetIndexerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['folders' => ['class' => VolumesFolderFixture::class]];
    }

    public function testMissingEntriesIgnoreOtherSessionsIndexData(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/asset-indexer-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetIndexerTest', 'path' => $fsPath]));

        try {
            $volume->write('kept.txt', 'kept');
            $volume->write('gone.txt', 'gone');
            $volume->createDirectory('empty-gone');
            $volume->createDirectory('empty-kept');

            $firstSession = $this->indexVolume();

            $volume->deleteFile('gone.txt');
            $volume->deleteDirectory('empty-gone');
            $past = Db::prepareDateForDb(new DateTime('-1 hour'));
            Db::update(Table::ASSETS, ['dateCreated' => $past], ['volumeId' => 1000]);
            Db::update(Table::VOLUMEFOLDERS, ['dateCreated' => $past], ['volumeId' => 1000, 'path' => ['empty-gone/', 'empty-kept/']]);

            $missing = Craft::$app->getAssetIndexer()->getMissingEntriesForSession($this->indexVolume());

            self::assertSame(4, (int)Craft::$app->getAssetIndexer()->getIndexingSessionById($firstSession->id)->totalEntries);
            self::assertSame([$this->folderId('empty-gone/')], array_keys($missing['folders']));
            self::assertSame([$this->assetId('gone.txt')], array_keys($missing['files']));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    #[DataProvider('scannedPathProvider')]
    public function testMissingEntriesStayInsideTheScannedPath(string $scanned, string $sibling): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/asset-indexer-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'assetIndexerTest', 'path' => $fsPath]));

        try {
            $volume->write("$sibling/b.txt", 'b');
            $volume->createDirectory("$sibling-empty");
            $volume->write("$scanned/c.txt", 'c');
            $this->indexVolume();
            $volume->deleteFile("$scanned/c.txt");
            $past = Db::prepareDateForDb(new DateTime('-1 hour'));
            Db::update(Table::ASSETS, ['dateCreated' => $past], ['volumeId' => 1000]);
            Db::update(Table::VOLUMEFOLDERS, ['dateCreated' => $past], ['volumeId' => 1000]);

            $indexer = Craft::$app->getAssetIndexer();
            $session = $indexer->createIndexingSession([$volume], isCli: true);
            foreach ($indexer->getIndexListOnVolume($volume, $scanned) as $listing) {
                $listing->getIsDir()
                    ? $indexer->indexFolderByListing($volume, $listing, $session->id)
                    : $indexer->indexFileByListing($volume, $listing, $session->id);
            }
            $session->actionRequired = true;

            $missing = $indexer->getMissingEntriesForSession($session, $scanned);

            self::assertSame([], $missing['folders']);
            self::assertSame([$this->assetId('c.txt')], array_keys($missing['files']));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public static function scannedPathProvider(): array
    {
        return [
            ['photos', 'photos-old'],
            ['100%', '100-old'],
            ['a_b', 'axb'],
        ];
    }

    public function testEmptyFolderCountsOnlyItsOwnVolumesMissingFiles(): void
    {
        $volumes = Craft::$app->getVolumes();
        $kept = $volumes->getVolumeById(1000);
        $gone = $volumes->getVolumeById(1003);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/asset-indexer-test-' . StringHelper::randomString(6);
        $kept->setFs(new Local(['handle' => 'assetIndexerTestKept', 'path' => "$fsPath/kept"]));
        $gone->setFs(new Local(['handle' => 'assetIndexerTestGone', 'path' => "$fsPath/gone"]));

        try {
            $kept->write('shared/kept.txt', 'kept');
            $gone->write('shared/gone.txt', 'gone');
            $indexer = Craft::$app->getAssetIndexer();
            $this->indexVolumes([1000, 1003], true);
            $gone->deleteFile('shared/gone.txt');
            $past = Db::prepareDateForDb(new DateTime('-1 hour'));
            Db::update(Table::ASSETS, ['dateCreated' => $past], ['volumeId' => [1000, 1003]]);
            Db::update(Table::VOLUMEFOLDERS, ['dateCreated' => $past], ['volumeId' => [1000, 1003]]);

            $missing = $indexer->getMissingEntriesForSession($this->indexVolumes([1000, 1003], true));

            $keptFolderId = Craft::$app->getAssets()->findFolder(['volumeId' => 1000, 'path' => 'shared/'])->id;
            $goneFolderId = Craft::$app->getAssets()->findFolder(['volumeId' => 1003, 'path' => 'shared/'])->id;
            self::assertSame([$goneFolderId], array_keys($missing['folders']));
            self::assertNotContains($keptFolderId, array_keys($missing['folders']));
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    #[DataProvider('remoteImageProvider')]
    public function testIndexingRemoteImagesWithoutCachingLeavesNoTempFiles(string $filename, int $width, int $height): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/asset-indexer-test-' . StringHelper::randomString(6);
        $volume->setFs(new MockNonLocalFs(['handle' => 'assetIndexerTestRemote', 'path' => $fsPath]));
        $tempFiles = fn (): array => FileHelper::findFiles(Craft::$app->getPath()->getTempPath(), ['recursive' => false]);

        try {
            $volume->write("images/$filename", file_get_contents(dirname(__DIR__, 2) . "/_data/assets/files/$filename"));
            $before = $tempFiles();

            $indexer = Craft::$app->getAssetIndexer();
            $session = $indexer->createIndexingSession([$volume], isCli: true);
            $asset = $indexer->indexFile($volume, "images/$filename", $session->id);

            self::assertSame([$width, $height], [$asset->getWidth(), $asset->getHeight()]);
            self::assertSame($before, $tempFiles());
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testIndexingDownloadedImageTheDriverCantLoadReadsItsHeader(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/asset-indexer-test-' . StringHelper::randomString(6);
        $volume->setFs(new MockNonLocalFs(['handle' => 'assetIndexerTestRemote', 'path' => $fsPath]));

        try {
            // A TIFF with dimensions but no image data, which the image driver can't load
            $volume->write('images/header-only.tif', "MM\x00\x2A" . pack('Nn', 8, 2) . pack('nnNN', 256, 3, 1, 37 << 16) . pack('nnNN', 257, 3, 1, 19 << 16) . pack('N', 0));

            $indexer = Craft::$app->getAssetIndexer();
            $session = $indexer->createIndexingSession([$volume], isCli: true);
            // Caching downloads the image rather than reading its size from a stream
            $asset = $indexer->indexFile($volume, 'images/header-only.tif', $session->id, cacheImages: true);
            $saved = Asset::find()->id($asset->id)->one();

            self::assertSame([37, 19], [$saved->getWidth(), $saved->getHeight()]);
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public static function remoteImageProvider(): array
    {
        return [
            // Read from the start of the file
            ['random.tif', 1728, 2376],
            // Downloaded, since its size can't be read from a stream
            ['gng.svg', 100, 100],
        ];
    }

    private function folderId(string $path): int
    {
        return Craft::$app->getAssets()->findFolder(['volumeId' => 1000, 'path' => $path])->id;
    }

    private function assetId(string $filename): int
    {
        return Asset::find()->volumeId(1000)->filename($filename)->one()->id;
    }

    private function indexVolume(): AssetIndexingSession
    {
        return $this->indexVolumes([1000]);
    }

    /**
     * @param int[] $volumeIds
     */
    private function indexVolumes(array $volumeIds, bool $listEmptyFolders = false): AssetIndexingSession
    {
        $indexer = Craft::$app->getAssetIndexer();
        $session = $indexer->startIndexingSession($volumeIds, listEmptyFolders: $listEmptyFolders);

        while (!$session->actionRequired && !$session->forceStop) {
            $session = $indexer->processIndexSession($session);
        }

        self::assertTrue($session->actionRequired);

        return $session;
    }
}
