<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Http\Controllers\Auth\VerifyEmailController;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Events\EmailVerified;
use CraftCms\Cms\User\Events\UserEmailVerifying;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\ResetPasswordNotification;
use CraftCms\Cms\User\Users as UsersService;
use CraftCms\Cms\User\VerificationCodes;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\MessageBag;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

test('show redirects for invalid user uid', function () {
    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ]))->assertRedirect(cp_url(CpAuthPath::Login->value));
});

test('show redirects for invalid code', function () {
    $user = User::findOne();

    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ]))->assertRedirect(cp_url(CpAuthPath::Login->value));
});

test('show renders verify-email view for valid token', function () {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);

    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => $user->uid,
        'code' => $code,
    ]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/VerifyEmail')
            ->where('uid', $user->uid)
            ->where('code', $code));
});

test('fallback template renders verify-email web component', function () {
    $html = TemplateMode::with(TemplateMode::Cp, fn () => view('craftcms::verify-email', [
        'uid' => 'user-uid',
        'code' => 'token-code',
        'errors' => new MessageBag(['code' => ['Invalid verification code.']]),
    ])->render());

    expect($html)->toContain('craft-verify-email-form');
    expect($html)->toContain('initial-error');
});

test('store validates required fields', function () {
    postJson(action([VerifyEmailController::class, 'store']), [])
        ->assertJsonValidationErrors(['code', 'uid']);

    postJson(action([VerifyEmailController::class, 'store']), [
        'code' => ['code'],
        'uid' => [User::findOne()->uid],
    ])->assertJsonValidationErrors(['code', 'uid']);
});

test('store aborts for invalid user uid', function () {
    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ])->assertBadRequest();
});

test('store returns invalid token response for invalid code', function () {
    $user = User::findOne();

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ])->assertBadRequest();
});

test('store verifies email when user has unverified email and is active', function () {
    $user = UserModel::factory()->createElement([
        'active' => true,
        'pending' => false,
    ]);

    expect($user)->not->toBeNull();
    expect($user->uid)->not->toBeNull();

    $code = Users::setEmailVerificationCodeOnUser($user);

    $unverifiedEmail = 'new.'.$user->email;

    UserModel::where('id', $user->id)->update([
        'unverifiedEmail' => $unverifiedEmail,
    ]);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertRedirect();

    $refreshedUser = User::find()
        ->id($user->id)
        ->status(null)
        ->first();

    expect($refreshedUser->email)->toBe($unverifiedEmail);
    expect($refreshedUser->unverifiedEmail)->toBeNull();
    expect($refreshedUser->active)->toBeTrue();
});

test('store renders the email-taken page when the new email can’t be verified', function () {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);

    UserModel::where('id', $user->id)->update([
        'unverifiedEmail' => 'taken@example.com',
    ]);

    $this->partialMock(UsersService::class)
        ->shouldReceive('verifyEmailForUser')
        ->andThrow(new InvalidElementException($user));

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertInertia(fn (AssertableInertia $page) => $page
        ->component('auth/EmailTaken')
        ->where('email', 'taken@example.com'));
});

test('store refuses an email address another account has taken', function () {
    $other = UserModel::factory()->createElement(['active' => true]);
    $user = UserModel::factory()->createElement(['active' => true, 'pending' => false]);
    $code = Users::setEmailVerificationCodeOnUser($user);
    UserModel::where('id', $user->id)->update(['unverifiedEmail' => $other->email]);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertInertia(fn (AssertableInertia $page) => $page
        ->component('auth/EmailTaken')
        ->where('email', $other->email));

    expect(UserModel::whereKey($user->id)->value('email'))->toBe($user->email);
});

test('store activates user when pending with no unverified email', function () {
    $userModel = UserModel::factory()->create([
        'active' => false,
        'pending' => true,
    ]);

    $user = User::find()
        ->id($userModel->id)
        ->status(null)
        ->first();

    $code = Users::setEmailVerificationCodeOnUser($user);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertRedirect();

    $refreshedUser = User::find()
        ->id($userModel->id)
        ->status(null)
        ->first();

    expect($refreshedUser->active)->toBeTrue();
    expect($refreshedUser->pending)->toBeFalse();
});

test('store redirects user after verification', function () {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertRedirect();
});

test('store refuses a password reset code', function () {
    Notification::fake();
    $user = UserModel::factory()->createElement(['active' => true, 'pending' => false]);
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => 'claimed@example.com']);

    Users::sendPasswordResetEmail($user);
    $notification = Notification::sent(UserModel::query()->find($user->id), ResetPasswordNotification::class)->sole();
    parse_str(parse_url($notification->url, PHP_URL_QUERY), $query);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $query['code'],
    ])->assertBadRequest();

    expect(UserModel::whereKey($user->id)->first())
        ->email->toBe($user->email)
        ->unverifiedEmail->toBe('claimed@example.com');
});

test('store verifies a new email with an emailed code and that address', function () {
    Event::fake([UserEmailVerifying::class, EmailVerified::class]);
    $user = UserModel::factory()->createElement(['active' => true, 'pending' => false]);
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => 'new@example.com']);
    $code = app(VerificationCodes::class)->issue($user, VerificationPurpose::VerifyEmail, 'new@example.com');

    postJson(action([VerifyEmailController::class, 'store']), [
        'loginName' => 'new@example.com',
        'code' => $code,
    ])->assertRedirect();

    expect(UserModel::whereKey($user->id)->value('email'))->toBe('new@example.com');
    Event::assertDispatched(fn (UserEmailVerifying $event) => $event->user->id === $user->id);
    Event::assertDispatched(fn (EmailVerified $event) => $event->user->id === $user->id);

    postJson(action([VerifyEmailController::class, 'store']), [
        'loginName' => 'new@example.com',
        'code' => $code,
    ])->assertJsonPath('errorCode', 'InvalidVerificationCode');
});

test('store verifies the signed-in user’s new email with an emailed code alone', function () {
    $user = UserModel::factory()->createElement(['active' => true, 'pending' => false]);
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => 'new@example.com']);
    $user = User::find()->id($user->id)->status(null)->one();
    $code = app(VerificationCodes::class)->issue($user, VerificationPurpose::VerifyEmail, 'new@example.com');

    actingAs(UserModel::query()->findOrFail($user->id));

    postJson(action([VerifyEmailController::class, 'store']), ['code' => 'AAAA-AAAA'])
        ->assertJsonPath('errorCode', 'InvalidVerificationCode');

    postJson(action([VerifyEmailController::class, 'store']), ['code' => $code])->assertRedirect();

    expect(UserModel::whereKey($user->id)->value('email'))->toBe('new@example.com');
});
