<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\User\Models\User;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'model-response' => ModelResponseTestController::class,
        ],
    ]);

    ModelResponseTestController::$entryId = Entry::factory()->create()->id;
});

it('omits the edit URL from site model responses for users without control panel access', function(string $action): void {
    $this->actingAs(User::factory()->create());

    $this->postJson("/actions/test-plugin/model-response/$action")
        ->assertJsonPath('model.id', ModelResponseTestController::$entryId)
        ->assertJsonMissingPath('model.cpEditUrl');
})->with(['success', 'failure']);

it('includes the edit URL in site model responses for users with control panel access', function(string $action): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson("/actions/test-plugin/model-response/$action")
        ->assertJsonPath('model.id', ModelResponseTestController::$entryId)
        ->assertJsonPath('model.cpEditUrl', fn(?string $url): bool => $url !== null);
})->with(['success', 'failure']);

class ModelResponseTestController extends \craft\web\Controller
{
    public static int $entryId;

    #[\Override]
    public $enableCsrfValidation = false;

    public function actionSuccess(): \yii\web\Response
    {
        return $this->asModelSuccess($this->entry());
    }

    public function actionFailure(): ?\yii\web\Response
    {
        return $this->asModelFailure($this->entry());
    }

    private function entry(): EntryElement
    {
        return EntryElement::find()->id(self::$entryId)->status(null)->one();
    }
}
