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
use craft\services\Gql;
use craft\test\TestCase;
use craft\web\TemplateResponseBehavior;
use DateTime;
use DateTimeZone;
use ReflectionProperty;

/**
 * Unit tests for GraphqlController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class GraphqlControllerTest extends TestCase
{
    private const UNREADABLE_DATE = ['date' => 'not a date', 'time' => '', 'timezone' => 'America/New_York'];
    private const BLANK_DATE = ['date' => '', 'time' => '', 'timezone' => 'America/New_York'];

    private ?string $originalRequestMethod = null;
    private mixed $originalElevatedSessionDuration = null;

    public function testSaveTokenRejectsUnreadableExpiryDate(): void
    {
        $token = $this->createToken('Expiring token', 'expiring-token');

        // PHP considers '0' empty, but it isn't a blank date
        foreach ([['not a date', ''], ['0', ''], ['0', '12:00'], ['2030-01-01', '0']] as [$date, $time]) {
            $expiryDate = ['date' => $date, 'time' => $time, 'timezone' => 'America/New_York'];
            $response = $this->runAction('save-token', [
                'tokenId' => $token->id,
                'name' => 'Renamed token',
                'enabled' => '1',
                'expiryDate' => $expiryDate,
            ]);

            self::assertNull($response);
            self::assertNotEmpty(Craft::$app->getUrlManager()->getRouteParams()['token']->getErrors('expiryDate'));
            self::assertSame(
                ['name' => 'Expiring token', 'expiryDate' => '2030-12-31 12:00:00'],
                (new Query())->select(['name', 'expiryDate'])->from(Table::GQLTOKENS)->where(['id' => $token->id])->one(),
            );
        }

        $this->runAction('save-token', [
            'tokenId' => $token->id,
            'name' => 'Expiring token',
            'enabled' => '1',
            'expiryDate' => self::BLANK_DATE,
        ]);

        self::assertNull($this->tokenExpiryDate($token->id));
    }

    public function testNewTokenKeepsItsAccessTokenAfterFailingValidation(): void
    {
        $this->runAction('save-token', [
            'name' => 'New token',
            'accessToken' => 'new-token',
            'enabled' => '1',
            'expiryDate' => self::UNREADABLE_DATE,
        ]);

        $token = Craft::$app->getUrlManager()->getRouteParams()['token'];
        $controller = new GraphqlController('graphql', Craft::$app);
        $response = $controller->actionEditToken(token: $token);

        $behavior = $response->getBehavior(TemplateResponseBehavior::NAME);
        self::assertInstanceOf(TemplateResponseBehavior::class, $behavior);
        self::assertSame('new-token', $behavior->variables['accessToken']);
    }

    public function testSavePublicSchemaRejectsUnreadableExpiryDate(): void
    {
        $gqlService = Craft::$app->getGql();
        $publicToken = $gqlService->getPublicToken();
        $publicToken->expiryDate = new DateTime('2030-12-31 12:00:00', new DateTimeZone('UTC'));
        self::assertTrue($gqlService->saveToken($publicToken));
        $schema = $gqlService->getPublicSchema();
        $storedScope = $this->schemaScope($schema->id);

        $response = $this->runAction('save-public-schema', [
            'permissions' => ['usergroups.everyone:read'],
            'enabled' => '1',
            'expiryDate' => self::UNREADABLE_DATE,
        ]);

        self::assertNull($response);
        self::assertNotEmpty(Craft::$app->getUrlManager()->getRouteParams()['token']->getErrors('expiryDate'));
        self::assertSame('2030-12-31 12:00:00', $this->tokenExpiryDate($publicToken->id));
        self::assertSame($storedScope, $this->schemaScope($schema->id));

        $this->runAction('save-public-schema', [
            'permissions' => $schema->scope,
            'enabled' => '1',
            'expiryDate' => self::BLANK_DATE,
        ]);

        self::assertNull($this->tokenExpiryDate($publicToken->id));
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

    private function createToken(string $name, string $accessToken): GqlToken
    {
        $token = new GqlToken([
            'name' => $name,
            'accessToken' => $accessToken,
            'enabled' => true,
            'expiryDate' => new DateTime('2030-12-31 12:00:00', new DateTimeZone('UTC')),
        ]);
        self::assertTrue(Craft::$app->getGql()->saveToken($token));

        return $token;
    }

    private function tokenExpiryDate(int $tokenId): ?string
    {
        return (new Query())->select('expiryDate')->from(Table::GQLTOKENS)->where(['id' => $tokenId])->scalar();
    }

    private function schemaScope(int $schemaId): ?string
    {
        return (new Query())->select('scope')->from(Table::GQLSCHEMAS)->where(['id' => $schemaId])->scalar();
    }

    private function runAction(string $actionId, array $bodyParams): mixed
    {
        // Each action runs as a new request, which loads the public token afresh
        (new ReflectionProperty(Gql::class, '_publicToken'))->setValue(Craft::$app->getGql(), null);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->setBodyParams($bodyParams);

        $controller = new GraphqlController('graphql', Craft::$app);
        $controller->enableCsrfValidation = false;
        $action = $controller->createAction($actionId);
        self::assertTrue($controller->beforeAction($action));

        return $action->runWithParams([]);
    }
}
