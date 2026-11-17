<?php

declare(strict_types=1);

use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use yii\base\Event as YiiEvent;
use yii\base\Module;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    $this->runningInConsole = new ReflectionProperty(app(), 'isRunningInConsole');
    $this->originalRunningInConsole = $this->runningInConsole->getValue(app());
    $this->runningInConsole->setValue(app(), false);

    Craft::$app->setModule('test-plugin', [
        'class' => Module::class,
        'controllerMap' => [
            'sitemaps' => SitemapUrlRuleTestController::class,
        ],
    ]);
});

afterEach(function(): void {
    $this->runningInConsole->setValue(app(), $this->originalRunningInConsole);

    YiiEvent::off(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES);
});

it('serves core’s sitemap index when no plugin URL rule answers', function(): void {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
        ->assertSee('<sitemapindex', false);
});

it('lets a plugin URL rule for sitemap.xml answer instead of core', function(): void {
    YiiEvent::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
        $event->rules['sitemap.xml'] = 'test-plugin/sitemaps/index';
    });

    $this->get('/sitemap.xml')->assertOk()->assertSeeText('From the plugin');
});

class SitemapUrlRuleTestController extends \craft\web\Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionIndex(): string
    {
        return 'From the plugin';
    }
}
