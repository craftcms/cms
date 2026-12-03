<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Events\SettingPassword;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\Controllers\Auth\SetPasswordController;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\VerifyEmailNotification;
use CraftCms\Cms\User\VerificationCodes;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password as PasswordFacade;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

test('show validates required uid and code parameters', function () {
    getJson(action([SetPasswordController::class, 'show']))
        ->assertJsonValidationErrors(['uid', 'code']);
});

test('show returns invalid token response for invalid user uid', function () {
    get(cp_url(CpAuthPath::SetPassword->value, [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ]))->assertRedirect();
});

test('show returns invalid token response for invalid code', function () {
    $user = User::findOne();

    get(cp_url(CpAuthPath::SetPassword->value, [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ]))->assertRedirect();
});

test('show renders set-password view for valid token', function () {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    get(cp_url('set-password', [
        'uid' => $user->uid,
        'code' => $code,
    ]))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('auth/SetPassword')
        ->where('uid', $user->uid)
        ->where('code', $code)
        ->where('newUser', false));
});

test('fallback template renders set-password web component', function () {
    $html = TemplateMode::with(TemplateMode::Cp, fn () => view('craftcms::set-password', [
        'uid' => 'user-uid',
        'code' => 'token-code',
        'newUser' => false,
        'passwordRules' => Password::defaults()->toPasswordRulesString(),
        'errors' => new MessageBag,
    ])->render());

    expect($html)->toContain('craft-set-password-form')
        ->and($html)->toContain('password-rules=');
});

test('store validates required fields', function () {
    postJson(action([SetPasswordController::class, 'store']), [])
        ->assertJsonValidationErrors(['uid', 'code', 'newPassword']);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => [User::findOne()->uid],
        'code' => ['code'],
        'newPassword' => 'NewPassword123!',
    ])->assertJsonValidationErrors(['uid', 'code']);
});

test('store validates password meets requirements', function () {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'short',
    ])->assertJsonValidationErrors(['newPassword']);
});

test('store aborts for invalid user uid', function () {
    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
        'newPassword' => 'validpassword123!',
    ])->assertBadRequest();
});

test('store returns invalid token response for invalid code', function () {
    $user = User::findOne();

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'invalid-code',
        'newPassword' => 'validpassword123!',
    ])->assertBadRequest();
});

test('store successfully sets password with valid token', function () {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'newvalidpassword123!',
    ])->assertOk();
});

test('store returns user status on success', function () {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'newvalidpassword123!',
    ])
        ->assertOk()
        ->assertJsonStructure(['status']);
});

test('show validates code format', function () {
    $user = User::findOne();

    getJson(action([SetPasswordController::class, 'show'], [
        'uid' => $user->uid,
        'code' => '', // Empty code
    ]))->assertJsonValidationErrors(['code']);
});

test('store handles very long passwords', function () {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    $longPassword = str_repeat('a', 255).'!1A';

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => $longPassword,
    ])->assertJsonValidationErrorFor('newPassword');
});

test('store refuses an email verification code', function () {
    Notification::fake();
    $user = UserModel::factory()->createElement(['active' => true, 'pending' => false]);
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => 'new@example.com']);
    $user = User::find()->id($user->id)->one();
    $password = UserModel::whereKey($user->id)->value('password');

    Users::sendNewEmailVerifyEmail($user);
    $notification = Notification::sent($user, VerifyEmailNotification::class)->sole();
    parse_str(parse_url($notification->url, PHP_URL_QUERY), $query);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $query['code'],
        'newPassword' => 'newvalidpassword123!',
    ])->assertBadRequest();

    expect(UserModel::whereKey($user->id)->value('password'))->toBe($password);
});

test('store sets the password with an emailed code and the user’s login name', function () {
    $user = UserModel::factory()->createElement(['username' => 'ada', 'email' => 'ada@example.com']);
    $token = Users::setVerificationCodeOnUser($user);
    $code = app(VerificationCodes::class)->issue($user, VerificationPurpose::SetPassword);

    postJson(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada@example.com',
        'code' => strtolower($code),
        'newPassword' => 'a-new-password-123',
    ])->assertSuccessful();

    expect(Hash::check('a-new-password-123', UserModel::whereKey($user->id)->value('password')))->toBeTrue();
    expect(PasswordFacade::broker()->tokenExists($user, $token))->toBeFalse();

    postJson(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => $code,
        'newPassword' => 'another-password-456',
    ])->assertJsonPath('errorCode', 'InvalidVerificationCode');

    expect(Hash::check('a-new-password-123', UserModel::whereKey($user->id)->value('password')))->toBeTrue();
});

test('a code still works after a password that couldn’t be saved', function () {
    $user = UserModel::factory()->createElement(['username' => 'ada', 'email' => 'ada@example.com']);
    UserModel::whereKey($user->id)->update(['password' => Hash::make('the-old-password-123'), 'passwordResetRequired' => true]);
    $code = app(VerificationCodes::class)->issue($user, VerificationPurpose::SetPassword);

    // A required reset has to choose a different password, which only saving the user checks
    postJson(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => $code,
        'newPassword' => 'the-old-password-123',
    ])->assertBadRequest();

    postJson(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => $code,
        'newPassword' => 'a-new-password-123',
    ])->assertSuccessful();

    expect(Hash::check('a-new-password-123', UserModel::whereKey($user->id)->value('password')))->toBeTrue();
});

test('SettingPassword listeners can accept a rejected link token, but never see a rejected code', function () {
    $user = UserModel::factory()->createElement(['username' => 'ada', 'email' => 'ada@example.com']);
    $statuses = [];

    // Like the Yii adapter, which accepts tokens from Craft 5 password reset emails
    Event::listen(SettingPassword::class, function (SettingPassword $event) use (&$statuses) {
        $statuses[] = $event->status;

        if ($event->code === 'legacy-token') {
            $event->user->newPassword = $event->newPassword;
            $event->status = app(Elements::class)->saveElement($event->user, false) ? PasswordFacade::PASSWORD_RESET : 'password.save_failed';
        }
    });

    postJson(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => 'AAAA-AAAA',
        'newPassword' => 'a-new-password-123',
    ])->assertJsonPath('errorCode', 'InvalidVerificationCode');

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'legacy-token',
        'newPassword' => 'a-new-password-123',
    ])->assertSuccessful();

    expect($statuses)->toBe([PasswordFacade::INVALID_TOKEN]);
    expect(Hash::check('a-new-password-123', UserModel::whereKey($user->id)->value('password')))->toBeTrue();
});

test('a rejected code doesn’t keep the new password in the session', function () {
    UserModel::factory()->createElement(['username' => 'ada']);

    post(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => 'AAAA-AAAA',
        'newPassword' => 'a-new-password-123',
    ])->assertRedirect()->assertSessionHasErrors('code');

    expect(session()->getOldInput())->toHaveKey('loginName')->not->toHaveKeys(['newPassword', 'code']);
});

test('a rejected new password doesn’t keep it or the code in the session', function () {
    UserModel::factory()->createElement(['username' => 'ada']);

    post(action([SetPasswordController::class, 'store']), [
        'loginName' => 'ada',
        'code' => 'AAAA-AAAA',
        'newPassword' => 'x',
    ])->assertRedirect()->assertSessionHasErrors('newPassword');

    expect(session()->getOldInput())->toHaveKey('loginName')->not->toHaveKeys(['newPassword', 'code']);
});

test('store needs a uid or login name with the code', function () {
    postJson(action([SetPasswordController::class, 'store']), [
        'code' => 'AAAA-AAAA',
        'newPassword' => 'a-new-password-123',
    ])->assertJsonValidationErrors(['uid', 'loginName']);
});
