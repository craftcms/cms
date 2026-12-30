<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\User;
use craft\test\TestCase;
use craft\web\Application;
use ReflectionMethod;
use yii\web\UnauthorizedHttpException;

/**
 * Unit tests for the web application
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class ApplicationTest extends TestCase
{
    private array $originalServer;

    protected function _before(): void
    {
        parent::_before();
        $this->originalServer = $_SERVER;
        Craft::$app->getConfig()->getGeneral()->enableBasicHttpAuth = true;
    }

    protected function _after(): void
    {
        $_SERVER = $this->originalServer;
        Craft::$app->getConfig()->getGeneral()->enableBasicHttpAuth = false;
        Craft::$app->getUser()->setIdentity(null);
        parent::_after();
    }

    #[DataProvider('usernames')]
    public function testBasicHttpAuth(string $username): void
    {
        $user = new User([
            'username' => $username,
            'email' => 'basic-auth@example.com',
            'newPassword' => 'a-long-password',
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user));

        $this->_authenticate($username, 'a-long-password');
        self::assertSame($user->id, Craft::$app->getUser()->getId());
    }

    public static function usernames(): array
    {
        return [
            ['foo'],
            ['or'],
            ['not'],
        ];
    }

    #[DataProvider('invalidUsernames')]
    public function testBasicHttpAuthWithInvalidUsername(string $username): void
    {
        $this->expectException(UnauthorizedHttpException::class);
        $this->_authenticate($username, 'a-long-password');
    }

    public static function invalidUsernames(): array
    {
        return [
            ['*'],
            [':notempty:'],
            ['not foo'],
        ];
    }

    private function _authenticate(string $username, string $password): void
    {
        $_SERVER['PHP_AUTH_USER'] = $username;
        $_SERVER['PHP_AUTH_PW'] = $password;
        (new ReflectionMethod(Application::class, 'authenticate'))->invoke(Craft::$app);
    }
}
