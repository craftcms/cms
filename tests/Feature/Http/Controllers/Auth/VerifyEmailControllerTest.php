<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Http\Controllers\Auth\VerifyEmailController;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\ResetPasswordNotification;
use CraftCms\Cms\User\Users as UsersService;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\site_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

test('show redirects for invalid user uid', function (): void {
    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ]))->assertRedirect(cp_url(CpAuthPath::Login->value));
});

test('show rejects array uid and code params', function (string $param): void {
    $user = User::findOne();
    $params = [
        'uid' => $user->uid,
        'code' => Users::setVerificationCodeOnUser($user),
    ];
    $params[$param] = [$params[$param]];

    getJson(cp_url(CpAuthPath::VerifyEmail->value, $params))
        ->assertJsonValidationErrors([$param]);
})->with(['uid', 'code']);

test('show redirects for invalid code', function (): void {
    $user = User::findOne();

    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ]))->assertRedirect(cp_url(CpAuthPath::Login->value));
});

test('show renders the control panel verification form with a control panel action for a valid token', function (): void {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);

    get(cp_url(CpAuthPath::VerifyEmail->value, [
        'uid' => $user->uid,
        'code' => $code,
    ]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/VerifyEmail')
            ->where('uid', $user->uid)
            ->where('code', $code)
            ->where('action', cp_url(CpAuthPath::VerifyEmail->value)));
});

test('show doesn’t reveal the control panel URL to a signed-in user on the site', function (): void {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);
    actingAs($user);

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $response = get(site_url('verifyemail', ['uid' => $user->uid, 'code' => $code]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/VerifyEmail')
            ->where('craft.currentUser.id', $user->id));

    expect(str_replace('\/', '/', $response->getContent()))
        ->not->toContain('/'.Cms::config()->routing->cpTrigger);
});

test('fallback template renders verify-email web component', function (): void {
    $html = TemplateMode::with(TemplateMode::Cp, fn () => view('craftcms::verify-email', [
        'uid' => 'user-uid',
        'code' => 'token-code',
        'errors' => new MessageBag(['code' => ['Invalid verification code.']]),
    ])->render());

    expect($html)->toContain('craft-verify-email-form');
    expect($html)->toContain('initial-error');
});

test('store validates required fields', function (): void {
    postJson(action([VerifyEmailController::class, 'store']), [])
        ->assertJsonValidationErrors(['code', 'uid']);

    postJson(action([VerifyEmailController::class, 'store']), [
        'code' => ['code'],
        'uid' => [User::findOne()->uid],
    ])->assertJsonValidationErrors(['code', 'uid']);
});

test('store aborts for invalid user uid', function (): void {
    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => 'invalid-uuid',
        'code' => 'some-code',
    ])->assertBadRequest();
});

test('store returns invalid token response for invalid code', function (): void {
    $user = User::findOne();

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => 'invalid-code',
    ])->assertBadRequest();
});

test('store verifies email when user has unverified email and is active', function (): void {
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

test('store renders the email-taken page when the new email can’t be verified', function (): void {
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

test('store refuses an email address another account has taken', function (): void {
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

test('store activates user when pending with no unverified email', function (): void {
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

test('store doesn’t activate a suspended pending user', function (?string $unverifiedEmail): void {
    $user = UserModel::factory()->createElement([
        'active' => false,
        'pending' => true,
        'suspended' => true,
    ]);
    $code = Users::setEmailVerificationCodeOnUser($user);
    UserModel::whereKey($user->id)->update(['unverifiedEmail' => $unverifiedEmail]);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertRedirect();

    expect(UserModel::whereKey($user->id)->first())
        ->suspended->toBeTrue()
        ->active->toBeFalse()
        ->pending->toBeTrue()
        ->email->toBe($unverifiedEmail ?? $user->email);
})->with([
    'no unverified email' => [null],
    'unverified email' => ['new.suspended@example.com'],
]);

test('store redirects user after verification', function (): void {
    $user = User::findOne();
    $code = Users::setEmailVerificationCodeOnUser($user);

    postJson(action([VerifyEmailController::class, 'store']), [
        'uid' => $user->uid,
        'code' => $code,
    ])->assertRedirect();
});

test('store refuses a password reset code', function (): void {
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
