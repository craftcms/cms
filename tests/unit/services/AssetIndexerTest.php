<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Table;
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\models\AssetIndexingSession;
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

    /**
     * @dataProvider scannedPathProvider
     */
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
        $indexer = Craft::$app->getAssetIndexer();
        $session = $indexer->startIndexingSession([1000]);

        while (!$session->actionRequired && !$session->forceStop) {
            $session = $indexer->processIndexSession($session);
        }

        self::assertTrue($session->actionRequired);

        return $session;
    }
}
