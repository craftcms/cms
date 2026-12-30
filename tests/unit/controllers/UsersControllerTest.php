<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\controllers;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\controllers\UsersController;
use craft\elements\Address;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\errors\ImageException;
use craft\helpers\Db;
use craft\mail\Message;
use craft\models\UserGroup;
use craft\records\Authenticator as AuthenticatorRecord;
use craft\records\User as UserRecord;
use craft\test\TestCase;
use DateTime;
use UnitTester;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Unit tests for UsersController
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.11.4
 */
class UsersControllerTest extends TestCase
{
    private const EMAIL = 'registrant@example.com';

    protected UnitTester $tester;

    private array $originalUserSettings;
    private bool $originalDeferPassword;
    private bool $originalAutoLogin;
    private bool $originalRequireUserAgentAndIp;
    private bool $originalPreventUserEnumeration;
    private mixed $originalCooldownDuration;
    private ?string $originalRequestMethod = null;
    private int $originalElevatedSessionDuration;

    /**
     * @var User[]
     */
    private array $users = [];

    /**
     * @var UserGroup[]
     */
    private array $groups = [];

    #[DataProvider('publicRegistrationDataProvider')]
    public function testPublicRegistration(
        bool $deactivateByDefault,
        bool $requireEmailVerification,
        bool $deferPassword,
        string $expectedStatus,
        ?string $expectedLink,
        bool $expectLoggedIn,
    ): void {
        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'deactivateByDefault' => $deactivateByDefault,
            'requireEmailVerification' => $requireEmailVerification,
        ]);

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->deferPublicRegistrationPassword = $deferPassword;
        $generalConfig->autoLoginAfterAccountActivation = true;
        // Test requests don't have a user agent or IP
        $generalConfig->requireUserAgentAndIpForSession = false;

        $params = [
            'username' => 'registrant',
            'email' => self::EMAIL,
        ];
        if (!$deferPassword) {
            $params['password'] = 'SuperSecret123!';
        }

        $response = $this->saveUser($params);
        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        $user = User::find()
            ->email(self::EMAIL)
            ->status(null)
            ->addSelect(['users.password'])
            ->one();

        self::assertNotNull($user, 'The user was saved.');
        self::assertSame(self::EMAIL, $user->email);
        self::assertSame($deferPassword, $user->password === null);
        self::assertSame($expectedStatus, $user->getStatus());

        // Activated users shouldn't have a lingering unverified email
        if ($expectedStatus === User::STATUS_ACTIVE) {
            self::assertNull($user->unverifiedEmail);
        }

        $emails = $this->tester->grabSentEmails();
        if ($expectedLink === null) {
            self::assertEmpty($emails, 'No activation email was sent.');
        } else {
            self::assertCount(1, $emails);
            /** @var Message $email */
            $email = $emails[0];
            self::assertSame('account_activation', $email->key);
            self::assertSame([self::EMAIL], array_keys($email->getTo()));
            self::assertStringContainsString($expectedLink, urldecode($email->variables['link']));
        }

        $identity = Craft::$app->getUser()->getIdentity();
        if ($expectLoggedIn) {
            self::assertNotNull($identity, 'The user was logged in.');
            self::assertSame($user->id, $identity->id);
        } else {
            self::assertNull($identity, 'The user was not logged in.');
        }
    }

    public static function publicRegistrationDataProvider(): array
    {
        return [
            // deactivateByDefault, requireEmailVerification, deferPassword, status, link, logged in
            'verification required' => [false, true, false, User::STATUS_PENDING, 'verifyemail?code=', false],
            'verification required, deferred password' => [false, true, true, User::STATUS_PENDING, 'setpassword?code=', false],
            'no verification' => [false, false, false, User::STATUS_ACTIVE, null, true],
            // https://github.com/craftcms/cms/issues/19610
            'no verification, deferred password' => [false, false, true, User::STATUS_ACTIVE, 'setpassword?code=', true],
            'deactivated, verification required' => [true, true, false, User::STATUS_INACTIVE, null, false],
            'deactivated, verification required, deferred password' => [true, true, true, User::STATUS_INACTIVE, null, false],
            'deactivated, no verification' => [true, false, false, User::STATUS_INACTIVE, null, false],
            'deactivated, no verification, deferred password' => [true, false, true, User::STATUS_INACTIVE, null, false],
        ];
    }

    public function testFailedPublicRegistrationDoesNotExposeOrModifyInactiveUser(): void
    {
        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => true,
        ]);

        $existingUser = $this->createInactiveUser();
        Craft::$app->getUserPermissions()->saveUserPermissions($existingUser->id, ['accesscp']);
        $group = $this->createGroup('staff', ['accesscp']);
        Craft::$app->getUsers()->assignUserToGroups($existingUser->id, [$group->id]);

        $response = $this->saveUser([
            'username' => 'registrant',
            'email' => self::EMAIL,
            'password' => 'x',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertArrayHasKey('password', $response->data['errors']);
        self::assertNull($response->data['user']['id']);
        self::assertStringNotContainsString('Existing', (string)json_encode($response->data));
        self::assertSame(['accesscp'], Craft::$app->getUserPermissions()->getPermissionsByUserId($existingUser->id));
        self::assertSame([$group->id], $this->getGroupIds($existingUser->id));
    }

    public function testPublicRegistrationResetsInactiveUserPermissions(): void
    {
        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => true,
        ]);

        $existingUser = $this->createInactiveUser();
        Craft::$app->getUserPermissions()->saveUserPermissions($existingUser->id, ['accesscp']);

        $response = $this->saveUser([
            'username' => 'registrant',
            'email' => self::EMAIL,
            'password' => 'SuperSecret123!',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertStringNotContainsString('Existing', (string)json_encode($response->data));
        self::assertSame([], Craft::$app->getUserPermissions()->getPermissionsByUserId($existingUser->id));
    }

    #[DataProvider('inactiveUserGroupsDataProvider')]
    public function testPublicRegistrationResetsInactiveUserGroups(bool $requireEmailVerification, bool $useDefaultGroup): void
    {
        $staffGroup = $this->createGroup('staff', ['accesscp']);
        $defaultGroup = $useDefaultGroup ? $this->createGroup('members', []) : null;

        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => $requireEmailVerification,
            'deactivateByDefault' => false,
            'defaultGroup' => $defaultGroup?->uid,
        ]);
        Craft::$app->getConfig()->getGeneral()->requireUserAgentAndIpForSession = false;

        $existingUser = $this->createInactiveUser();
        Craft::$app->getUsers()->assignUserToGroups($existingUser->id, [$staffGroup->id]);

        $response = $this->saveUser([
            'username' => 'registrant',
            'email' => self::EMAIL,
            'password' => 'SuperSecret123!',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

        // The registration took over the existing account...
        $record = UserRecord::findOne($existingUser->id);
        self::assertSame('registrant', $record->username);

        // ...but not the groups it was in, only the default group (if any)
        self::assertSame($defaultGroup ? [$defaultGroup->id] : [], $this->getGroupIds($existingUser->id));
        self::assertFalse(Craft::$app->getUserPermissions()->doesUserHavePermission($existingUser->id, 'accesscp'));
    }

    public static function inactiveUserGroupsDataProvider(): array
    {
        return [
            // requireEmailVerification, useDefaultGroup
            'no verification, no default group' => [false, false],
            'no verification, default group' => [false, true],
            'verification required, no default group' => [true, false],
        ];
    }

    public function testPublicRegistrationResetsInactiveUserGroupsBeforePhotoProcessing(): void
    {
        $staffGroup = $this->createGroup('staff', ['accesscp']);

        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => false,
            'deactivateByDefault' => false,
        ]);
        Craft::$app->getConfig()->getGeneral()->requireUserAgentAndIpForSession = false;

        $existingUser = $this->createInactiveUser();
        Craft::$app->getUsers()->assignUserToGroups($existingUser->id, [$staffGroup->id]);

        // A photo that isn't an image makes photo processing throw after the account was saved and activated
        $thrown = false;
        try {
            $this->saveUser([
                'username' => 'registrant',
                'email' => self::EMAIL,
                'password' => 'SuperSecret123!',
                'photo' => [
                    'data' => 'data:text/plain;base64,bm90IGFuIGltYWdl',
                    'filename' => 'photo.txt',
                ],
            ]);
        } catch (ImageException) {
            $thrown = true;
        }
        self::assertTrue($thrown, 'Photo processing threw.');

        self::assertSame([], $this->getGroupIds($existingUser->id));
        Craft::$app->getUserPermissions()->reset();
        self::assertFalse(Craft::$app->getUserPermissions()->doesUserHavePermission($existingUser->id, 'accesscp'));
    }

    public function testPublicRegistrationAppliesDefaultGroupPermissionsToInactiveUser(): void
    {
        $staffGroup = $this->createGroup('staff', ['editusers']);
        $defaultGroup = $this->createGroup('members', ['accesscp']);

        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => false,
            'deactivateByDefault' => false,
            'defaultGroup' => $defaultGroup->uid,
        ]);
        Craft::$app->getConfig()->getGeneral()->requireUserAgentAndIpForSession = false;

        $existingUser = $this->createInactiveUser();
        Craft::$app->getUsers()->assignUserToGroups($existingUser->id, [$staffGroup->id]);

        $response = $this->saveUser([
            'username' => 'registrant',
            'email' => self::EMAIL,
            'password' => 'SuperSecret123!',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame([$defaultGroup->id], $this->getGroupIds($existingUser->id));

        // Checked in the same request, so stale cached permissions would fail this
        $permissions = Craft::$app->getUserPermissions();
        self::assertTrue($permissions->doesUserHavePermission($existingUser->id, 'accesscp'));
        self::assertFalse($permissions->doesUserHavePermission($existingUser->id, 'editusers'));
    }

    #[DataProvider('suspendedInactiveUserDataProvider')]
    public function testPublicRegistrationIgnoresSuspendedInactiveUser(bool $requireEmailVerification): void
    {
        $this->setUserSettings([
            'allowPublicRegistration' => true,
            'requireEmailVerification' => $requireEmailVerification,
        ]);

        $existingUser = $this->createInactiveUser(['suspended' => true]);

        $this->saveUser([
            'username' => 'registrant',
            'email' => self::EMAIL,
            'password' => 'SuperSecret123!',
        ]);

        // The registration must not take over the suspended account, so it can't be unsuspended by verifying it
        $record = UserRecord::findOne($existingUser->id);
        self::assertTrue((bool)$record->suspended);
        self::assertFalse((bool)$record->active);
        self::assertFalse((bool)$record->pending);
        self::assertNull($record->verificationCode);
        self::assertNull($record->password);
        self::assertSame('existing', $record->username);
    }

    public static function suspendedInactiveUserDataProvider(): array
    {
        return [
            'verification required' => [true],
            'no verification' => [false],
        ];
    }

    public function testSetPasswordUnlocksLockedUser(): void
    {
        // Even when locked users would otherwise need an admin to unlock them
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 0;

        $user = $this->createInactiveUser(['active' => true]);
        $record = UserRecord::findOne($user->id);
        $record->locked = true;
        $record->lockoutDate = Db::prepareDateForDb(new DateTime());
        $record->save();
        $code = Craft::$app->getUsers()->setVerificationCodeOnUser($user);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams([
            'code' => $code,
            'id' => $user->uid,
            'newPassword' => 'SuperSecret123!',
        ]);
        $request->getHeaders()->set('Accept', 'application/json');
        $response = (new UsersController('users', Craft::$app))->actionSetPassword();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        $record = UserRecord::findOne($user->id);
        self::assertFalse((bool)$record->locked);
        self::assertNull($record->lockoutDate);
    }

    public function testFailedPasskeyLoginIsPaddedWithPreventUserEnumeration(): void
    {
        Craft::$app->getConfig()->getGeneral()->preventUserEnumeration = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
        Craft::$app->getRequest()->getHeaders()->set('Accept', 'application/json');

        // No passkey request options in the session, so it fails before looking up a user
        $response = (new UsersController('users', Craft::$app))->actionLoginWithPasskey();
        $this->assertInstanceOf(\yii\web\Response::class, $response);

        self::assertSame(400, $response->getStatusCode());
        self::assertGreaterThanOrEqual(1.0, microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']);
    }

    #[DataProvider('verifyEmailPendingUserDataProvider')]
    public function testVerifyEmailOnlyActivatesUnsuspendedPendingUsers(bool $suspended, ?string $unverifiedEmail): void
    {
        $email = 'pending-' . self::EMAIL;
        $user = $this->createInactiveUser([
            'email' => $email,
            'pending' => true,
            'suspended' => $suspended,
            'unverifiedEmail' => $unverifiedEmail,
        ]);
        $this->users[] = $user;
        $code = Craft::$app->getUsers()->setVerificationCodeOnUser($user);

        $this->runAction('actionVerifyEmail', 'POST', [
            'uid' => $user->uid,
            'code' => $code,
        ]);

        $record = UserRecord::findOne($user->id);
        self::assertSame($suspended, (bool)$record->suspended);
        self::assertSame(!$suspended, (bool)$record->active);
        self::assertSame($suspended, (bool)$record->pending);
        self::assertSame($unverifiedEmail ?? $email, $record->email);
    }

    public static function verifyEmailPendingUserDataProvider(): array
    {
        return [
            'suspended' => [true, null],
            'suspended, unverified email' => [true, 'new-' . self::EMAIL],
            'not suspended' => [false, null],
            'not suspended, unverified email' => [false, 'new-' . self::EMAIL],
        ];
    }

    #[DataProvider('accountRecoveryChangesDataProvider')]
    public function testAccountRecoveryChangesForOtherUsers(bool $editorIsAdmin, bool $targetIsAdmin, bool $expectChanged): void
    {
        $editor = $this->createAccount('editor', $editorIsAdmin, ['accesscp', 'viewusers', 'editusers', 'administrateusers']);
        $target = $this->createAccount('target', $targetIsAdmin);
        Craft::$app->getUser()->setIdentity($editor);

        $this->saveUser([
            'userId' => $target->id,
            'email' => 'changed@example.com',
            'passwordResetRequired' => '1',
        ]);

        $target = User::find()->id($target->id)->status(null)->addSelect(['users.passwordResetRequired'])->one();
        self::assertSame($expectChanged ? 'changed@example.com' : 'target@example.com', $target->email);
        self::assertSame($expectChanged, $target->passwordResetRequired);
    }

    public static function accountRecoveryChangesDataProvider(): array
    {
        return [
            'non-admin editing a non-admin' => [false, false, true],
            'non-admin editing an admin' => [false, true, false],
            'admin editing an admin' => [true, true, true],
        ];
    }

    public function testElementSaveDoesNotLetNonAdminChangeAdminEmail(): void
    {
        $editor = $this->createAccount('editor', false, ['accesscp', 'viewusers', 'editusers', 'administrateusers']);
        $admin = $this->createAccount('target', true);
        $nonAdmin = $this->createAccount('other', false);
        Craft::$app->getUser()->setIdentity($editor);

        $admin->setAttributesFromRequest(['email' => 'changed@example.com']);
        $nonAdmin->setAttributesFromRequest(['email' => 'changed@example.com']);

        self::assertSame('target@example.com', $admin->email);
        self::assertSame('changed@example.com', $nonAdmin->email);
    }

    #[DataProvider('adminPasswordResetRequirementActionsDataProvider')]
    public function testNonAdminCannotChangePasswordResetRequirementForAdmin(string $action): void
    {
        $editor = $this->createAccount('editor', false, ['accesscp', 'administrateusers']);
        $admin = $this->createAccount('target', true);
        Craft::$app->getUser()->setIdentity($editor);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams(['userId' => $admin->id]);
        $controller = new UsersController('users', Craft::$app);

        $this->expectException(ForbiddenHttpException::class);
        $controller->$action();
    }

    public static function adminPasswordResetRequirementActionsDataProvider(): array
    {
        return [
            'require-password-reset' => ['actionRequirePasswordReset'],
            'remove-password-reset-requirement' => ['actionRemovePasswordResetRequirement'],
        ];
    }

    /**
     * @param string[] $permissions
     */
    private function createAccount(string $username, bool $admin, array $permissions = []): User
    {
        $user = new User([
            'username' => $username,
            'email' => "$username@example.com",
            'admin' => $admin,
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user), (string)json_encode($user->getErrors()));
        if ($permissions !== []) {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
        }
        $this->users[] = $user;
        return $user;
    }

    public function testSaveAddressIgnoresOwnershipParams(): void
    {
        $owner = $this->createActiveUser('address-owner');
        $otherUser = $this->createActiveUser('address-other');
        $addressId = null;

        try {
            Craft::$app->getUser()->setIdentity($owner);

            $response = $this->saveAddress([
                'primaryOwnerId' => $otherUser->id,
                'fieldId' => 1,
                'title' => 'Home',
                'fullName' => 'Address Owner',
                'addressLine1' => '1 Main Street',
                'countryCode' => 'US',
                'administrativeArea' => 'IL',
                'locality' => 'Springfield',
                'postalCode' => '62701',
            ]);
            self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));

            $addressId = $response->data['modelId'];
            $address = Address::find()->id($addressId)->status(null)->one();
            self::assertNotNull($address);
            self::assertSame($owner->id, $address->getOwnerId());
            self::assertSame($owner->id, $address->getPrimaryOwnerId());
            self::assertNull($address->fieldId);

            self::assertSame(1, (int)Address::find()->owner($owner)->status(null)->count());
            self::assertSame(0, (int)Address::find()->owner($otherUser)->status(null)->count());
        } finally {
            if ($addressId) {
                Craft::$app->getElements()->deleteElementById($addressId, Address::class, hardDelete: true);
            }
            $this->tester->deleteElement($owner);
            $this->tester->deleteElement($otherUser);
        }
    }

    private function createActiveUser(string $username): User
    {
        $user = new User([
            'username' => $username,
            'email' => "$username@example.com",
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user), (string)json_encode($user->getErrors()));
        return $user;
    }

    private function saveAddress(array $params): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($params);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new UsersController('users', Craft::$app);
        return $controller->actionSaveAddress();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createInactiveUser(array $attributes = []): User
    {
        $user = new User(array_merge([
            'username' => 'existing',
            'email' => self::EMAIL,
            'fullName' => 'Existing Person',
            'active' => false,
            'pending' => false,
        ], $attributes));
        self::assertTrue(Craft::$app->getElements()->saveElement($user), (string)json_encode($user->getErrors()));
        return $user;
    }

    #[DataProvider('arrayParamDataProvider')]
    public function testArrayParams(string $action, string $method, array $params): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->runAction($action, $method, $params);
    }

    public static function arrayParamDataProvider(): array
    {
        return [
            'login, loginName' => ['actionLogin', 'POST', ['loginName' => ['x'], 'password' => 'y']],
            'login, password' => ['actionLogin', 'POST', ['loginName' => 'x', 'password' => ['y']]],
            'send-password-reset-email, loginName' => ['actionSendPasswordResetEmail', 'POST', ['loginName' => ['x']]],
            'set-password, id' => ['actionSetPassword', 'POST', ['id' => ['x'], 'code' => 'y', 'newPassword' => 'SuperSecret123!']],
            'set-password token, id' => ['actionSetPassword', 'GET', ['id' => ['x'], 'code' => 'y']],
            'verify-email, uid' => ['actionVerifyEmail', 'POST', ['uid' => ['x'], 'code' => 'y']],
        ];
    }

    #[DataProvider('arrayAuthFormParamDataProvider')]
    public function testArrayAuthFormParams(array $params): void
    {
        $user = User::find()->admin()->one();
        self::assertNotNull($user);
        Craft::$app->getAuth()->setUser($user);

        // Give the user an active TOTP authenticator, so the form renders up to the returnUrl check
        $authenticator = new AuthenticatorRecord();
        $authenticator->userId = $user->id;
        $authenticator->auth2faSecret = 'JBSWY3DPEHPK3PXP';
        self::assertTrue($authenticator->save());

        $this->expectException(BadRequestHttpException::class);
        $this->runAction('actionAuthForm', 'GET', $params);
    }

    public static function arrayAuthFormParamDataProvider(): array
    {
        return [
            'method' => [['method' => ['x']]],
            'returnUrl' => [['returnUrl' => ['x']]],
        ];
    }

    #[DataProvider('arrayTokenCodeDataProvider')]
    public function testArrayTokenCode(string $action, string $method, string $uidParam): void
    {
        $user = User::find()->status(null)->one();
        self::assertNotNull($user);

        $this->expectException(BadRequestHttpException::class);
        $this->runAction($action, $method, [
            $uidParam => $user->uid,
            'code' => ['x'],
            'newPassword' => 'SuperSecret123!',
        ]);
    }

    public static function arrayTokenCodeDataProvider(): array
    {
        return [
            'set-password token' => ['actionSetPassword', 'GET', 'id'],
            'verify-email token' => ['actionVerifyEmail', 'GET', 'id'],
            'set-password' => ['actionSetPassword', 'POST', 'id'],
            'verify-email' => ['actionVerifyEmail', 'POST', 'uid'],
        ];
    }

    /**
     * @param string[] $permissions
     */
    private function createGroup(string $handle, array $permissions): UserGroup
    {
        $group = new UserGroup([
            'name' => ucfirst($handle),
            'handle' => $handle,
        ]);
        self::assertTrue(Craft::$app->getUserGroups()->saveGroup($group), (string)json_encode($group->getErrors()));
        Craft::$app->getUserPermissions()->saveGroupPermissions($group->id, $permissions);
        $this->groups[] = $group;
        return $group;
    }

    private function getGroupIds(int $userId): array
    {
        return array_map(fn (UserGroup $group): ?int => $group->id, Craft::$app->getUserGroups()->getGroupsByUserId($userId));
    }

    #[DataProvider('passwordResetRequirementActionsDataProvider')]
    public function testPasswordResetRequirementActionsRejectGetRequests(string $action, bool $initialValue): void
    {
        $user = $this->createPasswordResetTestUser($initialValue);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $request = Craft::$app->getRequest();
        $request->setQueryParams(['userId' => $user->id]);
        $request->setBodyParams([]);

        $controller = new UsersController('users', Craft::$app);

        try {
            $controller->$action();
            self::fail("UsersController::$action() accepted a GET request.");
        } catch (MethodNotAllowedHttpException) {
        }

        self::assertSame($initialValue, (bool)User::find()->id($user->id)->status(null)->one()->passwordResetRequired);
    }

    #[DataProvider('passwordResetRequirementActionsDataProvider')]
    public function testPasswordResetRequirementActionsAcceptPostRequests(string $action, bool $initialValue): void
    {
        $user = $this->createPasswordResetTestUser($initialValue);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setQueryParams([]);
        $request->setBodyParams(['userId' => $user->id]);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new UsersController('users', Craft::$app);
        $response = $controller->$action();

        self::assertSame(200, $response->getStatusCode(), (string)json_encode($response->data));
        self::assertSame(!$initialValue, (bool)User::find()->id($user->id)->status(null)->one()->passwordResetRequired);
    }

    public static function passwordResetRequirementActionsDataProvider(): array
    {
        return [
            'require-password-reset' => ['actionRequirePasswordReset', false],
            'remove-password-reset-requirement' => ['actionRemovePasswordResetRequirement', true],
        ];
    }

    private function createPasswordResetTestUser(bool $passwordResetRequired): User
    {
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $user = new User([
            'username' => self::EMAIL,
            'email' => self::EMAIL,
            'active' => true,
            'passwordResetRequired' => $passwordResetRequired,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));

        return $user;
    }

    private function setUserSettings(array $settings): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->set('users', array_merge($projectConfig->get('users') ?? [], $settings));
    }

    private function runAction(string $action, string $method, array $params): ?Response
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $request = Craft::$app->getRequest();
        if ($method === 'GET') {
            $request->setQueryParams($params);
        } else {
            $request->setBodyParams($params);
        }
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new UsersController('users', Craft::$app);
        return $controller->$action();
    }

    private function saveUser(array $params): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($params);
        $request->getHeaders()->set('Accept', 'application/json');

        $controller = new UsersController('users', Craft::$app);
        return $controller->actionSaveUser();
    }

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->edition = CmsEdition::Pro;
        Craft::$app->getUser()->logout(false);

        $this->originalUserSettings = Craft::$app->getProjectConfig()->get('users') ?? [];
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $this->originalDeferPassword = $generalConfig->deferPublicRegistrationPassword;
        $this->originalAutoLogin = $generalConfig->autoLoginAfterAccountActivation;
        $this->originalRequireUserAgentAndIp = $generalConfig->requireUserAgentAndIpForSession;
        $this->originalPreventUserEnumeration = $generalConfig->preventUserEnumeration;
        $this->originalCooldownDuration = $generalConfig->cooldownDuration;
        $this->originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->originalElevatedSessionDuration = $generalConfig->elevatedSessionDuration;
        $generalConfig->elevatedSessionDuration = 0;
    }

    protected function _after(): void
    {
        Craft::$app->getUser()->logout(false);
        Craft::$app->getAuth()->setUser(null);

        foreach (User::find()->email(self::EMAIL)->status(null)->all() as $user) {
            $this->tester->deleteElement($user);
        }

        foreach ($this->users as $user) {
            $this->tester->deleteElement($user);
        }
        $this->users = [];

        foreach ($this->groups as $group) {
            Craft::$app->getUserGroups()->deleteGroup($group);
        }
        $this->groups = [];

        Craft::$app->getProjectConfig()->set('users', $this->originalUserSettings);
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->deferPublicRegistrationPassword = $this->originalDeferPassword;
        $generalConfig->autoLoginAfterAccountActivation = $this->originalAutoLogin;
        $generalConfig->requireUserAgentAndIpForSession = $this->originalRequireUserAgentAndIp;
        $generalConfig->preventUserEnumeration = $this->originalPreventUserEnumeration;
        $generalConfig->cooldownDuration = $this->originalCooldownDuration;
        $generalConfig->elevatedSessionDuration = $this->originalElevatedSessionDuration;

        if ($this->originalRequestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;
        }

        parent::_after();
    }
}
