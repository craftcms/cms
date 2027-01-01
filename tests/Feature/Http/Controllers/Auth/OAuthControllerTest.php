<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Models\Authenticator;
use CraftCms\Cms\Auth\OAuth\OAuth;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Users\SignInProvidersController;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomIdentityResolver;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomUserGroupResolver;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomUserPopulator;
use CraftCms\Cms\Tests\TestClasses\OAuth\CustomUserResolver;
use CraftCms\Cms\Tests\TestClasses\OAuth\FakeOAuthProvider;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Two\InvalidStateException;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    Edition::set(Edition::Pro);
    ProjectConfig::set('users.allowPublicRegistration', true);

    FakeOAuthProvider::reset();
    CustomUserResolver::reset();
    CustomUserGroupResolver::reset();

    app(GeneralConfig::class)->users->oauthProviders([]);
});

function configureOAuthControllerProvider(array $config = [], array $handles = ['test']): void
{
    app(GeneralConfig::class)->users->oauthProviders(array_fill_keys($handles, array_merge([
        'driver' => FakeOAuthProvider::class,
        'clientId' => 'client-id',
        'clientSecret' => 'client-secret',
        'label' => 'Continue with Test OAuth',
    ], $config)));
}

function oauthControllerRedirectUrl(bool $isCpRequest = false, string $provider = 'test'): string
{
    return $isCpRequest
        ? cp_url("oauth/$provider/redirect")
        : "oauth/$provider/redirect";
}

function oauthControllerCallbackUrl(bool $isCpRequest = false, string $provider = 'test'): string
{
    return $isCpRequest
        ? cp_url("oauth/$provider/callback")
        : "oauth/$provider/callback";
}

function oauthControllerLoginUrl(bool $isCpRequest): string
{
    if ($isCpRequest) {
        return cp_url('login');
    }

    return Url::siteUrl(app(GeneralConfig::class)->routing->getLoginPath() ?: '');
}

function completeOAuthControllerCallback(
    array $attributes = [],
    bool $isCpRequest = false,
    string $provider = 'test',
) {
    FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser($attributes);

    get(oauthControllerRedirectUrl($isCpRequest, $provider));

    return get(oauthControllerCallbackUrl($isCpRequest, $provider));
}

function oauthControllerHasLinkedIdentity(string $provider, string $identity, int $userId): bool
{
    return DB::table(Table::SSO_IDENTITIES)
        ->where('provider', $provider)
        ->where('identityId', $identity)
        ->where('userId', $userId)
        ->exists();
}

function oauthControllerHasGroupAssignment(int $userId, int $groupId): bool
{
    return DB::table(Table::USERGROUPS_USERS)
        ->where('userId', $userId)
        ->where('groupId', $groupId)
        ->exists();
}

describe('redirect flow', function () {
    test('redirect preserves the cp callback context and redirects to the provider', function () {
        configureOAuthControllerProvider();

        get(oauthControllerRedirectUrl(true))
            ->assertRedirect('https://provider.test/oauth/authorize');

        expect(session()->has('auth.context'))->toBeFalse()
            ->and(session('url.intended'))->toContain(app(GeneralConfig::class)->routing->getPostCpLoginRedirect());
    });

    test('redirect sends inertia visits to the provider with a full page load', function () {
        configureOAuthControllerProvider();

        get(oauthControllerRedirectUrl(true), ['X-Inertia' => 'true'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', 'https://provider.test/oauth/authorize');
    });

    test('unknown providers return 404', function () {
        get('oauth/missing')->assertNotFound();
    });
});

describe('callback flow', function () {
    test('callback rejects user creation without maintenance access', function (bool $isCpRequest) {
        configureOAuthControllerProvider([
            'createsUsers' => true,
            'controlsAccess' => true,
        ]);
        app()->maintenanceMode()->activate([]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-maintenance',
            'email' => 'oauth-maintenance@example.com',
        ], $isCpRequest)
            ->assertRedirect(oauthControllerLoginUrl($isCpRequest))
            ->assertSessionHas('errorCode', ($isCpRequest ? AuthError::NoCpOfflineAccess : AuthError::NoSiteOfflineAccess)->value);

        expect(User::find()->email('oauth-maintenance@example.com')->status(null)->first())->toBeNull()
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-maintenance', 1))->toBeFalse()
            ->and(Auth::guest())->toBeTrue();
    })->with(['site' => false, 'CP' => true]);

    test('redirect and callback work for users who still need to set up 2fa', function (bool $isCpRequest) {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        actingAs($user);
        ProjectConfig::set('users.require2fa', 'all');
        configureOAuthControllerProvider(['trustsEmail' => true]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-pending-2fa',
            'email' => $user->email,
        ], $isCpRequest)->assertRedirect();

        expect(Auth::id())->toBe($user->id)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-pending-2fa', $user->id))->toBeTrue();
    })->with(['site' => false, 'CP' => true]);

    test('callback rejects identity connections without control panel maintenance access', function () {
        $user = UserModel::factory()
            ->active()
            ->withPermissions(['accessCp'])
            ->createElement();
        actingAs($user);
        configureOAuthControllerProvider();
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-connect-maintenance',
            'email' => $user->email,
        ]);
        session()->put(OAuth::CONNECT_SESSION_KEY, [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => true,
        ]);
        app()->maintenanceMode()->activate([]);

        get(oauthControllerCallbackUrl(true))
            ->assertRedirect(action([SignInProvidersController::class, 'index']))
            ->assertCpMessage(fn (array $message): bool => $message['type'] === 'error'
                && str_contains($message['message'], 'control panel')
                && str_contains($message['message'], 'maintenance mode'));

        expect(oauthControllerHasLinkedIdentity('test', 'provider-connect-maintenance', $user->id))->toBeFalse()
            ->and(Auth::id())->toBe($user->id);
    });

    test('site callbacks ignore an abandoned identity connection', function (string $provider) {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        actingAs($user);
        configureOAuthControllerProvider(['trustsEmail' => true], ['test', 'other']);
        $connectRequest = [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => true,
        ];
        session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-user-site',
            'email' => $user->email,
        ]);

        get(oauthControllerCallbackUrl(provider: $provider))
            ->assertRedirect(Url::siteUrl(app(GeneralConfig::class)->routing->getPostLoginRedirect()));

        expect(Auth::id())->toBe($user->id)
            ->and(oauthControllerHasLinkedIdentity($provider, 'provider-user-site', $user->id))->toBeTrue()
            ->and(session(OAuth::CONNECT_SESSION_KEY))->toBe($connectRequest);
    })->with(['same provider' => 'test', 'other provider' => 'other']);

    test('site callback leaves a control panel connection alone', function (bool $providerFails) {
        $cpUser = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        $siteUser = UserModel::factory()->active()->createElement();
        configureOAuthControllerProvider(['trustsEmail' => true]);
        $connectRequest = [
            'provider' => 'test',
            'userId' => $cpUser->id,
            'cp' => true,
        ];
        session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-site-user',
            'email' => $siteUser->email,
        ]);

        if ($providerFails) {
            FakeOAuthProvider::$exception = new InvalidStateException;
        }

        get(oauthControllerCallbackUrl())->assertRedirect($providerFails
            ? oauthControllerLoginUrl(false)
            : Url::siteUrl(app(GeneralConfig::class)->routing->getPostLoginRedirect()));

        expect(Auth::id())->toBe($providerFails ? null : $siteUser->id)
            ->and(session(OAuth::CONNECT_SESSION_KEY))->toBe($connectRequest);
    })->with(['provider succeeds' => false, 'provider fails' => true]);

    test('stateless provider callbacks leave a pending connection alone', function (bool $providerFails) {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        app(GeneralConfig::class)->users->oauthProviders([
            'test' => [
                'driver' => FakeOAuthProvider::class,
                'clientId' => 'client-id',
                'clientSecret' => 'client-secret',
            ],
            'sso' => [
                'driver' => FakeOAuthProvider::class,
                'clientId' => 'client-id',
                'clientSecret' => 'client-secret',
                'trustsEmail' => true,
                'stateless' => true,
            ],
        ]);
        $connectRequest = [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => true,
        ];
        session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-sso-user',
            'email' => $user->email,
        ]);

        if ($providerFails) {
            FakeOAuthProvider::$exception = new InvalidStateException;
        }

        // Provider-initiated sign-ins arrive at the callback without going through `redirect()`.
        get(oauthControllerCallbackUrl(true, 'sso'))->assertRedirect($providerFails
            ? oauthControllerLoginUrl(true)
            : Url::cpUrl(app(GeneralConfig::class)->routing->getPostCpLoginRedirect()));

        expect(Auth::id())->toBe($providerFails ? null : $user->id)
            ->and(session(OAuth::CONNECT_SESSION_KEY))->toBe($connectRequest);
    })->with(['provider succeeds' => false, 'provider fails' => true]);

    test('starting a sign-in abandons an unfinished connection', function () {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        configureOAuthControllerProvider(['trustsEmail' => true]);
        session()->put(OAuth::CONNECT_SESSION_KEY, [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-cp-user',
            'email' => $user->email,
        ], true)->assertRedirect(Url::cpUrl(app(GeneralConfig::class)->routing->getPostCpLoginRedirect()));

        expect(Auth::id())->toBe($user->id)
            ->and(session()->has(OAuth::CONNECT_SESSION_KEY))->toBeFalse();
    });

    test('starting a stateless sign-in keeps an unfinished connection', function () {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        configureOAuthControllerProvider(['stateless' => true]);
        $connectRequest = [
            'provider' => 'other',
            'userId' => $user->id,
            'cp' => true,
        ];
        session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);

        get(oauthControllerRedirectUrl(true))->assertRedirect();

        expect(session(OAuth::CONNECT_SESSION_KEY))->toBe($connectRequest);
    });

    test('site callback finishes a connection that started on the site', function () {
        $user = UserModel::factory()->active()->createElement();
        actingAs($user);
        configureOAuthControllerProvider(['trustsEmail' => true]);
        session()->put(OAuth::CONNECT_SESSION_KEY, [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => false,
        ]);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-site-connection',
            'email' => 'someone-else@example.com',
        ]);

        get(oauthControllerCallbackUrl())->assertRedirect();

        expect(Auth::id())->toBe($user->id)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-site-connection', $user->id))->toBeTrue()
            ->and(session()->has(OAuth::CONNECT_SESSION_KEY))->toBeFalse();
    });

    test('control panel callback leaves a site connection alone', function () {
        $user = UserModel::factory()->active()->withPermissions(['accessCp'])->createElement();
        configureOAuthControllerProvider(['trustsEmail' => true]);
        $connectRequest = [
            'provider' => 'test',
            'userId' => $user->id,
            'cp' => false,
        ];
        session()->put(OAuth::CONNECT_SESSION_KEY, $connectRequest);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-cp-user',
            'email' => $user->email,
        ]);

        get(oauthControllerCallbackUrl(true))
            ->assertRedirect(Url::cpUrl(app(GeneralConfig::class)->routing->getPostCpLoginRedirect()));

        expect(Auth::id())->toBe($user->id)
            ->and(session(OAuth::CONNECT_SESSION_KEY))->toBe($connectRequest);
    });

    test('callback creates a new user, links the identity, and assigns groups', function () {
        UserGroups::saveGroup($group = new UserGroup([
            'name' => 'Members',
            'handle' => 'members',
        ]));

        configureOAuthControllerProvider([
            'groups' => [$group->handle],
            'controlsAccess' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-1',
            'email' => 'oauth-created@example.com',
            'name' => 'OAuth Created',
        ])->assertRedirect();

        $user = User::find()->email('oauth-created@example.com')->status(null)->first();

        expect(Auth::check())->toBeTrue()
            ->and($user)->not()->toBeNull()
            ->and($user->active)->toBeTrue()
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-1', $user->id))->toBeTrue()
            ->and(oauthControllerHasGroupAssignment($user->id, $group->id))->toBeTrue();
    });

    test('redirect and callback work under the base path of a site', function () {
        Site::factory()->create(['baseUrl' => 'https://localhost/fr']);
        Sites::refreshSites();
        Route::middleware(['web', 'craft', 'craft.web'])->group(dirname(__DIR__, 5).'/routes/web.php');
        configureOAuthControllerProvider(['controlsAccess' => true]);
        FakeOAuthProvider::$fakeUser = FakeOAuthProvider::fakeUser([
            'id' => 'provider-user-fr',
            'email' => 'oauth-fr@example.com',
        ]);

        get('https://localhost/fr/oauth/test/redirect')
            ->assertRedirect('https://provider.test/oauth/authorize');
        get('https://localhost/fr/oauth/test/callback')
            ->assertRedirect();

        $user = User::find()->email('oauth-fr@example.com')->status(null)->first();

        expect(Auth::id())->toBe($user?->id)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-fr', $user->id))->toBeTrue();
    });

    test('callback blocks new user creation when policy disallows it', function (array $scenario) {
        ProjectConfig::set('users.allowPublicRegistration', $scenario['allowPublicRegistration']);

        configureOAuthControllerProvider($scenario['providerConfig']);

        completeOAuthControllerCallback([
            'id' => $scenario['identity'],
            'email' => $scenario['email'],
        ])
            ->assertRedirect(oauthControllerLoginUrl(false))
            ->assertCpMessage('error', $scenario['expectedError']);

        expect(User::find()->email($scenario['email'])->status(null)->first())->toBeNull()
            ->and(Auth::check())->toBeFalse();
    })->with([
        'public registration disabled' => [[
            'allowPublicRegistration' => false,
            'providerConfig' => [],
            'identity' => 'provider-user-no-public-registration',
            'email' => 'oauth-disabled@example.com',
            'expectedError' => 'Public registration is not allowed.',
        ]],
        'provider user creation disabled' => [[
            'allowPublicRegistration' => true,
            'providerConfig' => ['createsUsers' => false],
            'identity' => 'provider-user-creates-users-disabled',
            'email' => 'oauth-provider-disabled@example.com',
            'expectedError' => 'This OAuth provider cannot create new users.',
        ]],
    ]);

    test('callback can create a new user when provider user creation is explicitly enabled', function () {
        ProjectConfig::set('users.allowPublicRegistration', false);

        configureOAuthControllerProvider([
            'createsUsers' => true,
            'controlsAccess' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-creates-users-enabled',
            'email' => 'oauth-provider-enabled@example.com',
            'name' => 'OAuth Provider Enabled',
        ])->assertRedirect();

        $user = User::find()->email('oauth-provider-enabled@example.com')->status(null)->first();

        expect(Auth::check())->toBeTrue()
            ->and($user)->not()->toBeNull()
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-creates-users-enabled', $user->id))->toBeTrue();
    });

    test('callback still links an existing user when public registration is disabled', function () {
        ProjectConfig::set('users.allowPublicRegistration', false);

        $user = UserModel::factory()->active()->createElement([
            'email' => 'existing-no-registration@example.com',
            'username' => 'existing-no-registration',
        ]);

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-existing-no-registration',
            'email' => 'existing-no-registration@example.com',
        ])->assertRedirect();

        expect(Auth::id())->toBe($user->id)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-existing-no-registration', $user->id))->toBeTrue();
    });

    test('callback links an existing user by email fallback for trusted providers', function () {
        $user = UserModel::factory()->active()->createElement([
            'email' => 'existing@example.com',
            'username' => 'existing-user',
        ]);

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-2',
            'email' => 'existing@example.com',
        ])->assertRedirect();

        expect(Auth::id())->toBe($user->id)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-2', $user->id))->toBeTrue();
    });

    test('callback rejects unavailable users', function (array $elementAttributes, array $userAttributes, AuthError $error, ?int $cooldown, bool $isCpRequest) {
        app(GeneralConfig::class)->security->cooldownDuration = $cooldown;
        $user = UserModel::factory()->active()->createElement([
            'email' => 'unavailable@example.com',
            'username' => 'unavailable-user',
        ]);

        DB::table(Table::ELEMENTS)
            ->where('id', $user->id)
            ->update(['enabled' => true, ...$elementAttributes]);
        DB::table(Table::USERS)->where('id', $user->id)->update(['lockoutDate' => now('UTC'), ...$userAttributes]);

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-unavailable',
            'email' => 'unavailable@example.com',
        ], $isCpRequest)
            ->assertRedirect(oauthControllerLoginUrl($isCpRequest))
            ->assertSessionHas('errorCode', $error->value);

        expect(Auth::check())->toBeFalse()
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-unavailable', $user->id))->toBeFalse();
    })->with([
        'disabled' => [['enabled' => false], [], AuthError::InvalidCredentials, null],
        'archived' => [['archived' => true], [], AuthError::InvalidCredentials, null],
        'inactive' => [[], ['active' => false], AuthError::InvalidCredentials, null],
        'pending before lock' => [[], ['pending' => true, 'locked' => true], AuthError::PendingVerification, null],
        'suspended before pending' => [[], ['suspended' => true, 'pending' => true], AuthError::AccountSuspended, null],
        'lock before reset' => [[], ['locked' => true, 'passwordResetRequired' => true], AuthError::AccountLocked, null],
        'cooldown' => [[], ['locked' => true], AuthError::AccountCooldown, 60],
        'reset before CP permission' => [[], ['passwordResetRequired' => true], AuthError::PasswordResetRequired, null],
    ])->with(['site' => false, 'CP' => true]);

    test('callback does not link an existing user by email fallback for untrusted providers', function () {
        $user = UserModel::factory()->active()->createElement([
            'email' => 'existing-untrusted@example.com',
            'username' => 'existing-untrusted-user',
        ]);

        configureOAuthControllerProvider();

        completeOAuthControllerCallback([
            'id' => 'provider-user-untrusted-email',
            'email' => 'existing-untrusted@example.com',
        ])->assertRedirect();

        expect(Auth::check())->toBeFalse()
            ->and(User::find()->email(Query::escapeParam('existing-untrusted@example.com'))->status(null)->count())->toBe(1)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-untrusted-email', $user->id))->toBeFalse();
    });

    test('auth context determines whether a non-cp user can sign in', function (
        bool $isCpRequest,
        bool $shouldAuthenticate,
        bool $redirectsToCpLogin,
    ) {
        $user = UserModel::factory()->active()->createElement([
            'email' => 'context-user@example.com',
            'username' => 'context-user',
            'admin' => false,
        ]);

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);

        $response = completeOAuthControllerCallback([
            'id' => 'provider-user-context',
            'email' => 'context-user@example.com',
        ], $isCpRequest);

        if ($redirectsToCpLogin) {
            $response->assertRedirect(cp_url('login'));
        } else {
            $response->assertRedirect();
        }

        expect(Auth::check())->toBe($shouldAuthenticate)
            ->and(oauthControllerHasLinkedIdentity('test', 'provider-user-context', $user->id))->toBe($shouldAuthenticate);

        if ($shouldAuthenticate) {
            expect(Auth::id())->toBe($user->id);
        }
    })->with([
        'cp' => [true, false, true],
        'site' => [false, true, false],
    ]);

    test('site callback ignores a context param, so failures don’t reveal the control panel’s URL', function (bool $startedFromCp) {
        configureOAuthControllerProvider();
        FakeOAuthProvider::$exception = new InvalidStateException;

        if ($startedFromCp) {
            get(oauthControllerRedirectUrl(true));
        }

        get('oauth/test/callback?context=cp')
            ->assertRedirect(oauthControllerLoginUrl(false));
    })->with([
        'no sign-in' => false,
        'after a cp sign-in' => true,
    ]);

    test('callback skips the existing 2fa flow and completes login directly', function () {
        $user = User::findOne();

        Authenticator::create([
            'userId' => $user->id,
            'auth2faSecret' => 'secret',
        ]);

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-5',
            'email' => $user->email,
        ], true)->assertRedirect();

        expect(Auth::id())->toBe($user->id)
            ->and(session('user.id'))->toBeNull();
    });

    test('control panel callback remains accessible during maintenance mode', function () {
        $user = User::findOne();

        configureOAuthControllerProvider([
            'trustsEmail' => true,
        ]);
        app()->maintenanceMode()->activate([]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-maintenance',
            'email' => $user->email,
        ], true)->assertRedirect();

        expect(Auth::id())->toBe($user->id);
    });
});

describe('customization', function () {
    test('custom user resolver is used', function () {
        $user = UserModel::factory()->active()->createElement([
            'email' => 'custom-resolver@example.com',
            'username' => 'custom-resolver',
        ]);

        CustomUserResolver::$userId = $user->id;

        configureOAuthControllerProvider([
            'userResolver' => CustomUserResolver::class,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-6',
            'email' => null,
        ])->assertRedirect();

        expect(Auth::id())->toBe($user->id);
    });

    test('custom identity resolver, user populator, and group resolver are used for new users', function () {
        UserGroups::saveGroup($groupByUid = new UserGroup([
            'name' => 'Custom UID Group',
            'handle' => 'customUidGroup',
        ]));
        UserGroups::saveGroup($groupByHandle = new UserGroup([
            'name' => 'Custom Handle Group',
            'handle' => 'customHandleGroup',
        ]));

        CustomUserGroupResolver::$groups = [$groupByUid->uid, $groupByHandle->handle];

        configureOAuthControllerProvider([
            'identityResolver' => CustomIdentityResolver::class,
            'userPopulator' => CustomUserPopulator::class,
            'groupResolver' => CustomUserGroupResolver::class,
        ]);

        completeOAuthControllerCallback([
            'id' => 'provider-user-7',
            'email' => null,
            'name' => null,
        ])->assertRedirect();

        $user = User::find()->username('custom-oauth-user')->status(null)->first();

        expect($user)->not()->toBeNull()
            ->and($user->fullName)->toBe('Custom Populated User')
            ->and(oauthControllerHasLinkedIdentity('test', 'custom:provider-user-7', $user->id))->toBeTrue()
            ->and(oauthControllerHasGroupAssignment($user->id, $groupByUid->id))->toBeTrue()
            ->and(oauthControllerHasGroupAssignment($user->id, $groupByHandle->id))->toBeTrue();
    });
});
