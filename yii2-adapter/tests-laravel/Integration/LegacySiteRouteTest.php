<?php

declare(strict_types=1);

use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use CraftCms\Cms\Cms;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Contracts\Queue\Queue;
use Override;
use yii\base\Event as YiiEvent;
use yii\base\Module;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

uses(DatabaseTestCase::class);

beforeEach(function (): void {
    $this->runningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $this->originalRunningInConsole = $this->runningInConsole->getValue(app());
    $this->runningInConsole->setValue(app(), false);

    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'things' => SiteRouteTestController::class,
        ],
    ]);

    YiiEvent::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function (RegisterUrlRulesEvent $event): void {
        $event->rules['things/missing'] = 'test-plugin/things/missing';
        $event->rules['things/forbidden'] = 'test-plugin/things/forbidden';
        $event->rules['things/raw'] = 'test-plugin/things/raw';
        $event->rules['things/html'] = 'test-plugin/things/html';
    });
});

afterEach(function (): void {
    $this->runningInConsole->setValue(app(), $this->originalRunningInConsole);

    YiiEvent::off(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES);
});

it('preserves the status of Yii HTTP exceptions thrown by site route actions', function (string $path, int $status): void {
    $this->get($path)->assertStatus($status);
})->with([
    'not found' => ['/things/missing', 404],
    'forbidden' => ['/things/forbidden', 403],
]);

it('leaves untyped raw content alone when jobs are waiting', function (): void {
    Cms::config()->queue->runAutomatically(true);
    $this->mock(Queue::class)->allows('size')->andReturn(1);

    $this->get('/things/raw')->assertOk()->assertContent('raw payload');
});

it('adds the queue runner once to HTML returned by a Yii action', function (): void {
    Cms::config()->queue->runAutomatically(true);
    $this->mock(Queue::class)->allows('size')->andReturn(1);

    $response = $this->get('/things/html')->assertOk()->assertSee('Page');
    expect(substr_count($response->getContent(), 'queue\\/run'))->toBe(1);
});

class SiteRouteTestController extends \craft\web\Controller
{
    #[Override]
    protected array|bool|int $allowAnonymous = true;

    public function actionRaw(): Response
    {
        return $this->asRaw('raw payload');
    }

    public function actionHtml(): string
    {
        return '<html><body>Page</body></html>';
    }

    public function actionMissing(): never
    {
        throw new NotFoundHttpException();
    }

    public function actionForbidden(): never
    {
        throw new ForbiddenHttpException();
    }
}
