<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\test\TestCase;
use craft\web\Application;
use craft\web\AssetManager;
use craft\web\Response;
use crafttests\unit\services\RecordingCommand;
use RuntimeException;

/**
 * Unit tests for the asset manager
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class AssetManagerTest extends TestCase
{
    private int $originalState;

    public function testStoresSourcePathsWithOneQuery(): void
    {
        $assetManager = $this->_createAssetManager();

        $statements = $this->_recordStatements(function () use ($assetManager): void {
            foreach (['base', 'db', 'helpers', 'base'] as $dir) {
                $assetManager->getPublishedUrl("@app/$dir");
            }
            self::assertSame([], $this->_resourcePathStatements(RecordingCommand::stopRecordingStatements()));
            Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
        });

        self::assertCount(1, $this->_selects($statements));
        self::assertCount(3, $this->_writes($statements));
        self::assertEqualsCanonicalizing(['@app/base', '@app/db', '@app/helpers'], array_values($this->_storedPaths()));

        // Nothing has changed, so the next request shouldn’t write anything
        $assetManager = $this->_createAssetManager();
        $statements = $this->_recordStatements(function () use ($assetManager): void {
            foreach (['base', 'db', 'helpers'] as $dir) {
                $assetManager->getPublishedUrl("@app/$dir");
            }
            Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
        });

        self::assertCount(1, $this->_selects($statements));
        self::assertSame([], $this->_writes($statements));
    }

    public function testStoresSourcePathsPublishedWhilePreparingResponse(): void
    {
        $assetManager = $this->_createAssetManager();
        $response = new Response();
        Craft::$app->state = Application::STATE_SENDING_RESPONSE;

        $statements = $this->_recordStatements(function () use ($assetManager, $response): void {
            foreach (['base', 'db', 'helpers'] as $dir) {
                $assetManager->getPublishedUrl("@app/$dir");
            }
            $response->trigger(Response::EVENT_AFTER_PREPARE);
        });

        self::assertCount(1, $this->_selects($statements));
        self::assertEqualsCanonicalizing(['@app/base', '@app/db', '@app/helpers'], array_values($this->_storedPaths()));

        // Anything published later should be stored once the response has been sent
        $assetManager->getPublishedUrl('@app/web');
        self::assertCount(3, $this->_storedPaths());
        $response->trigger(Response::EVENT_AFTER_SEND);
        self::assertCount(4, $this->_storedPaths());
    }

    public function testStoresSourcePathsImmediatelyAfterSendingResponse(): void
    {
        Craft::$app->state = Application::STATE_END;
        $this->_createAssetManager()->getPublishedUrl('@app/base');
        self::assertSame(['@app/base'], array_values($this->_storedPaths()));
    }

    public function testStoresSourcePathsIfAnotherCallbackFails(): void
    {
        $assetManager = $this->_createAssetManager();
        Craft::$app->onAfterRequest(fn (): never => throw new RuntimeException('Failed callback'));
        $assetManager->getPublishedUrl('@app/base');
        Craft::$app->state = Application::STATE_AFTER_REQUEST;

        try {
            Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
            self::fail('The exception should have been thrown.');
        } catch (RuntimeException) {
        }

        // The error page’s bundles
        $assetManager->getPublishedUrl('@app/db');
        self::assertEqualsCanonicalizing(['@app/base', '@app/db'], array_values($this->_storedPaths()));
    }

    public function testRestoresDeletedAndOutdatedSourcePaths(): void
    {
        $this->_publish(['@app/base', '@app/db']);
        $expected = $this->_storedPaths();
        self::assertCount(2, $expected);
        [$baseHash, $dbHash] = [array_search('@app/base', $expected, true), array_search('@app/db', $expected, true)];

        Db::delete(Table::RESOURCEPATHS, ['hash' => (string)$baseHash]);
        Db::update(Table::RESOURCEPATHS, ['path' => '@app/outdated'], ['hash' => (string)$dbHash], updateTimestamp: false);
        self::assertSame([$dbHash => '@app/outdated'], $this->_storedPaths());

        $this->_publish(['@app/base', '@app/db']);
        self::assertEqualsCanonicalizing($expected, $this->_storedPaths());
    }

    #[DataProvider('hashCallbackDataProvider')]
    public function testStoresSourcePathsWithHashCallback(string $hash): void
    {
        $config = ['hashCallback' => fn (string $path): string => $hash];

        $this->_publish(['@app/base'], $config);
        self::assertSame([$hash => '@app/base'], $this->_storedPaths());

        $statements = $this->_recordStatements(fn () => $this->_publish(['@app/base'], $config));
        self::assertSame([], $this->_writes($statements));
    }

    public static function hashCallbackDataProvider(): array
    {
        return [
            ['custom'],
            // PHP turns these into integers when they’re used as array keys
            ['12345678'],
        ];
    }

    public function testStoresOtherSourcePathsIfOneFails(): void
    {
        if (Craft::$app->getDb()->getIsPgsql()) {
            self::markTestSkipped('A failed statement aborts the transaction the test runs in.');
        }

        // The `path` column can’t hold more than 255 characters
        $tempPath = Craft::$app->getPath()->getTempPath() . '/' . StringHelper::randomString();
        $longPath = $tempPath . str_repeat('/' . str_repeat('x', 100), 3);
        FileHelper::createDirectory($longPath);

        try {
            $this->_publish([$longPath, '@app/base', '@app/db']);
        } finally {
            FileHelper::removeDirectory($tempPath);
        }

        self::assertEqualsCanonicalizing(['@app/base', '@app/db'], array_values($this->_storedPaths()));
    }

    public function testDoesNotStoreSourcePathsWhenDisabled(): void
    {
        $this->_publish(['@app/base'], ['cacheSourcePaths' => false]);
        self::assertSame([], $this->_storedPaths());
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalState = Craft::$app->state;
        Db::delete(Table::RESOURCEPATHS);
    }

    protected function _after(): void
    {
        Craft::$app->state = $this->originalState;
        parent::_after();
    }

    /**
     * Publishes the given paths within a single request.
     *
     * @param string[] $paths
     */
    private function _publish(array $paths, array $config = []): void
    {
        $assetManager = $this->_createAssetManager($config);
        foreach ($paths as $path) {
            $assetManager->getPublishedUrl($path);
        }
        Craft::$app->trigger(Application::EVENT_AFTER_REQUEST);
    }

    private function _createAssetManager(array $config = []): AssetManager
    {
        return Craft::createObject($config + [
            'basePath' => Craft::$app->getPath()->getTempPath(),
        ] + App::assetManagerConfig());
    }

    /**
     * @return array<array-key,string>
     * @phpstan-impure
     */
    private function _storedPaths(): array
    {
        return (new Query())
            ->select(['hash', 'path'])
            ->from([Table::RESOURCEPATHS])
            ->pairs();
    }

    /**
     * Records the SQL of every statement on the `resourcepaths` table within the callback.
     *
     * @return string[]
     */
    private function _recordStatements(callable $callback): array
    {
        $db = Craft::$app->getDb();
        $oldCommandClass = $db->commandClass;
        $db->commandClass = RecordingCommand::class;
        RecordingCommand::startRecording();

        try {
            $callback();
        } finally {
            $db->commandClass = $oldCommandClass;
        }

        return $this->_resourcePathStatements(RecordingCommand::stopRecordingStatements());
    }

    /**
     * @param string[] $statements
     * @return string[]
     */
    private function _resourcePathStatements(array $statements): array
    {
        $table = Craft::$app->getDb()->getSchema()->getRawTableName(Table::RESOURCEPATHS);
        return array_values(array_filter(
            $statements,
            fn (string $sql): bool => (bool)preg_match(sprintf('/(FROM|INTO)\s+[`"]%s[`"]/i', preg_quote($table, '/')), $sql),
        ));
    }

    /**
     * @param string[] $statements
     * @return string[]
     */
    private function _selects(array $statements): array
    {
        return array_values(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'SELECT')));
    }

    /**
     * @param string[] $statements
     * @return string[]
     */
    private function _writes(array $statements): array
    {
        return array_values(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'INSERT')));
    }
}
