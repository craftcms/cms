<?php

declare(strict_types=1);

use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'steps' => HyphenatedActionIdTestController::class,
        ],
    ]);
});

// Yii 2.0.56 returns 404 for action IDs with a hyphen before a digit or underscore. Craft still resolves them, under the
// ID Yii accepts, so access checks see the same ID for either form.
it('resolves hyphenated action IDs under the ID Yii accepts', function(string $id): void {
    $this->get("/actions/test-plugin/steps/$id")
        ->assertOk()
        ->assertSee('ran step2');
})->with(['step-2', 'step2']);

it('applies the same access checks to both forms of an action ID', function(string $id): void {
    $this->get("/actions/test-plugin/steps/$id")->assertForbidden();
})->with(['test-_1', 'test_1']);

class HyphenatedActionIdTestController extends \craft\web\Controller
{
    protected array|bool|int $allowAnonymous = ['step-2'];

    public function actionStep2(): string
    {
        return "ran {$this->action->id}";
    }

    public function actionTest_1(): string
    {
        return "ran {$this->action->id}";
    }
}
