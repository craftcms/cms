<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\events\UserEvent;
use craft\helpers\Db;
use craft\helpers\Session;
use craft\helpers\StringHelper;
use craft\mail\Message;
use craft\queue\jobs\SendAccountLockedEmail;
use craft\queue\Queue;
use craft\services\Users;
use craft\test\EventItem;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use crafttests\fixtures\UserGroupsFixture;
use DateTime;
use DateTimeZone;
use ErrorException;
use ReflectionException;
use Throwable;
use UnitTester;
use yii\base\Exception;
use yii\base\NotSupportedException;
use yii\db\Exception as YiiDbException;
use yii\web\ServerErrorHttpException;

/**
 * Unit tests for the Users service
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class UsersTest extends TestCase
{
    protected UnitTester $tester;

    protected Users $users;

    protected User $pendingUser;

    protected User $lockedUser;

    protected User $activeUser;

    protected User $suspendedUser;

    public function _fixtures(): array
    {
        return [
            'user-groups' => [
                'class' => UserGroupsFixture::class,
            ],
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     *
     */
    public function testUserCreation(): void
    {
        self::assertSame(User::STATUS_ACTIVE, $this->lockedUser->getStatus());
        self::assertTrue($this->lockedUser->locked);
        self::assertSame(User::STATUS_PENDING, $this->pendingUser->getStatus());
        self::assertSame(User::STATUS_ACTIVE, $this->activeUser->getStatus());
        self::assertSame(User::STATUS_SUSPENDED, $this->suspendedUser->getStatus());
        self::assertTrue($this->suspendedUser->suspended);
    }

    /**
     * @throws Throwable
     */
    public function testUserActivation(): void
    {
        $this->users->activateUser($this->pendingUser);

        $user = $this->getUser($this->pendingUser->id);

        self::assertSame(User::STATUS_ACTIVE, $user->getStatus());
        self::assertSame('jsmith', $user->username);
    }

    /**
     * @throws Throwable
     */
    public function testUserActivationEmailAsUsernameWithAnUnverifedEmail(): void
    {
        // Set useEmailAsUsername to true and add an unverified email.
        Craft::$app->getConfig()->getGeneral()->useEmailAsUsername = true;
        $this->tester->saveElement($this->pendingUser);

        $this->users->activateUser($this->pendingUser);

        $user = $this->getUser($this->pendingUser->id);

        self::assertSame(User::STATUS_ACTIVE, $user->getStatus());
        self::assertSame('jsmith@gmail.com', $user->username);

        Craft::$app->getConfig()->getGeneral()->useEmailAsUsername = false;
    }

    /**
     * @throws Throwable
     */
    public function testUserActivationEmailAsUsernameWithNoUnverifedEmail(): void
    {
        // Run the same test as above but without an unverified email.
        Craft::$app->getConfig()->getGeneral()->useEmailAsUsername = true;

        // Remove the unverifiedEmail property from the user record - meaning no username will be set.
        $this->pendingUser->unverifiedEmail = null;

        $this->users->activateUser($this->pendingUser);

        $user = $this->getUser($this->pendingUser->id);

        self::assertSame(User::STATUS_ACTIVE, $user->getStatus());
        self::assertSame('jsmith', $user->username);

        Craft::$app->getConfig()->getGeneral()->useEmailAsUsername = false;
    }

    /**
     * @throws Throwable
     */
    public function testUserUnlocking(): void
    {
        $this->users->unlockUser($this->lockedUser);

        self::assertFalse($this->lockedUser->locked);
        self::assertNull($this->lockedUser->lockoutDate);
        self::assertNull($this->lockedUser->invalidLoginCount);
        self::assertSame(User::STATUS_ACTIVE, $this->lockedUser->getStatus());
    }

    /**
     * @throws Throwable
     */
    public function testUserSuspending(): void
    {
        $this->users->suspendUser($this->activeUser);

        self::assertTrue($this->activeUser->suspended);
        self::assertSame(User::STATUS_SUSPENDED, $this->activeUser->getStatus());
    }

    /**
     * @throws Throwable
     */
    public function testUserUnSuspending(): void
    {
        $this->users->unsuspendUser($this->suspendedUser);

        self::assertFalse($this->suspendedUser->suspended);
        self::assertSame(User::STATUS_ACTIVE, $this->suspendedUser->getStatus());
    }

    /**
     * @todo Monitor this one doesn't break on travis
     * @throws \Exception
     */
    public function testSetVerificationCodeOnUser(): void
    {
        $verificationCode = $this->users->setVerificationCodeOnUser($this->pendingUser);
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));

        $user = (new Query())
            ->select('*')
            ->from(Table::USERS)->where(['id' => $this->pendingUser->id])->one();

        self::assertSame(32, strlen($verificationCode));
        self::assertNotNull($user['verificationCode']);

        $this->tester->assertEqualDates(
            $this,
            $dateTime->format('Y-m-d H:i:s'),
            $user['verificationCodeIssuedDate']
        );
    }

    /**
     *
     */
    public function testUserGroupAssignment(): void
    {
        Craft::$app->edition = CmsEdition::Pro;

        $this->users->assignUserToGroups(
            $this->activeUser->id,
            [1000, 1001, 1002]
        );

        $groups = $this->activeUser->getGroups();
        self::assertCount(3, $groups);
    }

    /**
     * @throws ReflectionException
     */
    public function testUserGroupAssignmentInvalidation(): void
    {
        Craft::$app->edition = CmsEdition::Pro;

        $this->users->assignUserToGroups(
            $this->activeUser->id,
            [1000]
        );

        $groups = $this->activeUser->getGroups();
        self::assertCount(1, $groups);

        // Invalidate the currentGroups - otherwise memoization will ruin our tests.
        $this->setInaccessibleProperty($this->activeUser, '_groups', null);

        $this->users->assignUserToGroups(
            $this->activeUser->id,
            [1001, 1002]
        );

        // There should now be 2 - not three.
        $groups = $this->activeUser->getGroups();
        self::assertCount(2, $groups);
    }

    /**
     * @throws ErrorException
     * @throws Exception
     * @throws NotSupportedException
     * @throws ServerErrorHttpException
     */
    public function testUserAssignmentToDefaultGroup(): void
    {
        Craft::$app->edition = CmsEdition::Pro;
        Craft::$app->getProjectConfig()->set('users.defaultGroup', 'usergroup-1002-------------------uid');

        $this->users->assignUserToDefaultGroup($this->activeUser);

        $groups = $this->activeUser->getGroups();
        self::assertCount(1, $groups);
        self::assertSame('Group 3', $groups[0]->name);
    }

    /**
     * @throws \Exception
     */
    public function testHandleInvalidLogin(): void
    {
        $this->users->handleInvalidLogin($this->activeUser);
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));

        $user = $this->getUserQuery($this->activeUser->id);

        self::assertSame('1', (string)$user['invalidLoginCount']);
        $this->tester->assertEqualDates($this, $user['invalidLoginWindowStart'], $dateTime->format('Y-m-d H:i:s'));
        $this->tester->assertEqualDates($this, $user['lastInvalidLoginDate'], $dateTime->format('Y-m-d H:i:s'));
    }

    /**
     *
     */
    public function testHandleInvalidLoginUserIpStore(): void
    {
        Craft::$app->getConfig()->getGeneral()->storeUserIps = true;
        $this->tester->mockCraftMethods('request', [
            'getUserIP' => '127.0.0.1',
        ]);

        $this->users->handleInvalidLogin($this->activeUser);

        $user = $this->getUserQuery($this->activeUser->id);
        self::assertSame('127.0.0.1', $user['lastLoginAttemptIp']);
    }

    /**
     *
     */
    public function testHandleInvalidLoginWithoutLimit(): void
    {
        Craft::$app->getConfig()->getGeneral()->maxInvalidLogins = false;
        Craft::$app->getConfig()->getGeneral()->storeUserIps = true;
        $this->tester->mockCraftMethods('request', [
            'getUserIP' => '127.0.0.1',
        ]);

        $this->users->handleInvalidLogin($this->activeUser);

        $user = $this->getUserQuery($this->activeUser->id);
        self::assertSame('127.0.0.1', $user['lastLoginAttemptIp']);
        self::assertNull($user['invalidLoginWindowStart']);
        self::assertNull($user['invalidLoginCount']);
        self::assertNotNull($user['lastInvalidLoginDate']);
        self::assertNull($user['lockoutDate']);
    }

    /**
     * @throws YiiDbException
     */
    public function testHandleInvalidLoginWithMaxOutsideWindow(): void
    {
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));

        Craft::$app->getDb()->createCommand()
            ->update(Table::USERS, ['invalidLoginWindowStart' => null], ['id' => $this->activeUser->id])->execute();

        Craft::$app->getConfig()->getGeneral()->maxInvalidLogins = 1;
        $this->users->handleInvalidLogin($this->activeUser);

        $user = $this->getUserQuery($this->activeUser->id);

        $this->tester->assertEqualDates($this, $dateTime->format('Y-m-d H:i:s'), $user['invalidLoginWindowStart']);
        self::assertSame('1', (string)$user['invalidLoginCount']);
        self::assertFalse((bool)$user['locked']);
        self::assertNull($user['lockoutDate']);
        self::assertNull($user['lockoutDate']);
    }

    /**
     * @throws YiiDbException
     */
    public function testHandleInvalidLoginInsideWindow(): void
    {
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));

        // First. Set the correct conditions
        $this->updateUser([
            // The past.
            'invalidLoginWindowStart' => Db::prepareDateForDb(new DateTime()),
            'invalidLoginCount' => '1',
        ], ['id' => $this->activeUser->id]);

        // 3 max - that's important for a little bit later. Also a 2 day invalidLoginWindowDuration
        Craft::$app->getConfig()->getGeneral()->maxInvalidLogins = 3;
        Craft::$app->getConfig()->getGeneral()->invalidLoginWindowDuration = 172800;

        // 1 st invalid login.
        $this->users->handleInvalidLogin($this->activeUser);

        // This should just increment the invalidLoginCount
        $user = $this->getUserQuery($this->activeUser->id);
        self::assertSame('2', (string)$user['invalidLoginCount']);
        self::assertFalse((bool)$user['locked']);

        // Wrap this in an event check - because the EVENT_AFTER_LOCK_USER only get's thrown under specific circumstances.
        $this->tester->expectEvent(Users::class, Users::EVENT_AFTER_LOCK_USER, function() use ($dateTime): void {
            // The user should now be locked out.
            $this->users->handleInvalidLogin($this->activeUser);
            $user = $this->getUserQuery($this->activeUser->id);
            self::assertTrue((bool)$user['locked']);
            self::assertNull($user['invalidLoginCount']);
            self::assertNull($user['invalidLoginWindowStart']);
            $this->tester->assertEqualDates($this, $dateTime->format('Y-m-d H:i:s'), $user['lockoutDate'], 10);
        }, UserEvent::class, $this->tester->createEventItems([
            [
                'type' => EventItem::TYPE_CLASS,
                'eventPropName' => 'user',
                'desiredClass' => User::class,
                'desiredValue' => [
                    'id' => $this->activeUser->id,
                    'locked' => true,
                ],
            ],
        ]));
    }

    public function testHandleInvalidLoginSendsAccountLockedEmail(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->maxInvalidLogins = 2;
        $generalConfig->invalidLoginWindowDuration = 3600;
        $generalConfig->cooldownDuration = 300;
        $generalConfig->setPasswordRequestPath = 'request-password';
        /** @var Queue $queue */
        $queue = Craft::$app->getQueue();

        try {
            // The first invalid login doesn't lock the account, so no email
            $this->users->handleInvalidLogin($this->activeUser);
            self::assertCount(0, $this->tester->grabSentEmails());

            // The second one locks it, and queues the email instead of sending it during the request
            $this->users->handleInvalidLogin($this->activeUser);
            self::assertCount(0, $this->tester->grabSentEmails());
            $queue->run();
            $emails = $this->tester->grabSentEmails();
            self::assertCount(1, $emails);
            /** @var Message $email */
            $email = $emails[0];
            self::assertSame('account_locked', $email->key);
            self::assertSame([$this->activeUser->email => $this->activeUser->getName()], $email->getTo());
            self::assertSame('Your account has been locked', $email->getSubject());
            $body = $email->getSymfonyEmail()->getTextBody();
            self::assertStringContainsString('You can try signing in again in 5 minutes, or [reset your password](', $body);
            // Users without control panel access get the setPasswordRequestPath page
            self::assertStringContainsString('/request-password', $body);
            // The email doesn't replace any reset or activation code the user already has
            self::assertNull($this->getUserQuery($this->activeUser->id)['verificationCode']);

            // Further invalid logins while locked don't queue another one
            $this->users->handleInvalidLogin($this->activeUser);
            $queue->run();
            self::assertCount(1, $this->tester->grabSentEmails());
        } finally {
            $generalConfig->setPasswordRequestPath = null;
        }
    }

    public function testSendAccountLockedEmailJobUsesRemainingCooldownTime(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 300;
        $lockoutDate = $this->lockActiveUser('-100 seconds');

        $this->tester->runQueue(SendAccountLockedEmail::class, [
            'userId' => $this->activeUser->id,
            'lockoutDate' => $lockoutDate,
        ]);

        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        // 200 seconds are left, rounded to the nearest minute
        self::assertStringContainsString('You can try signing in again in 3 minutes.', $email->getSymfonyEmail()->getTextBody());
    }

    public function testSendAccountLockedEmailJobSkipsNearlyEndedCooldown(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 300;
        // 110 seconds are left
        $lockoutDate = $this->lockActiveUser('-190 seconds');

        $this->tester->runQueue(SendAccountLockedEmail::class, [
            'userId' => $this->activeUser->id,
            'lockoutDate' => $lockoutDate,
        ]);

        self::assertCount(0, $this->tester->grabSentEmails());
    }

    public function testSendAccountLockedEmailJobSkipsUnlockedUser(): void
    {
        $lockoutDate = $this->lockActiveUser('-10 seconds');
        $this->updateUser(['locked' => false, 'lockoutDate' => null], ['id' => $this->activeUser->id]);

        $this->tester->runQueue(SendAccountLockedEmail::class, [
            'userId' => $this->activeUser->id,
            'lockoutDate' => $lockoutDate,
        ]);

        self::assertCount(0, $this->tester->grabSentEmails());
    }

    public function testSendAccountLockedEmailJobSendsForExtendedLockout(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 300;
        $oldLockoutDate = Db::prepareDateForDb(new DateTime('-4 minutes'));
        // More failed logins extended the lockout since the job was queued
        $this->lockActiveUser('-10 seconds');

        $this->tester->runQueue(SendAccountLockedEmail::class, [
            'userId' => $this->activeUser->id,
            'lockoutDate' => $oldLockoutDate,
        ]);

        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        // The remaining time comes from the newer lockout date
        self::assertStringContainsString('You can try signing in again in 5 minutes.', $email->getSymfonyEmail()->getTextBody());
    }

    public function testAccountLockedEmailLinksToCpForgotPasswordForm(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 0;
        $this->activeUser->admin = true;

        $this->users->sendAccountLockedEmail($this->activeUser);
        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        $body = $email->getSymfonyEmail()->getTextBody();
        self::assertStringContainsString('An administrator will need to unlock your account before you can sign in again, or [reset your password](', $body);
        self::assertStringContainsString('/adminustriggerus/login?resetPassword=1', $body);
    }

    public function testAccountLockedEmailUsesAffiliatedSite(): void
    {
        $this->tester->mockCraftMethods('request', [
            'getIsSiteRequest' => false,
            'getIsCpRequest' => true,
        ]);
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        // Only the affiliated site has a Set Password Request page
        $generalConfig->setPasswordRequestPath = [
            Craft::$app->getSites()->getCurrentSite()->handle => null,
            'testSite3' => 'request-password',
        ];
        $this->activeUser->affiliatedSiteId = Craft::$app->getSites()->getSiteByHandle('testSite3')->id;

        try {
            $this->users->sendAccountLockedEmail($this->activeUser);
        } finally {
            $generalConfig->setPasswordRequestPath = null;
        }

        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        self::assertStringContainsString('(https://domain.com/request-password)', $email->getSymfonyEmail()->getTextBody());
    }

    public function testSendAccountLockedEmailJobKeepsLockoutRequestSite(): void
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $generalConfig->maxInvalidLogins = 2;
        $generalConfig->setPasswordRequestPath = 'request-password';
        $siteId = Craft::$app->getSites()->getSiteByHandle('testSite3')->id;
        $this->activeUser->affiliatedSiteId = $siteId;
        $request = Craft::$app->getRequest();

        try {
            // Lock them during a control panel request
            $this->tester->mockCraftMethods('request', [
                'getIsSiteRequest' => false,
                'getIsCpRequest' => true,
            ]);
            $this->users->handleInvalidLogin($this->activeUser);
            $this->users->handleInvalidLogin($this->activeUser);

            // The queue runs outside of that request
            Craft::$app->set('request', $request);
            /** @var Queue $queue */
            $queue = Craft::$app->getQueue();
            $queue->run();
        } finally {
            Craft::$app->set('request', $request);
            $generalConfig->setPasswordRequestPath = null;
        }

        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        self::assertSame($siteId, $email->siteId);
        self::assertStringContainsString('(https://domain.com/request-password)', $email->getSymfonyEmail()->getTextBody());
    }

    public function testAccountLockedEmailFormatsCooldownInRecipientLanguage(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 300;
        // Only users with control panel access have a preferred language
        $this->activeUser->admin = true;
        $this->activeUser->locked = true;
        $this->activeUser->lockoutDate = new DateTime();
        $this->users->saveUserPreferences($this->activeUser, ['language' => 'de']);

        $this->users->sendAccountLockedEmail($this->activeUser);

        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        self::assertSame('de', $email->language);
        self::assertStringContainsString('5 Minuten', $email->getSymfonyEmail()->getTextBody());
    }

    public function testAccountLockedEmailWithoutLink(): void
    {
        Craft::$app->getConfig()->getGeneral()->cooldownDuration = 0;

        $this->users->sendAccountLockedEmail($this->activeUser);
        /** @var Message $email */
        $email = $this->tester->grabLastSentEmail();
        $body = $email->getSymfonyEmail()->getTextBody();
        self::assertStringContainsString('An administrator will need to unlock your account before you can sign in again.', $body);
        self::assertStringNotContainsString('reset your password', $body);
    }

    /**
     * @throws \Exception
     */
    public function testHandleValidLogin(): void
    {
        $dateTime = new DateTime('now', new DateTimeZone('UTC'));

        $this->users->handleValidLogin($this->activeUser);

        $user = $this->getUserQuery($this->activeUser->id);

        $this->tester->assertEqualDates($this, $dateTime->format('Y-m-d H:i:s'), $user['lastLoginDate']);
        self::assertNotNull($user['lastLoginAttemptIp']);
    }

    /**
     *
     */
    public function testHandleValidLoginIpCollection(): void
    {
        $this->tester->mockCraftMethods('request', [
            'getUserIP' => '127.0.0.1',
        ]);

        Craft::$app->getConfig()->getGeneral()->storeUserIps = true;

        $this->users->handleValidLogin($this->activeUser);

        $user = $this->getUserQuery($this->activeUser->id);

        self::assertSame('127.0.0.1', $user['lastLoginAttemptIp']);
    }

    /**
     * @throws YiiDbException
     */
    public function testHandleValidLoginClearsValues(): void
    {
        $this->updateUser([
            'invalidLoginWindowStart' => '2019-06-06 20:00:00',
            'invalidLoginCount' => '5',
        ], ['id' => $this->activeUser->id]);

        $this->users->handleValidLogin($this->activeUser);

        // These variables are now overriden to null.
        $user = $this->getUserQuery($this->activeUser->id);
        self::assertNull($user['invalidLoginWindowStart']);
        self::assertNull($user['invalidLoginCount']);
    }

    public function testIsVerificationCodeValidForUser(): void
    {
        // Ensure password validation is irrelevant
        $this->ensurePasswordValidationReturns(true);
        Craft::$app->getConfig()->getGeneral()->verificationCodeDuration = 172800;

        $this->updateUser([
            // The past.
            'verificationCodeIssuedDate' => '2018-06-06 20:00:00',
            'verificationCode' => 'irrelevant_code',
        ], ['id' => $this->activeUser->id]);

        self::assertFalse(
            $this->users->isVerificationCodeValidForUser($this->activeUser, 'irrelevant_code')
        );

        // Now the code should be present - within 2 day window
        $this->updateUser([
            // The present.
            'verificationCodeIssuedDate' => Db::prepareDateForDb(new DateTime('now')),
            'verificationCode' => 'irrelevant_code',
        ], ['id' => $this->activeUser->id]);

        self::assertTrue(
            $this->users->isVerificationCodeValidForUser($this->activeUser, 'irrelevant_code')
        );
    }

    public function testSendActivationEmail(): void
    {
        // Ensure we know what the unhashed code is - so we can compare against it later.
        $this->tester->mockCraftMethods('security', [
            'generateRandomString' => $string = StringHelper::randomString(32),
        ]);

        // Test send activation email with password null
        $this->pendingUser->password = null;
        $this->users->sendActivationEmail($this->pendingUser);
        $this->testUsersEmailFunctions(
            'account_activation',
            'setpassword?code=' . $string
        );

        $this->pendingUser->password = 'some_password';
        $this->users->sendActivationEmail($this->pendingUser);
        $this->testUsersEmailFunctions(
            'account_activation',
            'verifyemail?code=' . $string
        );
        $this->pendingUser->password = null;

        // Test send Email Verify
        $this->users->sendNewEmailVerifyEmail($this->pendingUser);
        $this->testUsersEmailFunctions(
            'verify_new_email',
            'verifyemail?code=' . $string
        );

        // Test password reset email
        $this->users->sendPasswordResetEmail($this->pendingUser);
        $this->testUsersEmailFunctions(
            'forgot_password',
            'setpassword?code=' . $string
        );
    }

    public function testConsolePasswordResetUrlForCpUser(): void
    {
        $this->tester->mockCraftMethods('request', [
            'getIsConsoleRequest' => true,
            'getIsCpRequest' => false,
        ]);

        // Users without control panel access get the front-end path
        self::assertStringContainsString('/setpassword?code=', $this->users->getPasswordResetUrl($this->activeUser));

        // Users with control panel access get the control panel path
        $this->activeUser->admin = true;
        self::assertStringContainsString('/adminustriggerus/set-password?code=', $this->users->getPasswordResetUrl($this->activeUser));
    }


    protected function testUsersEmailFunctions(string $desiredKey, string $desiredLinkResult)
    {
        /* @var Message $lastEmail */
        $lastEmail = $this->tester->grabLastSentEmail();
        self::assertSame($desiredKey, $lastEmail->key);
        self::assertStringContainsString(
            $desiredLinkResult,
            urldecode($lastEmail->variables['link'])
        );
    }

    protected function ensurePasswordValidationReturns(bool $result)
    {
        $this->tester->mockCraftMethods('security', [
            'validatePassword' => $result,
        ]);
    }

    /**
     * @throws YiiDbException
     */
    protected function updateUser(array $collumns, array $conditions): int
    {
        // First. Set the correct conditions
        return Craft::$app->getDb()->createCommand()
            ->update(Table::USERS, $collumns, $conditions)
            ->execute();
    }

    /**
     * Locks the active user in the database, and returns the lockout date formatted for the database.
     */
    protected function lockActiveUser(string $lockedAgo): string
    {
        $lockoutDate = Db::prepareDateForDb(new DateTime($lockedAgo));
        $this->updateUser(['locked' => true, 'lockoutDate' => $lockoutDate], ['id' => $this->activeUser->id]);
        return $lockoutDate;
    }

    protected function getUserQuery(?int $userId): ?array
    {
        return (new Query())
            ->select('*')
            ->from(Table::USERS)
            ->where(['id' => $userId])
            ->one();
    }

    protected function getUser(?int $userId): ?User
    {
        return Craft::$app->getUsers()->getUserById($userId);
    }

    /**
     * If nobody is logged in, there’s no session to preserve, so all of the user’s sessions should go.
     */
    public function testDestroyOtherSessions(): void
    {
        $this->_insertSession($this->activeUser->id, 'token-a');
        $this->_insertSession($this->activeUser->id, 'token-b');
        $this->_insertSession($this->lockedUser->id, 'token-other');

        $this->users->destroyOtherSessions($this->activeUser);

        self::assertSame(0, $this->_sessionCount($this->activeUser->id));

        // Other users’ sessions should be left alone
        self::assertSame(1, $this->_sessionCount($this->lockedUser->id));
    }

    /**
     * The session the request was made from should survive, so users don’t sign themselves out.
     */
    public function testDestroyOtherSessionsPreservesCurrentSession(): void
    {
        $this->_insertSession($this->activeUser->id, 'token-current');
        $this->_insertSession($this->activeUser->id, 'token-stale');

        // Sign the user in, with `token-current` as their session token
        $userSession = Craft::$app->getUser();
        $userSession->setIdentity($this->activeUser);
        Session::reset();
        $this->tester->mockCraftMethods('session', [
            'getHasSessionId' => fn(): bool => true,
            'get' => fn(string $key): string => 'token-current',
        ]);

        try {
            $this->users->destroyOtherSessions($this->activeUser);

            $tokens = (new Query())
                ->select(['token'])
                ->from([Table::SESSIONS])
                ->where(['userId' => $this->activeUser->id])
                ->column();

            self::assertSame(['token-current'], array_map('trim', $tokens));
        } finally {
            $userSession->setIdentity(null);
            Session::reset();
        }
    }

    private function _insertSession(int $userId, string $token): void
    {
        Db::insert(Table::SESSIONS, [
            'userId' => $userId,
            'token' => $token,
        ]);
    }

    private function _sessionCount(int $userId): int
    {
        return (int)(new Query())
            ->from([Table::SESSIONS])
            ->where(['userId' => $userId])
            ->count();
    }

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();

        $this->users = Craft::$app->getUsers();

        $this->pendingUser = new User(
            [
                'firstName' => 'John',
                'lastName' => 'Smith',
                'username' => 'jsmith',
                'unverifiedEmail' => 'jsmith@gmail.com',
                'email' => 'jsmith@gmail.com',
                'pending' => true,
            ]
        );

        $this->lockedUser = new User(
            [
                'active' => true,
                'firstName' => 'locked',
                'lastName' => 'user',
                'username' => 'lockedUser',
                'email' => 'locked@user.com',
                'locked' => true,
                'invalidLoginCount' => 2,
                'lockoutDate' => Db::prepareDateForDb(new DateTime('now')),
            ]
        );

        $this->activeUser = new User(
            [
                'active' => true,
                'firstName' => 'active',
                'lastName' => 'user',
                'username' => 'activeUser',
                'email' => 'active@user.com',
            ]
        );

        $this->suspendedUser = new User(
            [
                'active' => true,
                'firstName' => 'suspended',
                'lastName' => 'user',
                'username' => 'suspendedUser',
                'email' => 'suspended@user.com',
                'suspended' => true,
            ]
        );

        $this->tester->saveElement($this->pendingUser);
        $this->tester->saveElement($this->suspendedUser);
        $this->tester->saveElement($this->lockedUser);
        $this->tester->saveElement($this->activeUser);
    }

    /**
     * @inheritdoc
     */
    protected function _after()
    {
        parent::_after();

        $this->tester->deleteElement($this->pendingUser);
        $this->tester->deleteElement($this->suspendedUser);
        $this->tester->deleteElement($this->lockedUser);
        $this->tester->deleteElement($this->activeUser);
    }
}
