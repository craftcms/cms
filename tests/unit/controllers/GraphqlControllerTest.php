<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\GraphqlController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\models\GqlToken;
use craft\test\TestCase;
use DateTime;
use DateTimeZone;

/**
 * Unit tests for GraphqlController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class GraphqlControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;
    private mixed $originalElevatedSessionDuration = null;

    public function testSaveTokenRejectsUnreadableExpiryDate(): void
    {
        $gqlService = Craft::$app->getGql();
        $token = new GqlToken([
            'name' => 'Expiring token',
            'accessToken' => 'expiring-token',
            'enabled' => true,
            'expiryDate' => new DateTime('2030-12-31 12:00:00', new DateTimeZone('UTC')),
        ]);
        self::assertTrue($gqlService->saveToken($token));

        $response = $this->saveToken([
            'tokenId' => $token->id,
            'name' => 'Renamed token',
            'enabled' => '1',
            'expiryDate' => ['date' => 'not a date', 'time' => '', 'timezone' => 'America/New_York'],
        ]);

        self::assertNull($response);
        self::assertNotEmpty(Craft::$app->getUrlManager()->getRouteParams()['token']->getErrors('expiryDate'));
        self::assertSame(
            ['name' => 'Expiring token', 'expiryDate' => '2030-12-31 12:00:00'],
            (new Query())->select(['name', 'expiryDate'])->from(Table::GQLTOKENS)->where(['id' => $token->id])->one(),
        );

        $this->saveToken([
            'tokenId' => $token->id,
            'name' => 'Expiring token',
            'enabled' => '1',
            'expiryDate' => ['date' => '', 'time' => '', 'timezone' => 'America/New_York'],
        ]);

        self::assertNull((new Query())->select('expiryDate')->from(Table::GQLTOKENS)->where(['id' => $token->id])->scalar());
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->originalElevatedSessionDuration = Craft::$app->getConfig()->getGeneral()->elevatedSessionDuration;
        Craft::$app->getConfig()->getGeneral()->elevatedSessionDuration = 0;
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->logout(false);
        Craft::$app->getRequest()->setIsCpRequest(null);
        Craft::$app->getConfig()->getGeneral()->elevatedSessionDuration = $this->originalElevatedSessionDuration;
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    private function saveToken(array $bodyParams): mixed
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams($bodyParams);

        $controller = new GraphqlController('graphql', Craft::$app);
        $controller->enableCsrfValidation = false;
        self::assertTrue($controller->beforeAction($controller->createAction('save-token')));

        return $controller->actionSaveToken();
    }
}
