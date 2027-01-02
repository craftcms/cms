<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Auth\OAuthServer\OAuthResource;
use CraftCms\Cms\Auth\OAuthServer\OAuthResources;
use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Settings as CpSettings;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Mcp\Events\CollectingAdminInstructions;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\Mcp\McpServiceProvider;
use CraftCms\Cms\Mcp\Public\Access;
use CraftCms\Cms\Mcp\RouteRegistrar;
use CraftCms\Cms\Mcp\Settings;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Tests\Support\McpRequest;
use CraftCms\Cms\Tests\TestCase;
use CraftCms\Cms\User\Models\User;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);
});

/** @return array<string, mixed> */
function mcpRegistration(array $overrides = []): array
{
    return array_replace([
        'client_name' => 'Test MCP client',
        'redirect_uris' => ['https://client.example/callback'],
    ], $overrides);
}

/** @return array<string, string> */
function mcpAuthorizationParameters(string $clientId, array $overrides = []): array
{
    return array_replace([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example/callback',
        'scope' => 'mcp:read mcp:write mcp:admin',
        'state' => 'client-state',
        'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
    ], $overrides);
}

function mcpExchangeAuthorizationCode(TestCase $test, string $clientId, string $location): TestResponse
{
    parse_str(parse_url($location, PHP_URL_QUERY), $callback);

    return $test->postJson(route('passport.token'), [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code' => $callback['code'],
        'code_verifier' => str_repeat('v', 43),
    ])->assertOk();
}

it('discovers and completes dynamic client registration and authorization', function (array $acceptHeaders): void {
    config()->set('passport.guard', 'host-guard');
    Passport::authorizationView(static fn (): Response => new Response('Host authorization'));

    $endpoint = route('craft.mcp.server');
    $challenge = $this->call(
        'POST',
        $endpoint,
        server: ['CONTENT_TYPE' => 'application/json', ...$acceptHeaders],
        content: Json::encode(McpRequest::payload('server/discover')),
    )
        ->assertUnauthorized()
        ->headers->get('WWW-Authenticate');

    expect($challenge)->toContain('scope="mcp:read mcp:write mcp:admin"');
    preg_match('/resource_metadata="([^"]+)"/', $challenge, $match);

    $resource = $this->getJson($match[1])
        ->assertOk()
        ->assertJsonPath('resource', $endpoint)
        ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write', 'mcp:admin'])
        ->json();
    $issuer = $resource['authorization_servers'][0];
    $discovery = parse_url($issuer, PHP_URL_SCHEME).'://'.parse_url($issuer, PHP_URL_HOST).'/.well-known/oauth-authorization-server'.parse_url($issuer, PHP_URL_PATH);
    $metadata = $this->getJson($discovery)
        ->assertOk()
        ->assertJsonPath('token_endpoint', route('passport.token'))
        ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write', 'mcp:admin'])
        ->json();

    expect($metadata)->toHaveKeys(['authorization_endpoint', 'registration_endpoint']);
    $registration = $this->postJson($metadata['registration_endpoint'], mcpRegistration())
        ->assertCreated()
        ->assertJsonPath('scope', 'mcp:read mcp:write mcp:admin')
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->json();

    expect($metadata['token_endpoint_auth_methods_supported'] ?? [])
        ->toContain($registration['token_endpoint_auth_method']);

    $parameters = mcpAuthorizationParameters($registration['client_id']);

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get($metadata['authorization_endpoint'].'?'.http_build_query($parameters))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('clientName', 'Test MCP client')
            ->where('redirectUri', 'https://client.example/callback')
            ->where('redirectHost', 'client.example')
            ->where('accessOptions', fn ($options): bool => collect($options)->pluck('value')->all() === ['mcp:read', 'mcp:write', 'mcp:admin'])
            ->where('scopes', [])
            ->where('approveAction', route('craft.mcp.oauth.approve'))
            ->where('denyAction', route('craft.mcp.oauth.deny')));

    $response = $this->post(route('craft.mcp.oauth.approve'), [
        'auth_token' => session('authToken'),
    ])->assertRedirect();
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $callback);
    expect($callback['state'])->toBe($parameters['state']);

    $tokens = $this->postJson($metadata['token_endpoint'], [
        'grant_type' => 'authorization_code',
        'client_id' => $registration['client_id'],
        'redirect_uri' => $parameters['redirect_uri'],
        'code' => $callback['code'],
        'code_verifier' => str_repeat('v', 43),
    ])->assertOk()->json();

    Auth::forgetGuards();
    Route::getRoutes()->getByName('craft.mcp.server')->flushController();
    $this->postJson($endpoint, McpRequest::payload('server/discover'), [
        ...McpRequest::headers('server/discover'),
        'Authorization' => 'Bearer '.$tokens['access_token'],
    ])->assertOk()->assertJsonPath('result.supportedVersions.0', '2026-07-28');

    $hostResponse = app(AuthorizationViewResponse::class)->withParameters([])->toResponse(request());

    expect($hostResponse->getContent())->toBe('Host authorization');
})->with([
    'JSON preferred' => [['HTTP_ACCEPT' => 'application/json']],
    'event stream preferred' => [['HTTP_ACCEPT' => 'text/event-stream, application/json']],
    'unspecified acceptance' => [['HTTP_ACCEPT' => null]],
]);

it('names the requested endpoint as the resource in its challenge’s metadata', function (string $routeName, array $settings, array $headers): void {
    enableMcp($settings);
    $endpoint = route($routeName);
    $challenge = $this->postJson($endpoint, McpRequest::payload('initialize'), [...McpRequest::headers('initialize'), ...$headers])
        ->assertUnauthorized()
        ->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', (string) $challenge, $match);

    // RFC 9728 requires clients to reject metadata whose resource isn’t the URL they requested
    $this->getJson($match[1])
        ->assertOk()
        ->assertJsonPath('resource', $endpoint)
        ->assertJsonPath('authorization_servers.0', route('craft.mcp.authorization'));
})->with([
    'endpoint shared with the public server, with an invalid token' => ['craft.mcp.server', ['publicEnabled' => true, 'publicRoute' => '/mcp'], ['Authorization' => 'Bearer invalid.access.token']],
    'endpoint with a colon in its path' => ['craft.mcp.server', ['route' => '/tools/mcp:1'], []],
    'authorization endpoint' => ['craft.mcp.authorization', [], []],
]);

it('doesn’t publish the endpoint’s metadata when only one of the endpoints is in the control panel', function (string $route, string $authorizationRoute): void {
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    $route = str_replace('{cpTrigger}', $cpTrigger, $route);
    enableMcp(['route' => $route, 'authorizationRoute' => str_replace('{cpTrigger}', $cpTrigger, $authorizationRoute)]);

    $challenge = $this->postJson(route('craft.mcp.server'), McpRequest::payload('initialize'), McpRequest::headers('initialize'))
        ->assertUnauthorized()
        ->headers->get('WWW-Authenticate');

    $this->getJson("/.well-known/oauth-protected-resource$route")->assertNotFound();
    expect($challenge)->not->toContain("oauth-protected-resource$route\"");
})->with([
    'site endpoint' => ['/mcp', '/{cpTrigger}/mcp/auth'],
    'control panel endpoint' => ['/{cpTrigger}/mcp', '/mcp/auth'],
]);

it('keeps the Passport consent page out of frames', function (): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), config('passport.guard'));
    $this->get(route('passport.authorizations.authorize', mcpAuthorizationParameters($clientId, ['scope' => ''])))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
});

it('uses configured base URLs rather than the request host in OAuth metadata', function (bool $cp): void {
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    Cms::config()->routing->baseCpUrl('https://cp.example.test');
    config()->set('app.url', 'https://site.example.test');
    $path = $cp ? "$cpTrigger/mcp" : 'mcp';
    enableMcp(['route' => "/$path", 'authorizationRoute' => "/$path"]);
    $base = $cp ? 'https://cp.example.test' : 'https://site.example.test';
    $expectedResource = "$base/$path";

    $this->getJson("https://attacker.example/.well-known/oauth-protected-resource/$path")
        ->assertOk()
        ->assertJsonPath('resource', $expectedResource)
        ->assertJsonPath('authorization_servers.0', $expectedResource);

    $this->getJson("https://attacker.example/.well-known/oauth-authorization-server/$path")
        ->assertOk()
        ->assertJsonPath('issuer', $expectedResource)
        ->assertJsonPath('authorization_endpoint', $expectedResource.'/oauth/authorize')
        ->assertJsonPath('token_endpoint', "$base/oauth/token")
        ->assertJsonPath('registration_endpoint', $expectedResource.'/oauth/register');
})->with(['control panel endpoint' => true, 'site endpoint' => false]);

it('keeps OAuth on the control panel’s own domain without a control panel trigger', function (): void {
    $cpTrigger = Cms::config()->routing->cpTrigger;
    Cms::config()->routing->cpTrigger = null;
    Cms::config()->routing->baseCpUrl('https://cp.example.test');
    config()->set('app.url', 'https://site.example.test');

    try {
        enableMcp(['route' => '/mcp', 'authorizationRoute' => '/mcp/auth']);

        $this->getJson('https://cp.example.test/.well-known/oauth-protected-resource/mcp/auth')
            ->assertOk()
            ->assertJsonPath('resource', 'https://cp.example.test/mcp/auth')
            ->assertJsonPath('authorization_servers.0', 'https://cp.example.test/mcp/auth');

        $this->getJson('https://cp.example.test/.well-known/oauth-authorization-server/mcp/auth')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://cp.example.test/mcp/auth')
            ->assertJsonPath('authorization_endpoint', 'https://cp.example.test/mcp/auth/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://cp.example.test/oauth/token')
            ->assertJsonPath('registration_endpoint', 'https://cp.example.test/mcp/auth/oauth/register');
    } finally {
        Cms::config()->routing->cpTrigger = $cpTrigger;
    }
});

it('renders the endpoint page and consent screen as control panel pages without a control panel trigger', function (): void {
    $cpTrigger = Cms::config()->routing->cpTrigger;
    Cms::config()->routing->cpTrigger = null;

    try {
        enableMcp(['route' => '/mcp', 'authorizationRoute' => '/mcp/auth']);
        $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
        $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());

        $this->get('/mcp', ['Accept' => 'text/html'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/McpEndpoint'));
        $this->get(route('craft.mcp.oauth.authorize').'?'.http_build_query(mcpAuthorizationParameters($clientId)))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('accessOptions'));
    } finally {
        Cms::config()->routing->cpTrigger = $cpTrigger;
    }
});

it('shows the control panel endpoint page to guests and users without control panel access', function (?array $permissions): void {
    Edition::set(Edition::Pro);
    $cpTrigger = trim((string) Cms::config()->routing->cpTrigger, '/');
    enableMcp(['route' => "/$cpTrigger/mcp", 'authorizationRoute' => "/$cpTrigger/mcp/auth"]);

    if ($permissions !== null) {
        $user = User::query()->firstOrFail();
        $user->admin = false;
        $user->save();
        app(UserPermissions::class)->saveUserPermissions($user->id, $permissions);
        $this->actingAs($user, Cms::config()->security->getAuthGuard());
    }

    $this->get("/$cpTrigger/mcp", ['Accept' => 'text/html'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/McpEndpoint'));
})->with([
    'guest' => [null],
    'no permissions' => [[]],
    'control panel access' => [['accessCp']],
]);

it('challenges requests without access tokens when the OAuth signing keys are missing', function (array $headers): void {
    config()->set('passport.private_key');
    config()->set('passport.public_key');

    $this->postJson(route('craft.mcp.server'), McpRequest::payload('initialize'), [...McpRequest::headers('initialize'), ...$headers])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate');
})->with([
    'no authorization' => [[]],
    'basic authorization' => [['Authorization' => 'Basic dXNlcjpwYXNz']],
]);

it('serves the endpoint and OAuth metadata from current settings when routes are cached', function (): void {
    // Cache routes from before MCP was enabled, then boot again, as the next request would
    $routes = new RouteCollection;

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (($route->defaults['mcp'] ?? false) !== true && ! str_starts_with((string) $route->getName(), 'craft.mcp.')) {
            $routes->add($route);
        }
    }

    Route::setCompiledRoutes($routes->compile());
    app()->instance('routes.cached', true);
    app()->forgetInstance(CpSettings::class);
    app()->forgetInstance(PersonalAccessTokens::class);
    app()->call([app()->getProvider(McpServiceProvider::class), 'boot']);

    $challenge = $this->postJson(route('craft.mcp.server'), McpRequest::payload('initialize'), McpRequest::headers('initialize'))
        ->assertUnauthorized()
        ->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', (string) $challenge, $match);

    $this->getJson($match[1])
        ->assertOk()
        ->assertJsonPath('resource', url('mcp'));
    $this->getJson(route('craft.mcp.oauth.resource'))
        ->assertOk()
        ->assertJsonPath('resource', url('mcp/auth'));
});

it('restricts dynamic client registration to configured redirect domains', function (): void {
    config()->set('mcp.redirect_domains', ['https://client.example']);

    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->assertCreated();
    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration([
        'redirect_uris' => ['https://attacker.example/callback'],
    ]))->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('accepts configured native client redirects', function (string $redirect, array $domains, array $schemes): void {
    config()->set('mcp.redirect_domains', $domains);
    config()->set('mcp.custom_schemes', $schemes);

    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration([
        'redirect_uris' => [$redirect],
    ]))->assertCreated()->assertJsonPath('redirect_uris.0', $redirect);
})->with([
    'approved scheme' => ['vscode://callback/complete', [], ['vscode']],
    'loopback hostname with dynamic port' => ['http://localhost:49152/callback', ['http://localhost'], []],
    'IPv4 loopback with dynamic port' => ['http://127.0.0.1:49152/callback', ['http://127.0.0.1'], []],
    'IPv6 loopback with dynamic port' => ['http://[::1]:49152/callback', ['http://[::1]'], []],
]);

it('rejects unconfigured native client redirects', function (string $redirect, array $domains, array $schemes): void {
    config()->set('mcp.redirect_domains', $domains);
    config()->set('mcp.custom_schemes', $schemes);

    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration([
        'redirect_uris' => [$redirect],
    ]))->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
})->with([
    'unapproved scheme' => ['vscode://callback/complete', ['*'], ['cursor']],
    'unapproved loopback' => ['http://127.0.0.1:49152/callback', ['https://client.example'], []],
    'loopback hostname as user info' => ['http://localhost:x@attacker.example/callback', ['http://localhost'], []],
    'loopback hostname and port as user info' => ['http://localhost:49152@attacker.example/callback', ['http://localhost'], []],
    'IPv4 loopback as user info' => ['http://127.0.0.1:x@attacker.example/callback', ['http://127.0.0.1'], []],
    'user info on a loopback host' => ['http://attacker.example@localhost:49152/callback', ['http://localhost'], []],
    'loopback hostname as a subdomain' => ['http://localhost.attacker.example/callback', ['http://localhost'], []],
]);

it('returns OAuth errors for malformed registration metadata', function (array $metadata, string $error): void {
    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration($metadata))
        ->assertStatus(400)
        ->assertJsonPath('error', $error)
        ->assertJsonStructure(['error_description']);
})->with([
    'missing redirects' => [['redirect_uris' => []], 'invalid_redirect_uri'],
    'malformed redirect' => [['redirect_uris' => ['not-a-url']], 'invalid_redirect_uri'],
    'malformed name' => [['client_name' => ['unexpected']], 'invalid_client_metadata'],
    'unsupported authentication method' => [['token_endpoint_auth_method' => 'private_key_jwt'], 'invalid_client_metadata'],
]);

it('normalizes registered client names and rejects reserved and empty ones', function (string $name, ?string $stored): void {
    $name = str_replace('{system}', Cms::systemName(), $name);
    $response = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration(['client_name' => $name]));

    if ($stored === null) {
        $response->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        return;
    }

    $response->assertCreated();
    expect(Passport::client()->newQuery()->find($response->json('client_id'))->name)->toBe($stored);
})->with([
    'invisible and private-use characters' => ["My\u{200B}  \u{E000}App\u{202E}", 'My App'],
    'containing a reserved name' => ['Craft Companion', 'Craft Companion'],
    'Craft' => ['craft cms', null],
    'Craft look-alike' => ["\u{0421}raft", null],
    'system name' => ['{system}', null],
    'invisible only' => ["\u{200B}\u{FE0F}\u{E0041}", null],
    'too long' => [str_repeat('a', 65), null],
]);

it('limits client registrations per IP address', function (): void {
    foreach (range(1, 10) as $i) {
        $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->assertCreated();
    }

    $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->assertTooManyRequests();
});

it('registers confidential clients, which must authenticate at the token endpoint', function (string $authMethod): void {
    $registration = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration(['token_endpoint_auth_method' => $authMethod]))
        ->assertCreated()
        ->assertJsonPath('token_endpoint_auth_method', $authMethod)
        ->assertJsonPath('client_secret_expires_at', 0)
        ->assertHeader('Pragma', 'no-cache')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->json();
    $clientId = $registration['client_id'];
    $secret = $registration['client_secret'];
    $storedSecret = Passport::client()->newQuery()->find($clientId)->getAttributes()['secret'];
    expect($storedSecret)->not->toBe($secret)
        ->and(Hash::check($secret, $storedSecret))->toBeTrue();

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)))->assertOk();
    $location = $this->post(route('craft.mcp.oauth.approve'), ['auth_token' => session('authToken')])->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $callback);
    $exchange = [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code' => $callback['code'],
        'code_verifier' => str_repeat('v', 43),
    ];

    $this->postJson(route('passport.token'), $exchange)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    $this->postJson(route('passport.token'), [...$exchange, 'client_secret' => 'wrong'])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    // PKCE still applies
    $this->postJson(route('passport.token'), [...$exchange, 'client_secret' => $secret, 'code_verifier' => str_repeat('w', 43)])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');
    $tokens = $this->postJson(route('passport.token'), [...$exchange, 'client_secret' => $secret])->assertOk()->json();

    $refresh = ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']];
    $this->postJson(route('passport.token'), [...$refresh, 'client_secret' => 'wrong'])->assertUnauthorized();
    $this->postJson(route('passport.token'), Arr::except($refresh, 'client_id'), [
        'Authorization' => 'Basic '.base64_encode("$clientId:$secret"),
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
})->with(['client_secret_post', 'client_secret_basic']);

it('requires an S256 PKCE challenge from every client', function (?string $authMethod, array $overrides, string $route): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration(array_filter([
        'token_endpoint_auth_method' => $authMethod,
    ])))->assertCreated()->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get(route($route, array_filter(mcpAuthorizationParameters($clientId, $overrides), fn ($value) => $value !== null)))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
})->with([
    'confidential client without a challenge' => ['client_secret_post', ['code_challenge' => null]],
    'confidential client with a blank challenge' => ['client_secret_post', ['code_challenge' => '  ']],
    'confidential client without a method' => ['client_secret_post', ['code_challenge_method' => null]],
    'public client with the plain method' => [null, ['code_challenge_method' => 'plain', 'code_challenge' => str_repeat('v', 43)]],
])->with([
    // Passport’s own authorization route accepts Craft’s clients too
    'Craft’s route' => 'craft.mcp.oauth.authorize',
    'Passport’s route' => 'passport.authorizations.authorize',
]);

it('marks registered clients as authorized once they get a token', function (): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    expect(Passport::client()->newQuery()->find($clientId)->updated_at)->toBeNull();

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)))->assertOk();
    $location = $this->post(route('craft.mcp.oauth.approve'), ['auth_token' => session('authToken')])->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);

    expect(Passport::client()->newQuery()->find($clientId)->updated_at)->not->toBeNull();
});

it('issues one-hour access tokens and 30-day refresh tokens', function (): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->getAuthGuard());
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)))->assertOk();
    $location = $this->post(route('craft.mcp.oauth.approve'), ['auth_token' => session('authToken')])->headers->get('Location');
    expect(mcpExchangeAuthorizationCode($this, $clientId, $location)->json('expires_in'))
        ->toBeGreaterThan(3590)
        ->toBeLessThanOrEqual(3600);

    expect(Passport::refreshToken()->newQuery()->sole()->expires_at->diffInDays(now()->addDays(30), absolute: true))
        ->toBeLessThan(1);
});

it('answers CORS preflight requests without authentication or collecting user instructions', function (bool $public): void {
    config()->set('app.url', 'https://craft.test');
    Event::listen(CollectingAdminInstructions::class, function (): void {
        app(McpActor::class)->user();
    });

    if ($public) {
        app()->instance(Settings::class, new Settings(['publicEnabled' => true, 'publicRoute' => '/_test/public-preflight']));
        app()->forgetInstance(Access::class);
        app(RouteRegistrar::class)->register();
    }

    $response = $this->call('OPTIONS', $public ? '/_test/public-preflight' : route('craft.mcp.server'), server: [
        'HTTP_ORIGIN' => 'https://craft.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'DELETE',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Mcp-Session-Id, Mcp-Param-Cursor',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'https://craft.test')
        ->assertHeader('Access-Control-Expose-Headers', 'Mcp-Session-Id, WWW-Authenticate, Retry-After');

    expect(explode(', ', $response->headers->get('Access-Control-Allow-Methods')))->toContain('DELETE')
        ->and(explode(', ', $response->headers->get('Access-Control-Allow-Headers')))->toContain('Mcp-Session-Id', 'Mcp-Param-Cursor');
})->with(['admin server' => false, 'public server' => true]);

it('denies authorization to users without the MCP permission', function (): void {
    Edition::set(Edition::Pro);
    $user = User::query()->firstOrFail();
    $user->admin = false;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp']);
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    $authorizeUrl = route('craft.mcp.oauth.authorize').'?'.http_build_query(mcpAuthorizationParameters($clientId));
    $callback = function (TestResponse $response): array {
        $location = $response->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        expect($location)->toStartWith('https://client.example/callback?');

        return $query;
    };

    $this->actingAs($user, Cms::config()->security->getAuthGuard());
    expect($callback($this->get($authorizeUrl)))->toMatchArray(['error' => 'access_denied', 'state' => 'client-state']);

    // Losing it after seeing the consent screen denies the approval too
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp']);
    $this->get($authorizeUrl)->assertOk();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp']);

    expect($callback($this->post(route('craft.mcp.oauth.approve'), ['auth_token' => session('authToken')])))
        ->toMatchArray(['error' => 'access_denied', 'state' => 'client-state'])
        ->and(Passport::token()->newQuery()->exists())->toBeFalse();
});

it('only grants the scopes of the resource whose endpoint authorized the client', function (): void {
    enableGql();
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId, ['scope' => 'mcp:read graphql:write'])))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('scopes', []));
    $location = $this->post(route('craft.mcp.oauth.approve'), ['auth_token' => session('authToken')])->headers->get('Location');
    $token = mcpExchangeAuthorizationCode($this, $clientId, $location)->json('access_token');

    Auth::forgetGuards();
    Route::getRoutes()->getByName('craft.mcp.server')->flushController();
    $this->postJson(route('craft.mcp.server'), McpRequest::payload('server/discover'), [
        ...McpRequest::headers('server/discover'),
        'Authorization' => "Bearer $token",
    ])->assertOk();

    Auth::forgetGuards();
    graphQL('{ ping }', ['Authorization' => "Bearer $token"])->assertUnauthorized();
});

it('rejects authorization requests for another resource', function (array $resources, bool $accepted): void {
    enableGql();
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    // `resource` can repeat, which `http_build_query()` can't express
    // A string key names the parameter, such as `resource[0]`
    $query = implode('', array_map(fn (string $resource, int|string $name): string => '&'.(is_string($name) ? $name : 'resource').'='.rawurlencode(match ($resource) {
        'MCP' => route('craft.mcp.authorization').'/',
        // Laravel routes percent-encoded paths to the same route
        'MCP, percent-encoded' => str_replace('/mcp', '/m%63p', route('craft.mcp.authorization')),
        'Endpoint' => route('craft.mcp.server'),
        'GraphQL' => route('craft.graphql.api'),
        default => $resource,
    }), $resources, array_keys($resources)));

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $response = $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)).$query);

    if ($accepted) {
        $response->assertOk();

        return;
    }

    parse_str(parse_url($response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $callback);
    expect($callback)->toMatchArray(['error' => 'invalid_target', 'state' => 'client-state']);
})->with([
    'its own URL' => [['MCP'], true],
    'the Endpoint’s URL' => [['Endpoint'], true],
    'its own URL, percent-encoded' => [['MCP, percent-encoded'], true],
    'no resource' => [[], true],
    'another resource’s URL' => [['GraphQL'], false],
    'another site' => [['https://attacker.example/mcp/auth'], false],
    'another resource’s URL before its own' => [['GraphQL', 'MCP'], false],
    'another resource’s URL, indexed' => [['resource[0]' => 'GraphQL'], false],
    'another resource’s URL, indexed, before its own' => [['resource[0]' => 'GraphQL', 'MCP'], false],
]);

it('keeps resource scopes out of Passport’s own authorization route', function (?string $scope, ?string $default, bool $accepted, bool $withInheritedScopes = true): void {
    // GraphQL’s resource is turned off, but its scopes stay registered with Passport
    enableGql(['authenticatedEnabled' => false]);
    // A resource whose scope doesn’t start with its handle, so its parent `catalog` can be the app’s own scope
    app(OAuthResources::class)->register('widgets', fn (): OAuthResource => new OAuthResource(
        handle: 'widgets',
        levels: ['catalog:widgets:read' => ['label' => 'Read', 'description' => 'Read widgets.']],
        resourceUrl: url('widgets'),
        authorizationRoute: 'widgets',
        baseUrl: url('/'),
    ));
    // A turned-off resource whose handle has a parent, `shop`
    app(OAuthResources::class)->register('shop:gadgets', fn (): ?OAuthResource => null);
    [$scopes, $defaultScope, $inherited] = [Passport::$scopes, Passport::$defaultScope, Passport::$withInheritedScopes];
    // With inherited scopes, parent scopes such as `mcp` satisfy every `mcp:*` scope
    Passport::tokensCan(['app:read' => 'Read the app’s own API.', 'catalog' => 'All catalog access.', 'shop' => 'All shop access.', 'mcp' => 'All MCP access.', 'graphql' => 'All GraphQL access.', ...$scopes]);
    Passport::$withInheritedScopes = $withInheritedScopes;
    Passport::defaultScopes($default);
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    // Apps without these middleware keep blank scopes, which League replaces with the default scopes
    $this->withoutMiddleware([TrimStrings::class, ConvertEmptyStringsToNull::class]);

    try {
        $response = $this->get(route('passport.authorizations.authorize', mcpAuthorizationParameters($clientId, ['scope' => $scope])));
    } finally {
        [Passport::$scopes, Passport::$defaultScope, Passport::$withInheritedScopes] = [$scopes, $defaultScope, $inherited];
    }

    $accepted ? $response->assertOk() : $response->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
})->with([
    'the app’s own scope' => ['app:read', null, true],
    'a resource’s scope' => ['app:read mcp:read', null, false],
    'a turned-off resource’s scope' => ['app:read graphql:read', null, false],
    'a resource’s default scope' => [null, 'mcp:read', false],
    'a resource’s default scope, for a blank scope' => ['  ', 'mcp:read', false],
    'a resource’s parent scope' => ['app:read mcp', null, false],
    'a turned-off resource’s parent scope' => ['app:read graphql', null, false],
    'an app scope that’s a parent of a resource’s scope' => ['app:read catalog', null, false],
    'an app scope that’s a parent of a resource’s scope, without inherited scopes' => ['app:read catalog', null, true, false],
    'an app scope that’s a parent of a turned-off resource’s handle' => ['app:read shop', null, false],
    'an app scope that’s a parent of a turned-off resource’s handle, without inherited scopes' => ['app:read shop', null, true, false],
]);

it('refuses authorization requests on the routes of a resource that’s been turned off', function (): void {
    enableGql();
    $clientId = $this->postJson(route('craft.graphql.oauth.register'), mcpRegistration())->json('client_id');
    $parameters = mcpAuthorizationParameters($clientId, ['scope' => 'graphql:read']);

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get(route('craft.graphql.oauth.authorize', $parameters))->assertOk();
    // The routes stay registered, as they would in a long-lived worker
    app(ProjectConfig::class)->set(ProjectConfig::PATH_GRAPHQL.'.authenticatedEnabled', false);
    app()->forgetInstance(GqlSettings::class);

    $this->post(route('craft.graphql.oauth.approve'), ['auth_token' => session('authToken')])->assertNotFound();
    $this->get(route('craft.graphql.oauth.authorize', $parameters))->assertNotFound();
    expect(Passport::authCode()->newQuery()->exists())->toBeFalse();
});

it('only approves authorization requests through the route that started them', function (string $approveRoute): void {
    Edition::set(Edition::Pro);
    enableGql();
    $user = User::query()->firstOrFail();
    $user->admin = false;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp', 'accessGraphql']);
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs($user, Cms::config()->security->getAuthGuard());
    $this->actingAs($user, config('passport.guard'));
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId, ['scope' => 'mcp:read mcp:admin'])))->assertOk();
    $location = $this->post(route($approveRoute), ['auth_token' => session('authToken')])->assertRedirect()->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $callback);

    expect($callback)->toMatchArray(['error' => 'access_denied', 'state' => 'client-state'])
        ->and(Passport::token()->newQuery()->exists())->toBeFalse();
})->with([
    'Passport’s route' => 'passport.authorizations.approve',
    'another resource’s route' => 'craft.graphql.oauth.approve',
]);

it('stops accepting tokens when their user loses the MCP permission, unless the user is an admin', function (bool $admin): void {
    Edition::set(Edition::Pro);
    enableMcp(['route' => '/mcp', 'authorizationRoute' => '/mcp']);
    $user = User::query()->firstOrFail();
    $user->admin = $admin;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessMcp']);
    Passport::actingAs($user, ['mcp:read'], 'craft-mcp');
    $discover = fn (): TestResponse => $this->postJson('/mcp', McpRequest::payload('server/discover'), McpRequest::headers('server/discover'));

    $discover()->assertOk();

    app(UserPermissions::class)->saveUserPermissions($user->id, []);
    Route::getRoutes()->getByName('craft.mcp.server')->flushController();

    $admin ? $discover()->assertOk() : $discover()->assertUnauthorized();
})->with(['non-admin' => false, 'admin' => true]);

it('requires the MCP scope', function (string $method): void {
    $user = User::query()->firstOrFail();
    Passport::actingAs($user, [], 'craft-mcp');

    $this->json($method, route('craft.mcp.server'), McpRequest::payload('server/discover'), McpRequest::headers('server/discover'))->assertForbidden();
})->with(['POST', 'DELETE']);

it('requires control panel access only for endpoints in the control panel', function (bool $cp, string $method): void {
    Edition::set(Edition::Pro);
    $path = $cp ? trim((string) Cms::config()->routing->cpTrigger, '/').'/mcp' : 'mcp';
    enableMcp(['route' => "/$path", 'authorizationRoute' => "/$path"]);
    $user = User::query()->firstOrFail();
    $user->admin = false;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessMcp']);
    Passport::actingAs($user, ['mcp:read'], 'craft-mcp');
    $headers = McpRequest::headers('server/discover');

    $response = $this->json($method, "/$path", McpRequest::payload('server/discover'), $headers);
    $cp ? $response->assertForbidden() : $response->assertStatus($method === 'POST' ? 200 : 400);

    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp']);
    Route::getRoutes()->getByName('craft.mcp.server')->flushController();

    $this->json($method, "/$path", McpRequest::payload('server/discover'), $headers)->assertStatus($method === 'POST' ? 200 : 400);
})->with(['control panel endpoint' => true, 'site endpoint' => false])->with(['POST', 'DELETE']);

it('grants the access level chosen on the consent screen', function (bool $admin, array $approval, array $options, array $granted): void {
    Edition::set(Edition::Pro);
    $user = User::query()->firstOrFail();
    $user->admin = $admin;
    $user->save();
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessCp', 'accessMcp']);

    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    $parameters = mcpAuthorizationParameters($clientId);

    $this->actingAs($user, Cms::config()->security->getAuthGuard());
    $this->get(route('craft.mcp.oauth.authorize').'?'.http_build_query($parameters))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('accessOptions', fn ($accessOptions): bool => collect($accessOptions)->pluck('value')->all() === $options));

    $location = $this->post(route('craft.mcp.oauth.approve'), [
        'auth_token' => session('authToken'),
        ...$approval,
    ])->assertRedirect()->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);

    expect(Passport::token()->newQuery()->sole()->scopes)->toBe($granted);
})->with([
    'read by default' => [true, [], ['mcp:read', 'mcp:write', 'mcp:admin'], ['mcp:read']],
    'write' => [true, ['access' => 'mcp:write'], ['mcp:read', 'mcp:write', 'mcp:admin'], ['mcp:read', 'mcp:write']],
    'admin' => [true, ['access' => 'mcp:admin'], ['mcp:read', 'mcp:write', 'mcp:admin'], ['mcp:read', 'mcp:write', 'mcp:admin']],
    'admin for a non-admin' => [false, ['access' => 'mcp:admin'], ['mcp:read', 'mcp:write'], ['mcp:read']],
]);

it('accepts the consent screen’s auth token after its deferred props load', function (): void {
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'showBadgeCount' => true],
    ]);
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $consent = $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)))->assertOk();
    $authToken = $consent->inertiaProps('authToken');
    $consent->assertInertia(fn (AssertableInertia $page) => $page
        ->loadDeferredProps('default', fn (AssertableInertia $reload) => $reload->has('navSourceBadges'))
        ->reloadOnly('authToken', fn (AssertableInertia $reload) => $reload->where('authToken', $authToken)));

    $location = $this->post(route('craft.mcp.oauth.approve'), [
        'auth_token' => $authToken,
    ])->assertRedirect()->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);
});

it('gives a consent screen’s partial reload the auth token for its own client', function (): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    $otherClientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration(['client_name' => 'Other MCP client']))->json('client_id');

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $consent = $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($clientId)))->assertOk();
    $this->get(route('craft.mcp.oauth.authorize', mcpAuthorizationParameters($otherClientId)))->assertOk();

    $consent->assertInertia(function (AssertableInertia $page) use (&$authToken): void {
        $page->reloadOnly('authToken', function (AssertableInertia $reload) use (&$authToken): void {
            $authToken = $reload->toArray()['props']['authToken'];
        });
    });

    $location = $this->post(route('craft.mcp.oauth.approve'), [
        'auth_token' => $authToken,
    ])->assertRedirect()->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);
});

it('reuses the earlier access level when a client authorizes again', function (): void {
    $clientId = $this->postJson(route('craft.mcp.oauth.register'), mcpRegistration())->json('client_id');
    $authorizeUrl = fn (string $scope): string => route('craft.mcp.oauth.authorize').'?'.http_build_query(mcpAuthorizationParameters($clientId, ['scope' => $scope]));

    $this->actingAs(User::query()->firstOrFail(), Cms::config()->security->getAuthGuard());
    $this->get($authorizeUrl('mcp:read mcp:write mcp:admin'))->assertOk();
    $location = $this->post(route('craft.mcp.oauth.approve'), [
        'auth_token' => session('authToken'),
        'access' => 'mcp:write',
    ])->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);

    $location = $this->get($authorizeUrl('mcp:read mcp:write mcp:admin'))->assertRedirect()->headers->get('Location');
    mcpExchangeAuthorizationCode($this, $clientId, $location);

    expect(Passport::token()->newQuery()->pluck('scopes')->all())->toBe([['mcp:read', 'mcp:write'], ['mcp:read', 'mcp:write']]);

    $this->get($authorizeUrl('mcp:admin'))->assertOk();
});

it('exposes only the tools the token scope covers', function (array $scopes, array $visible, array $hidden): void {
    Passport::actingAs(User::query()->firstOrFail(), $scopes, 'craft-mcp');

    $names = array_column(McpRequest::tools($this), 'name');

    expect(array_diff($visible, $names))->toBe([])
        ->and(array_intersect($hidden, $names))->toBe([]);
})->with([
    'read' => [['mcp:read'], ['elements_list', 'assets_transform_url'], ['elements_create', 'configuration_list']],
    'write' => [['mcp:write'], ['elements_list', 'elements_create'], ['configuration_list']],
    'admin' => [['mcp:admin'], ['elements_list', 'elements_create', 'configuration_list'], []],
]);

it('rejects calls to tools outside the token scope', function (): void {
    Passport::actingAs(User::query()->firstOrFail(), ['mcp:read'], 'craft-mcp');

    McpRequest::send($this, 'tools/call', ['name' => 'elements_delete', 'arguments' => ['type' => 'entry', 'id' => 1]])
        ->assertJsonPath('error.message', 'Tool not found: "elements_delete".');
});

it('requires write access for upload sessions', function (array $scopes, int $status): void {
    $user = User::query()->firstOrFail();
    Passport::actingAs($user, ['mcp:write'], 'craft-mcp');
    $upload = McpRequest::send($this, 'tools/call', [
        'name' => 'assets_upload_prepare',
        'arguments' => ['filename' => 'notes.txt', 'size' => 3, 'volumeId' => Volume::factory()->create()->id],
    ])->assertJsonPath('result.isError', false)->json('result.structuredContent.upload');

    Passport::actingAs($user, $scopes, 'craft-mcp');

    $this->getJson(route('craft.mcp.uploads.status', ['upload' => $upload['id']]))->assertStatus($status);
})->with([
    'read' => [['mcp:read'], 403],
    'write' => [['mcp:write'], 200],
]);

it('doesn’t register Passport’s device authorization routes', function () {
    expect(Route::has('passport.device'))->toBeFalse()
        ->and(Route::has('passport.device.code'))->toBeFalse()
        ->and(Route::has('passport.device.authorizations.authorize'))->toBeFalse();

    $this->get('/oauth/device')->assertNotFound();
    $this->post('/oauth/device/code')->assertNotFound();
});
