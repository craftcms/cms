<?php

declare(strict_types=1);

use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Http\Request as IlluminateRequest;
use yii\base\BaseObject;
use yii\base\Event as YiiEvent;
use yii\web\UrlRuleInterface;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    $this->runningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $this->originalRunningInConsole = $this->runningInConsole->getValue(app());
    $this->runningInConsole->setValue(app(), false);
});

afterEach(function(): void {
    $this->runningInConsole->setValue(app(), $this->originalRunningInConsole);

    YiiEvent::off(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES);
    $_GET = [];
});

it('forbids requesting template routes as actions', function(): void {
    $_GET = [
        'template' => '_special/email',
        'variables' => ['language' => 'en', 'body' => 'injected-body-marker'],
    ];

    $this->get('/actions/templates/render?' . http_build_query($_GET))
        ->assertForbidden()
        ->assertDontSee('injected-body-marker');
});

it('only takes template route variables from the route', function(): void {
    YiiEvent::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event): void {
        $event->rules[] = new TemplateRouteVariablesTestUrlRule();
    });

    $_GET = ['variables' => ['name' => 'injected-name']];
    app()->instance('request', IlluminateRequest::create('/route-variables', 'GET', $_GET));

    $request = Craft::createObject(\craft\helpers\App::webRequestConfig());
    [$route, $params] = $request->resolve();

    expect($route)->toBe('templates/render')
        ->and($params['template'])->toBe('route-variables')
        ->and($params['variables'])->toBe([]);
});

class TemplateRouteVariablesTestUrlRule extends BaseObject implements UrlRuleInterface
{
    public function parseRequest($manager, $request): array|false
    {
        return $request->getPathInfo() === 'route-variables'
            ? ['templates/render', ['template' => 'route-variables']]
            : false;
    }

    public function createUrl($manager, $route, $params): string|false
    {
        return false;
    }
}
