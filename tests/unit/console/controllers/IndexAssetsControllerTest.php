<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\console\controllers;

use Craft;
use craft\console\controllers\IndexAssetsController;
use craft\db\Table;
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\test\TestCase;
use crafttests\fixtures\VolumesFolderFixture;
use DateTime;

class IndexAssetsControllerTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['folders' => ['class' => VolumesFolderFixture::class]];
    }

    public function testResumedRunKeepsSkippedAssets(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/index-assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'indexAssetsTest', 'path' => $fsPath]));

        try {
            $volume->write('kept.txt', 'kept');
            $indexer = Craft::$app->getAssetIndexer();
            $session = $indexer->startIndexingSession([1000]);
            while (!$session->actionRequired && !$session->forceStop) {
                $session = $indexer->processIndexSession($session);
            }
            Db::update(Table::ASSETS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['volumeId' => 1000]);

            $controller = new IndexAssetsController('index-assets', Craft::$app, [
                'interactive' => false,
                'deleteMissingAssets' => true,
            ]);
            ob_start();
            try {
                $controller->actionOne($volume->handle, 1);
            } finally {
                ob_end_clean();
            }

            self::assertNotNull(Asset::find()->volumeId(1000)->filename('kept.txt')->one());
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }

    public function testRunStartingPastTheListingsCleansUp(): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById(1000);
        $fsPath = Craft::$app->getPath()->getTempPath() . '/index-assets-test-' . StringHelper::randomString(6);
        $volume->setFs(new Local(['handle' => 'indexAssetsTest', 'path' => $fsPath]));

        try {
            $volume->write('gone.txt', 'gone');
            $indexer = Craft::$app->getAssetIndexer();
            $session = $indexer->startIndexingSession([1000]);
            while (!$session->actionRequired && !$session->forceStop) {
                $session = $indexer->processIndexSession($session);
            }
            self::assertNotNull(Asset::find()->volumeId(1000)->filename('gone.txt')->one());
            $volume->deleteFile('gone.txt');
            Db::update(Table::ASSETS, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['volumeId' => 1000]);

            $controller = new IndexAssetsController('index-assets', Craft::$app, [
                'interactive' => false,
                'deleteMissingAssets' => true,
            ]);
            ob_start();
            try {
                $controller->actionOne($volume->handle, 1);
            } finally {
                ob_end_clean();
            }

            self::assertNull(Asset::find()->volumeId(1000)->filename('gone.txt')->one());
        } finally {
            FileHelper::removeDirectory($fsPath);
        }
    }
}
