<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Http\Controllers\Users\AuthMethodController;
use CraftCms\Cms\Http\Middleware\Enforce2fa;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::get('/test-2fa', fn () => 'ok')->middleware(Enforce2fa::class);
});

test('allows guest through', function (): void {
    $this->get('/test-2fa')
        ->assertStatus(200)
        ->assertContent('ok');
});

test('allows user through when 2fa is disabled', function (): void {
    $user = UserModel::factory()->createElement();
    app(GeneralConfig::class)->security->disable2fa = true;

    $this->actingAs($user)
        ->get('/test-2fa')
        ->assertStatus(200)
        ->assertContent('ok');
});

test('allows user through when 2fa is not required', function (): void {
    $user = UserModel::factory()->createElement();
    // By default 2FA is not required for a standard user in Solo edition or if not configured

    $this->actingAs($user)
        ->get('/test-2fa')
        ->assertStatus(200)
        ->assertContent('ok');
});

test('sends an Inertia visit to a full page load of the 2fa setup screen', function (): void {
    $user = UserModel::factory()->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->get('/test-2fa')
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/test-2fa'));
});

test('redirects user to 2fa setup when required but not active', function (): void {
    $user = UserModel::factory()->createElement();

    // Force 2FA requirement for all users
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->get('/test-2fa')
        ->assertStatus(200)
        ->assertViewIs('_special.setup-2fa')
        ->assertHeader('Cache-Control', 'no-store, private')
        // A full document outside the Inertia shell, so its layout writes the `window.Craft` config the setup JS reads
        ->assertSee('window.Craft = {"', false)
        ->assertSee('"asciiCharMap":', false);
});

test('doesn’t reveal the control panel URL on the 2fa setup screen outside the control panel', function (): void {
    Cms::config()->routing->cpTrigger('secret-cp-trigger');
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs(UserModel::factory()->createElement())
        ->get('/test-2fa')
        ->assertOk()
        ->assertViewIs('_special.setup-2fa')
        ->assertSee('"actionUrl":', false)
        ->assertDontSee('secret-cp-trigger');
});

test('lets action requests through so the user can set up a method', function (): void {
    $user = UserModel::factory()->createElement(['admin' => true]);
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->postJson(action([AuthMethodController::class, 'listingHtml']))
        ->assertOk()
        ->assertJsonStructure(['html', 'headHtml', 'bodyHtml']);
});

test('allows user through when 2fa is required and active', function (): void {
    $user = UserModel::factory()->createElement();

    // Force 2FA requirement for all users
    ProjectConfig::set('users.require2fa', 'all');

    Authenticator::create([
        'userId' => $user->id,
        'auth2faSecret' => 'secret',
    ]);

    $this->actingAs($user)
        ->get('/test-2fa')
        ->assertStatus(200)
        ->assertContent('ok');
});

test('returns a json error when 2fa is required but not active', function (): void {
    $user = UserModel::factory()->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->getJson('/test-2fa')
        ->assertForbidden()
        ->assertExactJson(['message' => 'Your account requires two-step verification. Set it up before proceeding.']);
});

test('gates actions until 2fa is set up', function (string $action): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $user = UserModel::factory()->withPermissions(['accessCp', 'editUsers'])->createElement();
    $otherUser = UserModel::factory()->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->postJson('/'.app(Routes::class)->cpActionTriggerUriPrefix()."/$action", ['userId' => $otherUser->id])
        ->assertForbidden()
        ->assertExactJson(['message' => 'Your account requires two-step verification. Set it up before proceeding.']);
})->with(['users/save-user', 'users/send-password-reset-email']);

test('allows 2fa setup before 2fa is set up', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->postJson('/'.app(Routes::class)->cpActionTriggerUriPrefix().'/auth/method-listing-html')
        ->assertOk()
        ->assertJsonStructure(['html']);
});

test('serves icons on the site before 2fa is set up', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $user = UserModel::factory()->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->postJson('/'.app(Routes::class)->actionTriggerUriPrefix().'/app/icon-svg', ['icon' => 'info'])
        ->assertOk()
        ->assertJsonStructure(['iconSvg']);
});

test('allows confirming a password and logging out before 2fa is set up', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement();
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs($user)
        ->postJson(route('craft.cp.login.attempt'), ['loginName' => $user->email, 'password' => 'password'])
        ->assertOk();

    $this->actingAs($user)
        ->post(route('craft.cp.logout'))
        ->assertRedirect();

    $this->assertGuest();
});

test('only exempts the routes needed to sign in, set up 2fa, or log out', function (): void {
    $exempt = collect(app(Router::class)->getRoutes()->getRoutes())
        ->filter(fn (IlluminateRoute $route) => $route->getMetadata(Enforce2fa::METADATA) === true);

    expect($exempt->reject(fn (IlluminateRoute $route) => in_array(Enforce2fa::class, $route->excludedMiddleware())))->toBeEmpty()
        ->and($exempt->map(fn (IlluminateRoute $route) => $route->uri())->unique()->sort()->values()->all())->toBe(collect([
            '{actionTrigger}/auth/download-recovery-codes',
            '{actionTrigger}/auth/generate-recovery-codes',
            '{actionTrigger}/auth/method-listing-html',
            '{actionTrigger}/auth/method-setup-html',
            '{actionTrigger}/auth/remove-method',
            '{actionTrigger}/app/icon-svg',
            '{cpTrigger}/{actionTrigger}/app/icon-svg',
            '{actionTrigger}/auth/passkey-request-options',
            '{actionTrigger}/auth/verify-recovery-code',
            '{actionTrigger}/auth/verify-totp',
            '{actionTrigger}/users/confirm-password',
            '{actionTrigger}/users/get-elevated-session-timeout',
            '{actionTrigger}/users/login',
            '{actionTrigger}/users/login-methods',
            '{actionTrigger}/users/login-with-passkey',
            '{actionTrigger}/users/logout',
            '{actionTrigger}/users/redirect',
            '{actionTrigger}/users/renew-session',
            '{actionTrigger}/users/session-info',
            '{actionTrigger}/users/set-password',
            '{actionTrigger}/users/verify-email',
            '{cpTrigger}/login',
            '{cpTrigger}/logout',
            '{cpTrigger}/oauth/{provider}/redirect',
            '{cpTrigger}/set-password',
            '{cpTrigger}/verify-email',
            '{cpTrigger}/{actionTrigger}/auth/delete-passkey',
            '{cpTrigger}/{actionTrigger}/auth/download-recovery-codes',
            '{cpTrigger}/{actionTrigger}/auth/generate-recovery-codes',
            '{cpTrigger}/{actionTrigger}/auth/method-listing-html',
            '{cpTrigger}/{actionTrigger}/auth/method-setup-html',
            '{cpTrigger}/{actionTrigger}/auth/passkey-creation-options',
            '{cpTrigger}/{actionTrigger}/auth/passkey-request-options',
            '{cpTrigger}/{actionTrigger}/auth/remove-method',
            '{cpTrigger}/{actionTrigger}/auth/verify-passkey-creation',
            '{cpTrigger}/{actionTrigger}/auth/verify-recovery-code',
            '{cpTrigger}/{actionTrigger}/auth/verify-totp',
            '{cpTrigger}/{actionTrigger}/users/confirm-password',
            '{cpTrigger}/{actionTrigger}/users/get-elevated-session-timeout',
            '{cpTrigger}/{actionTrigger}/users/login',
            '{cpTrigger}/{actionTrigger}/users/login-methods',
            '{cpTrigger}/{actionTrigger}/users/login-with-passkey',
            '{cpTrigger}/{actionTrigger}/users/logout',
            '{cpTrigger}/{actionTrigger}/users/redirect',
            '{cpTrigger}/{actionTrigger}/users/renew-session',
            '{cpTrigger}/{actionTrigger}/users/session-info',
            '{cpTrigger}/{actionTrigger}/users/set-password',
            '{cpTrigger}/{actionTrigger}/users/verify-email',
            'logout',
            'oauth/{provider}/callback',
            'oauth/{provider}/redirect',
            'set-password',
            'verifyemail',
        ])->sort()->values()->all());
});

test('refuses control panel requests from users who can’t access the control panel when 2fa is required but not active', function (): void {
    $cpTrigger = Cms::config()->routing->cpTrigger;
    Route::get("$cpTrigger/test-2fa", fn () => 'ok')->middleware(Enforce2fa::class);
    ProjectConfig::set('users.require2fa', 'all');

    $this->actingAs(UserModel::factory()->createElement())
        ->get("/$cpTrigger/test-2fa")
        ->assertForbidden();

    $this->actingAs(UserModel::factory()->withPermissions(['accessCp'])->createElement())
        ->get("/$cpTrigger/test-2fa")
        ->assertOk()
        ->assertViewIs('_special.setup-2fa');
});

test('sends the control panel’s security headers with the 2fa setup screen and its json error', function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement();
    ProjectConfig::set('users.require2fa', 'all');
    $cpTrigger = Cms::config()->routing->cpTrigger;

    $responses = [
        $this->actingAs($user)->get("/$cpTrigger/dashboard")->assertOk()->assertViewIs('_special.setup-2fa'),
        $this->actingAs($user)->postJson('/'.app(Routes::class)->cpActionTriggerUriPrefix().'/users/save-user')->assertForbidden(),
    ];

    foreach ($responses as $response) {
        $response
            ->assertHeader('X-Robots-Tag', 'none')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Powered-By', 'Craft CMS');
    }
});
