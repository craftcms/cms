<?php

use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Methods\RecoveryCodes;
use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Users\PasswordController;
use CraftCms\Cms\Http\Controllers\Users\RecoveryCodesController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(UserModel::first());
    Session::passwordConfirmed();
});

it('requires login', function (): void {
    auth()->logout();

    get(action([PasswordController::class, 'index']))->assertRedirect(Cms::config()->routing->cpTrigger.'/login');
});

test('index', function (): void {
    get(action([PasswordController::class, 'index']))
        ->assertOk()
        ->assertSee(t('Password'));
});

it('requires login for requireReset', function (): void {
    auth()->logout();

    postJson(action([PasswordController::class, 'requireReset']))->assertUnauthorized();
});

it('requires login for removeResetRequirement', function (): void {
    auth()->logout();

    postJson(action([PasswordController::class, 'removeResetRequirement']))->assertUnauthorized();
});

it('requires administrateUsers permission for requireReset and removeResetRequirement', function (): void {
    Gate::before(function ($user, $ability): ?false {
        if ($ability === 'administrateUsers') {
            return false;
        }

        return null;
    });

    postJson(action([PasswordController::class, 'requireReset']), [
        'userId' => auth()->id(),
    ])->assertForbidden();

    postJson(action([PasswordController::class, 'removeResetRequirement']), [
        'userId' => auth()->id(),
    ])->assertForbidden();
});

it('validates userId exists for requireReset and removeResetRequirement', function (array $action): void {
    postJson(action($action), ['userId' => 999999])
        ->assertJsonValidationErrorFor('userId');
})->with([
    [[PasswordController::class, 'requireReset']],
    [[PasswordController::class, 'removeResetRequirement']],
]);

it('validates userId is required for requireReset and removeResetRequirement', function (array $action): void {
    postJson(action($action))->assertJsonValidationErrorFor('userId');
})->with([
    [[PasswordController::class, 'requireReset']],
    [[PasswordController::class, 'removeResetRequirement']],
]);

it('only lets admins change an admin’s password reset requirement', function (array $action): void {
    $admin = User::find()->admin()->first();
    actingAs(UserModel::factory()->withPermissions(['accessCp', 'administrateUsers'])->create());

    postJson(action($action), ['userId' => $admin->id])->assertForbidden();
})->with([
    [[PasswordController::class, 'requireReset']],
    [[PasswordController::class, 'removeResetRequirement']],
]);

test('requireReset sets passwordResetRequired to true', function (): void {
    $user = User::findOne();
    $user->passwordResetRequired = false;
    Elements::saveElement($user, false);
    $userId = $user->id;

    postJson(action([PasswordController::class, 'requireReset']), [
        'userId' => $userId,
    ])->assertOk();

    expect(User::find()->id($userId)->status(null)->addSelect('passwordResetRequired')->first()->passwordResetRequired)->toBeTrue();
});

test('removeResetRequirement sets passwordResetRequired to false', function (): void {
    $user = User::findOne();
    $user->passwordResetRequired = true;
    Elements::saveElement($user, false);
    $userId = $user->id;

    postJson(action([PasswordController::class, 'removeResetRequirement']), [
        'userId' => $userId,
    ])->assertOk();

    expect(User::find()->id($userId)->status(null)->addSelect('passwordResetRequired')->first()->passwordResetRequired)->toBeFalse();
});

it('requires login for passwordResetUrl', function (): void {
    auth()->logout();

    postJson(action([PasswordController::class, 'passwordResetUrl']))->assertUnauthorized();
});

it('requires administrateUsers permission for passwordResetUrl', function (): void {
    Gate::before(function ($user, $ability): ?false {
        if ($ability === 'administrateUsers') {
            return false;
        }

        return null;
    });

    postJson(action([PasswordController::class, 'passwordResetUrl']), [
        'userId' => auth()->id(),
    ])->assertForbidden();
});

it('validates userId exists for passwordResetUrl', function (): void {
    Session::passwordConfirmed();

    postJson(action([PasswordController::class, 'passwordResetUrl']), ['userId' => 999999])
        ->assertJsonValidationErrorFor('userId');
});

it('validates userId is required for passwordResetUrl', function (): void {
    Session::passwordConfirmed();

    postJson(action([PasswordController::class, 'passwordResetUrl']))
        ->assertJsonValidationErrorFor('userId');
});

it('requires password confirmation for passwordResetUrl', function (): void {
    Session::forget('auth.password_confirmed_at');

    postJson(action([PasswordController::class, 'passwordResetUrl']), [
        'userId' => auth()->id(),
    ])->assertBadRequest();
});

it('returns password reset URL when password is confirmed', function (): void {
    Session::passwordConfirmed();

    $user = User::findOne();

    postJson(action([PasswordController::class, 'passwordResetUrl']), [
        'userId' => $user->id,
    ])
        ->assertOk()
        ->assertJsonStructure(['url']);
});

it('returns password reset URL when current password is sent along', function (): void {
    $user = User::findOne();

    postJson(action([PasswordController::class, 'passwordResetUrl']), [
        'userId' => $user->id,
        'currentPassword' => 'craftcms2018!!',
    ])
        ->assertOk()
        ->assertJsonStructure(['url']);
});

it('allows anonymous access for sendPasswordResetEmail', function (): void {
    auth()->logout();

    $response = postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'loginName' => 'test@example.com',
    ]);

    expect($response->status())->not()->toBe(401);
});

it('sends password reset email for a valid loginName', function (): void {
    Notification::fake();
    auth()->logout();

    $user = UserModel::factory()->createElement();
    $user = User::find()->id($user->id)->one();

    postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'loginName' => $user->email,
    ])->assertOk();

    Notification::assertSentTo(
        UserModel::findOrFail($user->id),
        ResetPasswordNotification::class,
        fn ($notification, $channels) => in_array(MailChannel::class, $channels)
    );
});

it('requires loginName when not providing userId for sendPasswordResetEmail', function (): void {
    postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [])
        ->assertJsonValidationErrorFor('loginName');
});

it('returns error for invalid loginName on sendPasswordResetEmail', function (): void {
    Cms::config()->security->preventUserEnumeration = false;

    $response = postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'loginName' => 'nonexistent@example.com',
    ]);

    expect($response->json('message'))->toContain('Invalid username or email.');
});

it('validates loginName as email when useEmailAsUsername is true for sendPasswordResetEmail', function (): void {
    Cms::config()->users->useEmailAsUsername = true;

    postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'loginName' => 'not-an-email',
    ])->assertJsonValidationErrorFor('loginName');
});

it('accepts username when useEmailAsUsername is false for sendPasswordResetEmail', function (): void {
    Cms::config()->users->useEmailAsUsername = false;
    Cms::config()->security->preventUserEnumeration = false;

    // Should pass validation but fail because user doesn't exist
    $response = postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'loginName' => 'someusername',
    ]);

    // Should not be a validation error, but an "invalid user" error
    expect($response->json('message'))->toContain('Invalid username or email.');
});

it('returns error for non-existent userId when logged in with editUsers for sendPasswordResetEmail', function (): void {
    Edition::set(Edition::Pro);

    $user = User::find()->addSelect('password')->first();
    UserPermissions::saveUserPermissions($user->id, [
        'viewUsers',
        'editUsers',
    ]);

    postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
        'userId' => 999999,
    ])->assertBadRequest();
});

it('requires login for store', function (): void {
    auth()->logout();

    post(action([PasswordController::class, 'store']), [
        'newPassword' => 'validPassword123!',
    ])->assertRedirect(Cms::config()->routing->cpTrigger.'/'.CpAuthPath::Login->value);
});

it('requires password confirmation for store', function (): void {
    Session::forget('auth.password_confirmed_at');

    postJson(action([PasswordController::class, 'store']), [
        'newPassword' => 'validPassword123!',
    ])->assertStatus(423);
});

it('aborts for users without current password', function (): void {
    UserModel::first()->update(['password' => null]);

    actingAs(UserModel::first());

    post(action([PasswordController::class, 'store']), [
        'newPassword' => 'validPassword123!',
    ])->assertBadRequest();
});

it('returns to previous page when newPassword is empty', function (): void {
    post(action([PasswordController::class, 'store']), [
        'newPassword' => '',
    ])->assertRedirect();
});

it('validates newPassword meets requirements', function (): void {
    post(action([PasswordController::class, 'store']), [
        'newPassword' => 'short',
    ])->assertSessionHasErrors('newPassword');
});

it('successfully saves password', function (): void {
    $newPassword = 'NewValidPassword123!';

    post(action([PasswordController::class, 'store']), [
        'newPassword' => $newPassword,
    ])->assertRedirectBack()->assertSessionHasNoErrors();
});

it('logs out other devices when saving a password over HTTP', function (): void {
    // Other devices are only logged out outside the console
    (fn () => $this->isRunningInConsole = false)->call(app());
    $this->withoutMiddleware(PreventRequestForgery::class);
    Event::fake([OtherDeviceLogout::class]);

    post(action([PasswordController::class, 'store']), [
        'newPassword' => 'NewValidPassword123!',
    ])->assertRedirectBack()->assertSessionHasNoErrors();

    Event::assertDispatched(OtherDeviceLogout::class);
    expect(Hash::check('NewValidPassword123!', UserModel::first()->password))->toBeTrue();

    get(action([PasswordController::class, 'index']))->assertOk();
});

it('returns failure when save fails', function (): void {
    post(action([PasswordController::class, 'store']), [
        'newPassword' => 'short',
    ])->assertSessionHasErrors('newPassword');
});

describe('verifyPassword', function (): void {
    beforeEach(function (): void {
        actingAs(UserModel::first());
    });

    test('verifyPassword requires login', function (): void {
        auth()->logout();

        postJson(action([PasswordController::class, 'verifyPassword']))
            ->assertUnauthorized();
    });

    test('verifyPassword succeeds with correct password', function (): void {
        postJson(action([PasswordController::class, 'verifyPassword']), [
            'currentPassword' => 'craftcms2018!!',
        ])->assertOk();
    });

    test('verifyPassword accepts password parameter as fallback', function (): void {
        postJson(action([PasswordController::class, 'verifyPassword']), [
            'password' => 'craftcms2018!!',
        ])->assertOk();
    });

    test('verifyPassword fails with incorrect password', function (): void {
        postJson(action([PasswordController::class, 'verifyPassword']), [
            'currentPassword' => 'wrong-password',
        ])->assertBadRequest()
            ->assertJsonFragment(['message' => t('Invalid password.')]);
    });

    test('verifyPassword fails when no password provided', function (): void {
        postJson(action([PasswordController::class, 'verifyPassword']), [])->assertBadRequest()
            ->assertJsonFragment(['message' => t('Invalid password.')]);
    });
});

it('lists the recovery code download for users with active recovery codes', function (): void {
    // Recovery codes are only offered alongside another active method.
    Authenticator::create([
        'userId' => UserModel::first()->id,
        'auth2faSecret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
        'oldTimestamp' => 0,
    ]);
    postJson(action([RecoveryCodesController::class, 'generate']))->assertOk();

    get(action([PasswordController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('authMethods', fn ($methods) => collect($methods)
                ->firstWhere('type', RecoveryCodes::class)['actions'] === [[
                    'label' => t('Download codes'),
                    'icon' => 'download',
                    'action' => 'auth/download-recovery-codes',
                    'requireElevatedSession' => true,
                    'download' => true,
                ]]));
});

it('pads password reset requests to a random total time with preventUserEnumeration', function (bool $userExists): void {
    Notification::fake();
    auth()->logout();
    Cms::config()->security->preventUserEnumeration = true;
    $padding = fakeResponsePadding();
    $start = microtime(true) - 0.5;

    $this->withServerVariables(['REQUEST_TIME_FLOAT' => $start])
        ->postJson(action([PasswordController::class, 'sendPasswordResetEmail']), [
            'loginName' => $userExists ? UserModel::factory()->createElement()->email : 'nobody@example.com',
        ])->assertOk();

    expect($padding->respondedAt - $start)->toBeGreaterThanOrEqual(1.0)->toBeLessThanOrEqual(2.0);
})->with(['existing user' => true, 'unknown user' => false]);
