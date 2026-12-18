<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\SitesController;
use craft\elements\User;
use craft\events\DeleteSiteEvent;
use craft\services\Sites;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use yii\base\Event;

/**
 * Unit tests for SitesController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class SitesControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    public function testDeleteSiteStoppedByEvent(): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('testSite1');

        Event::on(Sites::class, Sites::EVENT_BEFORE_DELETE_SITE, function (DeleteSiteEvent $event): void {
            $event->isValid = false;
        });

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams(['id' => $site->id]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new SitesController('sites', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('delete-site')));
        $response = $controller->actionDeleteSite();

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Couldn’t delete “Test site 1”.', $response->data['message'] ?? null);
        self::assertNotNull(Craft::$app->getSites()->getSiteById($site->id, true));
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Event::off(Sites::class, Sites::EVENT_BEFORE_DELETE_SITE);
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }
}
