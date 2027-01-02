<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Auth\Enums\CpAuthPath;
use CraftCms\Cms\Auth\Impersonation;
use CraftCms\Cms\Auth\Methods\TOTP;
use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Auth\Models\RecoveryCodes;
use CraftCms\Cms\Auth\TwoFactorRateLimiter;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Auth\LoginController;
use CraftCms\Cms\Http\Controllers\Auth\TwoFactorAuthenticationController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\site_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withServerVariables;
use function Pest\Laravel\withSession;

test('the site challenge redirects to sign-in without a recent pending user', function (array $session): void {
    Cms::config()->routing->loginPath = 'members/sign-in';
    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    Authenticator::create([
        'userId' => User::findOne()->id,
        'auth2faSecret' => 'secret',
    ]);
    withSession($session);

    get(site_url(CpAuthPath::TwoFactorChallenge->value))->assertRedirect('members/sign-in');
})->with([
    'guest' => [[]],
    'missing user' => fn () => ['user.pending_2fa_at' => now()->timestamp],
    'expired challenge' => fn () => ['user.id' => User::findOne()->id, 'user.pending_2fa_at' => now()->subMinutes(6)->timestamp],
]);

test('showForm redirects to login when user id in session is invalid', function (): void {
    withSession(['user.id' => 99999, 'user.pending_2fa_at' => now()->timestamp]);

    get(action([TwoFactorAuthenticationController::class, 'showForm']))
        ->assertRedirect(cp_url(CpAuthPath::Login->value));
});

test('showForm aborts when user has no active 2fa methods', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    get(action([TwoFactorAuthenticationController::class, 'showForm']))->assertBadRequest();
});

test('showForm aborts with invalid method class', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    get(action([TwoFactorAuthenticationController::class, 'showForm'], [
        'method' => 'InvalidMethodClass',
    ]))->assertBadRequest();
});

test('verify fails with invalid totp code', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => '000000',
    ])->assertBadRequest();
});

test('verifyRecoveryCode fails with invalid recovery code', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verifyRecoveryCode']), [
        'code' => 'invalid-recovery-code',
    ])->assertBadRequest();
});

test('verify returns success with valid TOTP code', function (): void {
    $user = User::findOne();
    $secret = (new Google2FA)->generateSecretKey();

    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => $secret,
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk();
});

test('verify rejects a user suspended after the first factor', function (): void {
    $user = User::findOne();
    $secret = (new Google2FA)->generateSecretKey();

    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => $secret,
    ]);

    withSession([
        'user.id' => $user->id,
        'user.pending_2fa_at' => now()->timestamp,
    ]);

    app(Users::class)->suspendUser($user);

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertBadRequest()
        ->assertJsonPath('message', 'Account suspended.');

    expect(Auth::check())->toBeFalse()
        ->and(session()->has('user.id'))->toBeFalse()
        ->and(session()->has('user.pending_2fa_at'))->toBeFalse();
});

test('verify preserves the remember-me choice', function (bool $remember): void {
    $user = User::findOne();
    $secret = (new Google2FA)->generateSecretKey();

    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => $secret,
    ]);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $user->email,
        'password' => 'craftcms2018!!',
        'rememberMe' => $remember,
    ])->assertRedirect();

    $response = postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk();

    $remember
        ? $response->assertCookie(Auth::guard()->getRecallerName())
        : $response->assertCookieMissing(Auth::guard()->getRecallerName());
})->with([
    'remembered' => true,
    'not remembered' => false,
]);

test('impersonation verifies the impersonator and retains the impersonated user', function (): void {
    $impersonator = User::findOne();
    $impersonatedUser = UserModel::factory()->createElement();
    $impersonatorSecret = (new Google2FA)->generateSecretKey();
    $impersonatedSecret = (new Google2FA)->generateSecretKey();

    Authenticator::create([
        'userId' => $impersonator->id,
        'auth2faSecret' => $impersonatorSecret,
    ]);
    Authenticator::create([
        'userId' => $impersonatedUser->id,
        'auth2faSecret' => $impersonatedSecret,
    ]);

    actingAs($impersonatedUser);
    app(Impersonation::class)->setImpersonatorId($impersonator->id);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $impersonator->email,
        'password' => 'craftcms2018!!',
        'forElevatedSession' => true,
        'rememberMe' => true,
    ])->assertRedirect();

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($impersonatedSecret),
    ])->assertBadRequest();

    $response = postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($impersonatorSecret),
    ])->assertOk();

    expect(Auth::id())->toBe($impersonatedUser->id);
    $response->assertCookieMissing(Auth::guard()->getRecallerName());
});

test('impersonation requires the impersonator second factor when the impersonated user has none', function (): void {
    $impersonator = User::findOne();
    $impersonatedUser = UserModel::factory()->createElement();
    $secret = (new Google2FA)->generateSecretKey();

    Authenticator::create([
        'userId' => $impersonator->id,
        'auth2faSecret' => $secret,
    ]);

    actingAs($impersonatedUser);
    app(Impersonation::class)->setImpersonatorId($impersonator->id);

    postJson(action([LoginController::class, 'attemptLogin']), [
        'loginName' => $impersonator->email,
        'password' => 'craftcms2018!!',
        'forElevatedSession' => true,
    ])->assertRedirect();

    expect(session('user.id'))->toBe($impersonator->id)
        ->and(session('user.login_id'))->toBe($impersonatedUser->id);

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk();

    expect(Auth::id())->toBe($impersonatedUser->id);
});

test('verifyRecoveryCode returns success with valid recovery code', function (): void {
    $user = User::findOne();

    RecoveryCodes::create([
        'userId' => $user->id,
        'recoveryCodes' => ['abc123-def456'],
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verifyRecoveryCode']), [
        'code' => 'abc123-def456',
    ])->assertOk();

    expect(RecoveryCodes::where('userId', $user->id)->first()->recoveryCodes)->toBe([false]);
});

test('verify requires code parameter', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [])
        ->assertJsonValidationErrorFor('code');
});

test('verifyRecoveryCode requires code parameter', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    postJson(action([TwoFactorAuthenticationController::class, 'verifyRecoveryCode']), [])
        ->assertJsonValidationErrorFor('code');
});

test('verification routes share a two-factor rate limit', function (): void {
    $totpRoute = Route::getRoutes()->getByAction(TwoFactorAuthenticationController::class.'@verify');
    $recoveryCodeRoute = Route::getRoutes()->getByAction(TwoFactorAuthenticationController::class.'@verifyRecoveryCode');

    expect($totpRoute->middleware())->toContain('throttle:'.TwoFactorRateLimiter::NAME)
        ->and($recoveryCodeRoute->middleware())->toContain('throttle:'.TwoFactorRateLimiter::NAME);
});

test('TOTP and recovery code verification share an attempt budget', function (): void {
    $user = User::findOne();
    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);
    withServerVariables(['REMOTE_ADDR' => '192.0.2.42']);

    foreach (range(1, 3) as $_) {
        postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
            'code' => '000000',
        ])->assertBadRequest();
    }

    foreach (range(1, 2) as $_) {
        postJson(action([TwoFactorAuthenticationController::class, 'verifyRecoveryCode']), [
            'code' => 'invalid-recovery-code',
        ])->assertBadRequest();
    }

    postJson(action([TwoFactorAuthenticationController::class, 'verify']), [
        'code' => '000000',
    ])->assertTooManyRequests();
});

test('showForm handles JSON requests', function (): void {
    $user = User::findOne();
    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    getJson(action([TwoFactorAuthenticationController::class, 'showForm']))
        ->assertJsonStructure(['authMethod', 'otherMethods', 'authForm', 'returnUrl']);
});

test('showForm renders the sign-in page with the challenge for browsers', function (bool $cp): void {
    Cms::config()->routing->loginPath = 'login';

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $user = User::findOne();
    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);
    RecoveryCodes::create([
        'userId' => $user->id,
        'recoveryCodes' => ['abc123-def456'],
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    $params = ['returnUrl' => 'https://localhost/account'];

    $response = get($cp
        ? cp_url(CpAuthPath::TwoFactorChallenge->value, $params)
        : site_url(CpAuthPath::TwoFactorChallenge->value, $params));

    $response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Login')
            ->where('authFormData.authMethod', TOTP::class)
            ->where('authFormData.returnUrl', 'https://localhost/account')
            ->where('authFormData.otherMethods.0.url', $cp
                ? cp_url(CpAuthPath::TwoFactorChallenge->value, ['method' => 'recovery-codes', ...$params])
                : site_url(CpAuthPath::TwoFactorChallenge->value, ['method' => 'recovery-codes', ...$params])));

    if (! $cp) {
        expect(str_replace('\/', '/', $response->getContent()))
            ->not->toContain('/'.Cms::config()->routing->cpTrigger);
    }
})->with([
    'site' => false,
    'control panel' => true,
]);

test('showForm passes the challenge to a site template', function (): void {
    Cms::config()->routing->loginPath = 'login';

    Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');

    $templatesDir = sys_get_temp_dir().'/craft-2fa-template-test-'.uniqid();
    File::ensureDirectoryExists($templatesDir);
    File::put($templatesDir.'/two-factor-challenge.twig', 'challenge {{ authFormData.returnUrl }} {{ action }}');
    Aliases::set('@templates', $templatesDir);
    TemplateMode::set(TemplateMode::Site);

    $user = User::findOne();
    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    try {
        get(site_url(CpAuthPath::TwoFactorChallenge->value, ['returnUrl' => 'https://localhost/account']))
            ->assertOk()
            ->assertSeeText('challenge https://localhost/account '.action_url('users/login'));
    } finally {
        File::deleteDirectory($templatesDir);
    }
});

test('showForm rejects array parameters', function (string $param): void {
    $user = User::findOne();
    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    getJson(action([TwoFactorAuthenticationController::class, 'showForm'], [
        $param => ['x'],
    ]))->assertBadRequest();
})->with(['method', 'returnUrl']);

test('showForm strips a javascript: returnUrl', function (string $returnUrl): void {
    $user = User::findOne();
    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);

    withSession(['user.id' => $user->id, 'user.pending_2fa_at' => now()->timestamp]);

    $response = getJson(action([TwoFactorAuthenticationController::class, 'showForm'], [
        'returnUrl' => $returnUrl,
    ]))->assertOk();

    expect($response->json('returnUrl'))
        ->not->toContain('javascript:');
})->with([
    'javascript:alert(1)',
    "java\tscript:alert(1)",
    'JAVASCRIPT:alert(1)',
]);
