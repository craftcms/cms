<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\AccountLockedNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    Notification::fake();
});

function accountLockedEmailText(User $user): string
{
    $notification = Notification::sent($user, AccountLockedNotification::class)->sole();

    return $notification->toMail($user)->renderedMessage()->textBody;
}

test('the failed login that locks an account sends the account locked email once', function (): void {
    Cms::config()->security->maxInvalidLogins = 2;
    Cms::config()->security->cooldownDuration = 300;
    Cms::config()->routing->setPasswordRequestPath = 'request-password';
    $user = UserModel::factory()->active()->createElement();

    Users::handleInvalidLogin($user);
    Notification::assertNothingSent();

    Users::handleInvalidLogin($user);
    Users::handleInvalidLogin($user);

    Notification::assertSentToTimes($user, AccountLockedNotification::class, 1);
    $mailable = Notification::sent($user, AccountLockedNotification::class)->sole()->toMail($user);
    expect($mailable->to[0]['address'])->toBe($user->email)
        ->and($mailable->renderedMessage()->subject)->toBe('Your account has been locked')
        ->and($mailable->renderedMessage()->textBody)->toContain('You can try signing in again in 5 minutes, or [reset your password](https://localhost/request-password) to sign in immediately.');
});

test('locking an account with a short cooldown sends no email', function (): void {
    Cms::config()->security->maxInvalidLogins = 2;
    Cms::config()->security->cooldownDuration = 90;
    $user = UserModel::factory()->active()->createElement();

    Users::handleInvalidLogin($user);
    Users::handleInvalidLogin($user);

    expect($user->isLocked())->toBeTrue();
    Notification::assertNothingSent();
});

test('the account locked email links users with control panel access to its Forgot Password form', function (): void {
    Cms::config()->security->cooldownDuration = 0;
    $user = UserModel::factory()->active()->admin()->createElement();

    Users::sendAccountLockedEmail($user);

    expect(accountLockedEmailText($user))
        ->toContain('An administrator will need to unlock your account before you can sign in again, or [reset your password](')
        ->toContain('/'.Cms::config()->cpTrigger.'/login?resetPassword=1)');
});

test('the account locked email has no link without a set password request page', function (): void {
    Cms::config()->security->cooldownDuration = 0;
    $user = UserModel::factory()->active()->createElement();

    Users::sendAccountLockedEmail($user);

    expect(accountLockedEmailText($user))
        ->toContain('An administrator will need to unlock your account before you can sign in again.')
        ->not->toContain('reset your password');
});

test('the account locked email uses the affiliated site on control panel requests', function (): void {
    $siteB = Site::factory()->create(['handle' => 'siteB', 'language' => 'nl', 'baseUrl' => 'https://example.test/b/']);
    Cms::config()->routing->setPasswordRequestPath = ['siteB' => 'request-password', '*' => null];
    $user = UserModel::factory()->active()->createElement(['affiliatedSiteId' => $siteB->id]);
    request()->attributes->set('isCpRequest', true);

    Users::sendAccountLockedEmail($user);

    $mailable = Notification::sent($user, AccountLockedNotification::class)->sole()->toMail($user);
    expect((string) $mailable->variables['setPasswordUrl'])->toBe('https://example.test/b/request-password')
        ->and($mailable->siteId)->toBe($siteB->id);
});

test('the account locked email formats the cooldown in the recipient’s language', function (): void {
    Cms::config()->security->cooldownDuration = 300;
    $user = UserModel::factory()->active()->admin()->createElement();
    UserModel::whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now('UTC')]);
    $user = Users::getUserById($user->id);
    Users::saveUserPreferences($user, ['language' => 'de']);

    Users::sendAccountLockedEmail($user);

    $message = Notification::sent($user, AccountLockedNotification::class)->sole()->toMail($user)->renderedMessage();
    expect($message->language)->toBe('de')
        ->and($message->textBody)->toContain('5 Minuten');
});
