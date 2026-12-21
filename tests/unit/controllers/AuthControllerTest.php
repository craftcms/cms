<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\auth\methods\TOTP;
use craft\controllers\AuthController;
use craft\elements\User;
use craft\test\TestCase;
use yii\web\BadRequestHttpException;

/**
 * Unit tests for AuthController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class AuthControllerTest extends TestCase
{
    private ?string $originalRequestMethod = null;

    #[DataProvider('arrayCodeDataProvider')]
    public function testArrayCode(string $action): void
    {
        $user = User::find()->admin()->one();
        self::assertNotNull($user);
        $authService = Craft::$app->getAuth();
        $authService->setUser($user);
        Craft::$app->getSession()->set($authService->getMethod(TOTP::class, $user)->secretParam, 'JBSWY3DPEHPK3PXP');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams(['code' => ['x']]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new AuthController('auth', Craft::$app);
        $this->expectException(BadRequestHttpException::class);
        $controller->$action();
    }

    public static function arrayCodeDataProvider(): array
    {
        return [
            'verify-totp' => ['actionVerifyTotp'],
            'verify-recovery-code' => ['actionVerifyRecoveryCode'],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    }

    protected function _after(): void
    {
        Craft::$app->getAuth()->setUser(null);

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }
}
