<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\UtilitiesController;
use craft\db\MigrationManager;
use craft\test\TestCase;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Unit tests for UtilitiesController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class UtilitiesControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;
    private ?MigrationManager $originalContentMigrator = null;

    public function testDbBackupRejectsGetRequests(): void
    {
        $backupPath = Craft::$app->getPath()->getDbBackupPath();
        $filesBefore = glob($backupPath . DIRECTORY_SEPARATOR . '*') ?: [];

        $_SERVER['REQUEST_METHOD'] = 'GET';
        Craft::$app->getRequest()->setBodyParams([]);

        $controller = new UtilitiesController('utilities', Craft::$app);

        try {
            $controller->actionDbBackupPerformAction();
            self::fail('UtilitiesController::actionDbBackupPerformAction() accepted a GET request.');
        } catch (MethodNotAllowedHttpException) {
        }

        self::assertSame($filesBefore, glob($backupPath . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    public function testApplyNewMigrationsRejectsGetRequests(): void
    {
        $ran = $this->stubContentMigrator();

        $_SERVER['REQUEST_METHOD'] = 'GET';
        Craft::$app->getRequest()->setBodyParams([]);

        $controller = new UtilitiesController('utilities', Craft::$app);

        try {
            $controller->actionApplyNewMigrations();
            self::fail('UtilitiesController::actionApplyNewMigrations() accepted a GET request.');
        } catch (MethodNotAllowedHttpException) {
        }

        self::assertFalse($ran->value);
    }

    public function testApplyNewMigrationsAcceptsPostRequests(): void
    {
        $ran = $this->stubContentMigrator();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams([]);

        $controller = new UtilitiesController('utilities', Craft::$app);
        $response = $controller->actionApplyNewMigrations();

        self::assertInstanceOf(Response::class, $response);
        self::assertTrue($ran->value);
    }

    /**
     * Replaces the content migrator with one that only records whether `up()` was called.
     */
    private function stubContentMigrator(): object
    {
        $ran = (object)['value' => false];
        $this->originalContentMigrator = Craft::$app->getContentMigrator();
        Craft::$app->set('contentMigrator', $this->make(MigrationManager::class, [
            'up' => function () use ($ran): void {
                $ran->value = true;
            },
        ]));

        return $ran;
    }

    protected function _before(): void
    {
        parent::_before();

        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    }

    protected function _after(): void
    {
        if ($this->originalContentMigrator !== null) {
            Craft::$app->set('contentMigrator', $this->originalContentMigrator);
            $this->originalContentMigrator = null;
        }

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }
}
