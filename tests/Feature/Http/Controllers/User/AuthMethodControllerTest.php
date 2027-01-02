<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Methods\RecoveryCodes;
use CraftCms\Cms\Auth\Methods\TOTP;
use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\Users\AuthMethodController;
use CraftCms\Cms\Route\Routes;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Session;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    Session::passwordConfirmed();
});

it('requires login', function (): void {
    auth()->logout();

    postJson(action([AuthMethodController::class, 'setupHtml']), ['method' => 'SomeMethod'])
        ->assertUnauthorized();

    postJson(action([AuthMethodController::class, 'listingHtml']))
        ->assertUnauthorized();

    postJson(action([AuthMethodController::class, 'destroy']), ['method' => 'SomeMethod'])
        ->assertUnauthorized();
});

describe('setupHtml', function (): void {
    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');
        Authenticator::create(['userId' => User::findOne()->id, 'auth2faSecret' => 'JBSWY3DPEHPK3PXP']);

        postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => TOTP::class,
        ])
            ->assertStatus(423)
            ->assertDontSee('JBSW');
    });

    it('validates method parameter is required', function (): void {
        postJson(action([AuthMethodController::class, 'setupHtml']), [])
            ->assertJsonValidationErrorFor('method');
    });

    it('returns setup HTML for valid method', function (): void {
        postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => RecoveryCodes::class,
        ])
            ->assertOk()
            ->assertJsonStructure([
                'containerId',
                'html',
                'headHtml',
                'bodyHtml',
                'methodName',
            ]);
    });

    it('generates unique container ID', function (): void {
        $response1 = postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => RecoveryCodes::class,
        ])->json();

        $response2 = postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => RecoveryCodes::class,
        ])->json();

        expect($response1['containerId'])->not->toBe($response2['containerId']);
    });

    it('returns method display name', function (): void {
        postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => RecoveryCodes::class,
        ])
            ->assertOk()
            ->assertJsonPath('methodName', 'Recovery Codes');
    });

    it('sends the setup scripts in bodyHtml, since the slideout doesn’t run scripts in its html', function (): void {
        $data = postJson(action([AuthMethodController::class, 'setupHtml']), [
            'method' => TOTP::class,
        ])->assertOk()->json();

        expect($data['html'])->not->toContain('<script')
            ->and($data['bodyHtml'])->toContain('login-verified');
    });
});

describe('listingHtml', function (): void {
    it('returns auth methods listing HTML', function (): void {
        postJson(action([AuthMethodController::class, 'listingHtml']))
            ->assertOk()
            ->assertJsonStructure([
                'html',
                'headHtml',
                'bodyHtml',
            ]);
    });

    it('renders active methods’ action menu buttons as HTML', function (): void {
        app(AuthMethods::class)->getMethod(RecoveryCodes::class)->generateRecoveryCodes();
        Authenticator::create(['userId' => User::findOne()->id, 'auth2faSecret' => 'secret']);

        postJson(action([AuthMethodController::class, 'listingHtml']))
            ->assertOk()
            ->assertJsonPath('html', fn (string $html): bool => substr_count($html, '<craft-button') === 2 &&
                ! str_contains($html, '&lt;craft-button'));
    });
});

describe('destroy', function (): void {
    it('requires password confirmation', function (): void {
        Session::forget('auth.password_confirmed_at');

        postJson(action([AuthMethodController::class, 'destroy']), [
            'method' => RecoveryCodes::class,
        ])->assertStatus(423);
    });

    it('validates method parameter is required', function (): void {
        postJson(action([AuthMethodController::class, 'destroy']), [])
            ->assertJsonValidationErrorFor('method');
    });

    it('removes authentication method successfully', function (): void {
        // First, add the method
        $auth = app(AuthMethods::class);
        $recoveryCodes = $auth->getMethod(RecoveryCodes::class);
        $recoveryCodes->generateRecoveryCodes();

        expect($recoveryCodes->isActive())->toBeTrue();

        // Now remove it
        postJson(action([AuthMethodController::class, 'destroy']), [
            'method' => RecoveryCodes::class,
        ])
            ->assertOk()
            ->assertJson(['message' => 'Authentication method removed.']);

        // Verify it's removed
        $recoveryCodes = $auth->getMethod(RecoveryCodes::class);
        expect($recoveryCodes->isActive())->toBeFalse();
    });
});

it('lets front-end users manage their auth methods through site action URLs only', function (): void {
    actingAs(UserModel::factory()->createElement());
    Session::passwordConfirmed();
    $actionTrigger = app(Routes::class)->actionTriggerUriPrefix();

    postJson("/$actionTrigger/auth/method-listing-html")->assertOk()->assertJsonStructure(['html']);
    postJson("/$actionTrigger/auth/method-setup-html", ['method' => TOTP::class])->assertOk();

    // Their recovery codes form posts to the site action URL, not the control panel’s
    postJson("/$actionTrigger/auth/method-setup-html", ['method' => RecoveryCodes::class])
        ->assertOk()
        ->assertJsonPath('html', fn (string $html): bool => str_contains($html, 'action="'.Url::actionUrl('auth/generate-recovery-codes').'"') &&
            ! str_contains($html, Cms::config()->routing->cpTrigger));

    postJson('/'.app(Routes::class)->cpActionTriggerUriPrefix().'/auth/method-listing-html')->assertForbidden();
});
