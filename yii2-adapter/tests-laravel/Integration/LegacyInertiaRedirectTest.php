<?php

declare(strict_types=1);

use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use CraftCms\Cms\User\Models\User;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use yii\base\Event as YiiEvent;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    // The adapter only routes web requests to Yii outside the console.
    $this->runningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $this->originalRunningInConsole = $this->runningInConsole->getValue(app());
    $this->runningInConsole->setValue(app(), false);

    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => ['feeds' => InertiaRedirectTestController::class],
    ]);

    YiiEvent::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function (RegisterUrlRulesEvent $event): void {
        $event->rules['test-plugin/feeds/run'] = 'test-plugin/feeds/run';
    });
});

afterEach(function(): void {
    $this->runningInConsole->setValue(app(), $this->originalRunningInConsole);

    YiiEvent::off(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES);
});

// The control panel loads the page at `X-Redirect` when an Inertia visit gets HTML back, so it must point where the
// action redirects, not back to the action, which would run it again.
it('keeps a legacy action’s redirect for Inertia visits', function(): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin/test-plugin/feeds/run', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertHeader('X-Redirect', 'http://localhost/admin/test-plugin/feeds');
});

class InertiaRedirectTestController extends \craft\web\Controller
{
    public function actionRun(): \yii\web\Response
    {
        return $this->redirect('test-plugin/feeds');
    }
}
