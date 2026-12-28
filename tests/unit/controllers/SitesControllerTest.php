<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\Examples;
use Craft;
use craft\controllers\SitesController;
use craft\elements\User;
use craft\events\DeleteSiteEvent;
use craft\records\Site;
use craft\services\Sites;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use yii\base\Event;
use yii\web\BadRequestHttpException;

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

    #[Examples([])]
    #[Examples(['primary' => '0'])]
    public function testSavingThePrimarySiteKeepsItPrimary(array $params): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $controller = $this->siteController($params + [
            'siteId' => $site->id,
            'group' => $site->groupId,
            'name' => 'Updated site',
            'handle' => $site->handle,
            'language' => $site->language,
            'hasUrls' => $site->hasUrls,
            'baseUrl' => $site->getBaseUrl(false),
        ]);
        $controller->actionSaveSite();

        $record = Site::findOne($site->id);
        self::assertSame('Updated site', $record->name);
        self::assertTrue((bool)$record->primary);
    }

    public function testDeletePrimarySite(): void
    {
        $controller = $this->siteController(['id' => Craft::$app->getSites()->getPrimarySite()->id]);
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('You cannot delete the primary site.');
        $controller->actionDeleteSite();
    }

    public function testDeleteSiteStoppedByEvent(): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('testSite1');

        Event::on(Sites::class, Sites::EVENT_BEFORE_DELETE_SITE, function (DeleteSiteEvent $event): void {
            $event->isValid = false;
        });

        $controller = $this->siteController(['id' => $site->id]);
        self::assertTrue($controller->beforeAction($controller->createAction('delete-site')));
        $response = $controller->actionDeleteSite();

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Couldn’t delete “Test site 1”.', $response->data['message'] ?? null);
        self::assertNotNull(Craft::$app->getSites()->getSiteById($site->id, true));
    }

    private function siteController(array $params): SitesController
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams($params);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new SitesController('sites', Craft::$app);
        $controller->enableCsrfValidation = false;
        return $controller;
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
