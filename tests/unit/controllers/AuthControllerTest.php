<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Craft;
use craft\controllers\AuthController;
use craft\elements\User;
use craft\test\TestCase;
use UnitTester;
use yii\web\ForbiddenHttpException;

/**
 * Unit tests for AuthController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.8
 */
class AuthControllerTest extends TestCase
{
    protected UnitTester $tester;

    private ?User $user = null;
    private ?User $impersonator = null;
    private int $originalElevatedSessionDuration;
    private ?string $originalRequestMethod = null;

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;

        // Elevated sessions aren’t what’s being tested here
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $this->originalElevatedSessionDuration = $generalConfig->elevatedSessionDuration;
        $generalConfig->elevatedSessionDuration = 0;

        $this->user = new User([
            'active' => true,
            'username' => 'passkey-user',
            'email' => 'passkey-user@example.com',
        ]);
        $this->tester->saveElement($this->user);
        Craft::$app->getUser()->setIdentity($this->user);
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->setImpersonatorId(null);
        Craft::$app->getConfig()->getGeneral()->elevatedSessionDuration = $this->originalElevatedSessionDuration;
        if ($this->impersonator) {
            $this->tester->deleteElement($this->impersonator);
        }
        if ($this->user) {
            $this->tester->deleteElement($this->user);
        }
        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }
        parent::_after();
    }

    public function testPasskeyCreationOptions(): void
    {
        $this->prepareRequest([]);
        $response = $this->controller()->actionPasskeyCreationOptions();
        self::assertArrayHasKey('options', $response->data);
    }

    public function testPasskeyCreationOptionsWhileImpersonating(): void
    {
        $this->impersonate();
        $this->prepareRequest([]);
        $this->expectException(ForbiddenHttpException::class);
        $this->controller()->actionPasskeyCreationOptions();
    }

    public function testVerifyPasskeyCreationWhileImpersonating(): void
    {
        $this->impersonate();
        $this->prepareRequest(['credentials' => '{}']);
        $this->expectException(ForbiddenHttpException::class);
        $this->controller()->actionVerifyPasskeyCreation();
    }

    public function testPasskeyCreationWhileImpersonatingWithoutPermission(): void
    {
        // The impersonator lost the impersonateUsers permission after impersonation started
        $this->impersonator = new User([
            'active' => true,
            'username' => 'former-impersonator',
            'email' => 'former-impersonator@example.com',
        ]);
        $this->tester->saveElement($this->impersonator);
        Craft::$app->getUser()->setImpersonatorId($this->impersonator->id);
        self::assertNull(Craft::$app->getUser()->getImpersonator());

        $this->prepareRequest(['credentials' => '{}']);
        $this->expectException(ForbiddenHttpException::class);
        $this->controller()->actionVerifyPasskeyCreation();
    }

    private function impersonate(): void
    {
        $admin = User::find()->admin()->status(null)->one();
        self::assertNotNull($admin);
        Craft::$app->getUser()->setImpersonatorId($admin->id);
        self::assertNotNull(Craft::$app->getUser()->getImpersonator());
    }

    private function prepareRequest(array $bodyParams): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setBodyParams($bodyParams);
    }

    private function controller(): AuthController
    {
        return new AuthController('auth', Craft::$app);
    }
}
