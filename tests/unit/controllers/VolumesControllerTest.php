<?php

declare(strict_types=1);

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\VolumesController;
use craft\test\TestCase;
use yii\web\BadRequestHttpException;

class VolumesControllerTest extends TestCase
{
    public function testSaveVolumeRejectsAListOfFilesystems(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams(['name' => 'Photos', 'handle' => 'photos', 'fsHandle' => ['local']]);

        try {
            $this->expectException(BadRequestHttpException::class);
            (new VolumesController('volumes', Craft::$app))->actionSaveVolume();
        } finally {
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
    }
}
