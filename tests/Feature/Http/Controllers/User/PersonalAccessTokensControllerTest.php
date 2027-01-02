<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Auth\PersonalAccessTokens\ScopeGroup;
use CraftCms\Cms\Http\Controllers\Users\PersonalAccessTokensController;
use CraftCms\Cms\Http\Controllers\Users\PreferencesController;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);

    $this->user = User::query()->firstOrFail();
    actingAs($this->user);
    Session::passwordConfirmed();

    Route::middleware('auth:craft-mcp')->get('personal-access-token-test', fn () => auth('craft-mcp')->id());
});

function registerTestScopeGroup(?Closure $userScopes = null): void
{
    $tokens = app(PersonalAccessTokens::class);
    $tokens->registerScopeGroup('test-api', fn () => new ScopeGroup(
        handle: 'test-api',
        label: 'Test API',
        scopes: ['test-api:read' => 'Read test data', 'test-api:write' => 'Change test data'],
        userScopes: $userScopes,
    ));
    $tokens->registerPassportScopes();
}

function createTestToken(array $overrides = []): string
{
    return postJson(action([PersonalAccessTokensController::class, 'store']), [
        'name' => 'Build script',
        'scopes' => ['test-api:read'],
        'expiresIn' => 7,
        ...$overrides,
    ])->assertOk()->json('token');
}

it('hides the screen when no scope group is registered', function (): void {
    get(action([PersonalAccessTokensController::class, 'index']))->assertForbidden();
});

it('lists the scope groups and scopes the user may grant', function (): void {
    registerTestScopeGroup(fn (UserElement $user, array $scopes) => ['test-api:read']);

    get(action([PersonalAccessTokensController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('users/Tokens')
            ->where('groups', [[
                'handle' => 'test-api',
                'label' => 'Test API',
                'scopes' => [['value' => 'test-api:read', 'label' => 'Read test data']],
            ]])
            ->where('scopeGroups', ['test-api' => [
                'label' => 'Test API',
                'scopes' => ['test-api:read' => 'Read test data', 'test-api:write' => 'Change test data'],
            ]])
            ->where('grants', []));
});

it('offers the screen in the user menu only when the user may grant a scope', function (?array $grantableScopes, bool $showTokens): void {
    if ($grantableScopes !== null) {
        registerTestScopeGroup(fn (UserElement $user, array $scopes) => $grantableScopes);
    }

    get(action([PreferencesController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('craft.currentUser.showTokens', $showTokens));
})->with([
    'no scope group' => [null, false],
    'no grantable scopes' => [[], false],
    'a grantable scope' => [['test-api:read'], true],
]);

it('lets users with MCP access grant MCP read and write scopes, but not admin', function (bool $admin, array $permissions, array $grantable): void {
    app()->instance(Settings::class, new Settings(['enabled' => true]));
    $this->user->update(['admin' => $admin]);
    app(UserPermissions::class)->saveUserPermissions($this->user->id, $permissions);
    actingAs($this->user->fresh());

    foreach (array_diff(['mcp:read', 'mcp:write', 'mcp:admin'], $grantable) as $scope) {
        postJson(action([PersonalAccessTokensController::class, 'store']), [
            'name' => 'MCP script',
            'scopes' => [$scope],
            'expiresIn' => 7,
        ])->assertUnprocessable()->assertJsonValidationErrors('scopes');
    }

    if ($grantable === []) {
        get(action([PersonalAccessTokensController::class, 'index']))->assertForbidden();
    } else {
        get(action([PersonalAccessTokensController::class, 'index']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('groups.0.handle', 'mcp')
                ->where('groups.0.scopes', fn ($scopes) => collect($scopes)->pluck('value')->all() === $grantable));

        $tokens = ['mcp:read' => createTestToken(['scopes' => ['mcp:read']]), 'mcp:write' => createTestToken(['scopes' => ['mcp:write']])];
        app(RouteRegistrar::class)->register();
        $listTools = function (string $token): TestResponse {
            Auth::forgetGuards();

            return $this->withToken($token)->postJson(route('craft.mcp.server'), McpRequest::payload('tools/list'), McpRequest::headers('tools/list'));
        };

        $readTools = $listTools($tokens['mcp:read'])->assertOk()->json('result.tools.*.name');
        $writeTools = $listTools($tokens['mcp:write'])->assertOk()->json('result.tools.*.name');
        expect($readTools)->not->toBeEmpty()->not->toContain('preferences_update')
            ->and($writeTools)->toContain('preferences_update');

        // Tokens stop working as soon as the user loses access
        $this->user->update(['admin' => false]);
        app(UserPermissions::class)->saveUserPermissions($this->user->id, ['accessCp']);
        $listTools($tokens['mcp:read'])->assertUnauthorized();
    }
})->with([
    'user with accessMcp' => [false, ['accessCp', 'accessMcp'], ['mcp:read', 'mcp:write']],
    'admin' => [true, [], ['mcp:read', 'mcp:write']],
    'user without accessMcp' => [false, ['accessCp'], []],
]);

it('lists authorized MCP clients for users who can’t create tokens', function (): void {
    app()->instance(Settings::class, new Settings(['enabled' => true]));
    $this->user->update(['admin' => false]);
    app(UserPermissions::class)->saveUserPermissions($this->user->id, ['accessCp']);
    actingAs($this->user->fresh());
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('MCP client', ['https://client.example/callback']);

    get(action([PersonalAccessTokensController::class, 'index']))->assertForbidden();

    Passport::token()->newQuery()->forceCreate([
        'id' => 'mcp-token',
        'user_id' => $this->user->id,
        'client_id' => $client->id,
        'scopes' => ['mcp:read'],
        'revoked' => false,
        'expires_at' => Query::prepareDateForDb(now()->addHour()),
    ]);

    get(action([PersonalAccessTokensController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('groups', [])
            ->where('grants.0.name', 'MCP client')
            ->where('grants.0.scopes', ['mcp' => ['mcp:read']])
            ->where('craft.currentUser.showTokens', true));

    // Revoking the last grant takes the screen away, so the user is sent to their account instead
    postJson(action([PersonalAccessTokensController::class, 'destroy']), ['clientId' => (string) $client->id])
        ->assertOk()
        ->assertJsonPath('redirect', cp_url('myaccount'));
    get(action([PersonalAccessTokensController::class, 'index']))->assertForbidden();
});

it('only shows the screen to admins, to explain how to set up keys, without valid signing keys', function (?string $privateKey): void {
    registerTestScopeGroup();
    config()->set('passport.private_key', $privateKey);
    Passport::loadKeysFrom(sys_get_temp_dir().'/craft-missing-passport-keys');

    try {
        get(action([PersonalAccessTokensController::class, 'index']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('users/Tokens')
                ->where('hasKeys', false));

        // Requests made directly to the action are rejected too, rather than failing when signing the token
        postJson(action([PersonalAccessTokensController::class, 'store']), [
            'name' => 'Build script',
            'scopes' => ['test-api:read'],
            'expiresIn' => 7,
        ])->assertBadRequest()->assertJsonPath('message', 'Tokens can’t be created until Craft has OAuth signing keys.');

        $this->user->update(['admin' => false]);
        app(UserPermissions::class)->saveUserPermissions($this->user->id, ['accessCp']);
        actingAs($this->user->fresh());

        get(action([PersonalAccessTokensController::class, 'index']))->assertForbidden();
        get(action([PreferencesController::class, 'index']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('craft.currentUser.showTokens', false));
    } finally {
        Passport::$keyPath = null;
    }
})->with([
    'missing' => [null],
    'malformed' => ['not a key'],
]);

it('shows the screen when the signing keys are set', function (): void {
    registerTestScopeGroup();

    get(action([PersonalAccessTokensController::class, 'index']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hasKeys', true));
});

it('requires an elevated session to create a token', function (): void {
    registerTestScopeGroup();
    Session::forget('auth.password_confirmed_at');

    postJson(action([PersonalAccessTokensController::class, 'store']), [])->assertStatus(423);
});

it('creates Passport personal access tokens that authenticate as the user', function (): void {
    registerTestScopeGroup();

    $token = createTestToken();
    createTestToken(['name' => 'Preview', 'expiresIn' => 365]);

    $this->withToken($token)->get('personal-access-token-test')->assertOk()->assertContent((string) $this->user->id);

    $stored = Passport::token()->newQuery()->where('name', 'Build script')->sole();
    expect($stored->scopes)->toBe(['test-api:read'])
        ->and($stored->expires_at->diffInSeconds(new DateTimeImmutable('+7 days'), true))->toBeLessThan(60)
        ->and(Passport::token()->newQuery()->where('name', 'Preview')->sole()->expires_at->diffInSeconds(new DateTimeImmutable('+365 days'), true))->toBeLessThan(60)
        ->and(Passport::personalAccessTokensExpireIn()->y)->toBe(1);

    $client = app(ClientRepository::class)->personalAccessClient($this->user->getProviderName());
    expect(Passport::token()->newQuery()->distinct()->pluck('client_id')->all())->toBe([$client->id])
        ->and($client->grant_types)->toBe(['personal_access']);
});

it('rejects scopes the user may not grant', function (array $scopes): void {
    registerTestScopeGroup(fn (UserElement $user, array $scopes) => ['test-api:read']);

    postJson(action([PersonalAccessTokensController::class, 'store']), [
        'name' => 'Build script',
        'scopes' => $scopes,
        'expiresIn' => 7,
    ])->assertUnprocessable()->assertJsonValidationErrors('scopes');

    expect(Passport::token()->newQuery()->count())->toBe(0);
})->with([
    'withheld scope' => [['test-api:write']],
    'unregistered scope' => [['mcp:admin']],
    'no scopes' => [[]],
]);

it('lists and revokes tokens and authorized apps for registered scope groups only', function (): void {
    registerTestScopeGroup();
    $token = createTestToken();
    createTestToken(['name' => 'Preview']);
    $app = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Test app', ['https://client.example/callback']);
    foreach ([['test-api:read', 'test-api:write'], ['mcp:read']] as $i => $scopes) {
        Passport::token()->newQuery()->forceCreate([
            'id' => "app-token-$i",
            'user_id' => $this->user->id,
            'client_id' => $app->id,
            'scopes' => $scopes,
            'revoked' => false,
            'expires_at' => Query::prepareDateForDb(now()->addHour()),
        ]);
    }

    $grants = collect(app(PersonalAccessTokens::class)->grants($this->user->asElement()))->keyBy('name');
    expect($grants->keys()->sort()->values()->all())->toBe(['Build script', 'Preview', 'Test app'])
        ->and($grants['Build script']['personal'])->toBeTrue()
        ->and($grants['Test app']['personal'])->toBeFalse()
        ->and($grants['Test app']['scopes'])->toBe(['test-api' => ['test-api:read', 'test-api:write']]);

    postJson(action([PersonalAccessTokensController::class, 'destroy']), [
        'clientId' => $grants['Build script']['clientId'],
        'tokenId' => $grants['Build script']['tokenId'],
    ])->assertOk();
    postJson(action([PersonalAccessTokensController::class, 'destroy']), [
        'clientId' => (string) $app->id,
    ])->assertOk();

    $this->withToken($token)->getJson('personal-access-token-test')->assertUnauthorized();
    expect(collect(app(PersonalAccessTokens::class)->grants($this->user->asElement()))->pluck('name')->all())->toBe(['Preview'])
        ->and(Passport::token()->newQuery()->find('app-token-1')->revoked)->toBeFalse();
});

it('creates tokens with scopes from several scope groups', function (): void {
    registerTestScopeGroup();
    $tokens = app(PersonalAccessTokens::class);
    $tokens->registerScopeGroup('other-api', fn () => new ScopeGroup(
        handle: 'other-api',
        label: 'Other API',
        scopes: ['other-api:read' => 'Read other data'],
    ));
    $tokens->registerPassportScopes();

    $token = createTestToken(['scopes' => ['test-api:read', 'other-api:read']]);

    expect($tokens->grants($this->user->asElement()))->sequence(fn ($grant) => $grant->scopes->toBe([
        'test-api' => ['test-api:read'],
        'other-api' => ['other-api:read'],
    ]));

    $grant = $tokens->grants($this->user->asElement())[0];
    postJson(action([PersonalAccessTokensController::class, 'destroy']), [
        'clientId' => $grant['clientId'],
        'tokenId' => $grant['tokenId'],
    ])->assertOk();

    $this->withToken($token)->getJson('personal-access-token-test')->assertUnauthorized();
});

it('renames personal access tokens, but not apps’ tokens', function (): void {
    registerTestScopeGroup();
    createTestToken();
    $grant = app(PersonalAccessTokens::class)->grants($this->user->asElement())[0];

    postJson(action([PersonalAccessTokensController::class, 'update']), [
        'tokenId' => $grant['tokenId'],
        'name' => 'Deploy script',
    ])->assertOk();

    expect(Passport::token()->newQuery()->find($grant['tokenId']))
        ->name->toBe('Deploy script')
        ->scopes->toBe(['test-api:read']);

    postJson(action([PersonalAccessTokensController::class, 'update']), [
        'tokenId' => 'missing',
        'name' => 'Mine',
    ])->assertNotFound();
    postJson(action([PersonalAccessTokensController::class, 'update']), [
        'tokenId' => $grant['tokenId'],
        'name' => '',
    ])->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('keeps the application’s scope descriptions when adding registered scopes to Passport', function (): void {
    Passport::tokensCan(['test-api:read' => 'Host description', 'host:scope' => 'Host scope']);

    registerTestScopeGroup();

    expect(Passport::scopes()->pluck('description', 'id')->all())->toMatchArray([
        'test-api:read' => 'Host description',
        'test-api:write' => 'Change test data',
        'host:scope' => 'Host scope',
    ]);
});
