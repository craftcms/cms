<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Auth\SetPasswordController;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\VerifyEmailNotification;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

test('show validates required uid and code parameters', function (): void {
    getJson(action([SetPasswordController::class, 'show']))
        ->assertJsonValidationErrors(['uid', 'code']);
});

test('show returns invalid token response for invalid user uid', function (): void {
    get(cp_url(CpAuthPath::SetPassword->value, [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ]))->assertRedirect();
});

test('show rejects array uid and code params', function (string $param): void {
    $user = User::findOne();
    $params = [
        'uid' => $user->uid,
        'code' => Users::setVerificationCodeOnUser($user),
    ];
    $params[$param] = [$params[$param]];

    getJson(cp_url(CpAuthPath::SetPassword->value, $params))
        ->assertJsonValidationErrors([$param]);
})->with(['uid', 'code']);

test('show returns invalid token response for invalid code', function (): void {
    $user = User::findOne();

    get(cp_url(CpAuthPath::SetPassword->value, [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ]))->assertRedirect();
});

test('show redirects invalid site password reset links to the homepage when no redirect paths are configured', function (): void {
    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $user = User::findOne();

    get("/set-password?uid=$user->uid&code=invalid-code")
        ->assertRedirect('https://localhost');
});

test('show renders set-password view for valid token', function (): void {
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

test('fallback template renders set-password web component', function (): void {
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

test('store validates required fields', function (): void {
    postJson(action([SetPasswordController::class, 'store']), [])
        ->assertJsonValidationErrors(['uid', 'code', 'newPassword']);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => [User::findOne()->uid],
        'code' => ['code'],
        'newPassword' => 'NewPassword123!',
    ])->assertJsonValidationErrors(['uid', 'code']);
});

test('store validates password meets requirements', function (): void {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'short',
    ])->assertJsonValidationErrors(['newPassword']);
});

test('store aborts for invalid user uid', function (): void {
    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
        'newPassword' => 'validpassword123!',
    ])->assertBadRequest();
});

test('store returns invalid token response for invalid code', function (): void {
    $user = User::findOne();

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'invalid-code',
        'newPassword' => 'validpassword123!',
    ])->assertBadRequest();
});

test('store successfully sets password with valid token', function (): void {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'newvalidpassword123!',
    ])->assertOk();
});

test('store returns user status on success', function (): void {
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

test('show validates code format', function (): void {
    $user = User::findOne();

    getJson(action([SetPasswordController::class, 'show'], [
        'uid' => $user->uid,
        'code' => '', // Empty code
    ]))->assertJsonValidationErrors(['code']);
});

test('store handles very long passwords', function (): void {
    $user = User::findOne();
    $code = Users::setVerificationCodeOnUser($user);

    $longPassword = str_repeat('a', 255).'!1A';

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => $longPassword,
    ])->assertJsonValidationErrorFor('newPassword');
});

test('store refuses an email verification code', function (): void {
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

test('store unlocks a locked user, even when only an admin could unlock them', function (): void {
    Cms::config()->security->cooldownDuration = 0;
    $user = User::findOne();
    UserModel::whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now('UTC')]);
    $code = Users::setVerificationCodeOnUser($user);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
        'newPassword' => 'newvalidpassword123!',
    ])->assertOk();

    expect(UserModel::findOrFail($user->id))
        ->locked->toBeFalse()
        ->lockoutDate->toBeNull();
});

test('store leaves a locked user locked when the code is invalid', function (): void {
    $user = User::findOne();
    UserModel::whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now('UTC')]);

    postJson(action([SetPasswordController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'invalid-code',
        'newPassword' => 'newvalidpassword123!',
    ])->assertBadRequest();

    expect(UserModel::findOrFail($user->id)->locked)->toBeTrue();
});
