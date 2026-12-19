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
            'mapped' => HyphenatedMappedActionTestController::class,
            'filtered' => HyphenatedFilteredActionTestController::class,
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

it('resolves a hyphenated default action', function(): void {
    $this->get('/actions/test-plugin/steps')
        ->assertOk()
        ->assertSee('ran step2');
});

it('keeps an allowAnonymous key with the mapped action that uses it', function(): void {
    $this->get('/actions/test-plugin/mapped/step-2')->assertOk()->assertSee('ran mapped');
});

it('doesn’t apply a mapped action’s allowAnonymous key to an inline action', function(): void {
    $this->get('/actions/test-plugin/mapped/step2')->assertForbidden();
});

it('doesn’t resolve a hyphenated ID that an action filter treats differently', function(): void {
    $this->get('/actions/test-plugin/filtered/step-2')->assertNotFound();
});

it('resolves hyphenated IDs that action filters treat alike', function(): void {
    $this->get('/actions/test-plugin/filtered/step-3')->assertOk()->assertSee('ran step3');
});

class HyphenatedActionIdTestController extends \craft\web\Controller
{
    public $defaultAction = 'step-2';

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

class HyphenatedMappedActionTestController extends \craft\web\Controller
{
    protected array|bool|int $allowAnonymous = ['step-2'];

    public function actions(): array
    {
        return ['step-2' => HyphenatedMappedTestAction::class];
    }

    public function actionStep2(): string
    {
        return 'ran inline';
    }
}

class HyphenatedMappedTestAction extends \yii\base\Action
{
    public function run(): string
    {
        return 'ran mapped';
    }
}

class HyphenatedFilteredActionTestController extends \craft\web\Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function behaviors(): array
    {
        return [['class' => \yii\filters\AccessControl::class, 'only' => ['step-2'], 'rules' => []]];
    }

    public function actionStep2(): string
    {
        return 'ran step2';
    }

    public function actionStep3(): string
    {
        return 'ran step3';
    }
}
