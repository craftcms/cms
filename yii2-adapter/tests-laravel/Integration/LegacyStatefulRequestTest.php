<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\User\Models\User;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Override;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function (): void {
    // Laravel skips CSRF verification while running unit tests in the console.
    $this->runningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $this->originalRunningInConsole = $this->runningInConsole->getValue(app());
    $this->runningInConsole->setValue(app(), false);

    Cms::config()->security->statefulDomains = ['spa.example.com'];

    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'api' => StatefulRequestTestController::class,
        ],
    ]);

    $this->withSession(['_token' => 'csrf']);
    $this->actingAs(User::factory()->create());
});

afterEach(function (): void {
    $this->runningInConsole->setValue(app(), $this->originalRunningInConsole);
    Cms::config()->security->statefulDomains = [];
});

it('authenticates requests from stateful domains with the session', function (array $headers, bool $stateful): void {
    $this->withHeaders($headers)
        ->postJson('/actions/test-plugin/api/handle')
        ->assertOk()
        ->assertJson(['stateful' => $stateful]);
})->with([
    'CSRF token from a stateful domain' => [['Origin' => 'https://spa.example.com', 'X-CSRF-TOKEN' => 'csrf'], true],
    'bearer token from a stateful domain' => [['Origin' => 'https://spa.example.com', 'Authorization' => 'Bearer token'], false],
    'other domain' => [['Origin' => 'https://evil.example.com'], false],
]);

it('validates the CSRF token of requests that authenticate with the session', function (): void {
    $this->withHeaders(['Origin' => 'https://spa.example.com', 'X-CSRF-TOKEN' => 'wrong'])
        ->postJson('/actions/test-plugin/api/handle')
        ->assertStatus(400);
});

class StatefulRequestTestController extends \craft\web\Controller
{
    #[Override]
    public $enableCsrfValidation = false;

    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function actionHandle(): \yii\web\Response
    {
        return $this->asJson(['stateful' => $this->authenticateStatefulRequest()]);
    }
}
