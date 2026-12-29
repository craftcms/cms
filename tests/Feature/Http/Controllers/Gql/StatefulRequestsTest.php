<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Http\Controllers\Gql\ApiController;
use CraftCms\Cms\Support\Facades\Gql as GqlFacade;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

const STATEFUL_ORIGIN = 'https://spa.example.com';

/** Only users who can query other users have a `users` field, so its presence shows which schema a request got. */
const STATEFUL_QUERY = '{ ping users(email: "nobody@example.com") { id } }';

beforeEach(function () {
    // Laravel skips CSRF verification in the testing environment.
    $this->app->instance('env', 'local');
    Cms::config()->security->statefulDomains = ['spa.example.com'];

    $schema = GqlFacade::getPublicSchema();
    $schema->scope = [statefulSiteScope()];
    GqlFacade::saveSchema($schema);

    $token = GqlFacade::getPublicToken();
    $token->enabled = true;
    GqlFacade::saveToken($token);

    $this->withSession(['_token' => 'csrf']);
});

afterEach(function () {
    Cms::config()->security->statefulDomains = [];
});

function statefulSiteScope(): string
{
    return 'sites.'.Sites::getPrimarySite()->uid.':read';
}

function statefulUser(bool $accessGraphql = true): UserModel
{
    $permissions = $accessGraphql ? ['viewUsers', 'accessGraphql'] : ['viewUsers'];

    return UserModel::findOrFail(UserModel::factory()->withPermissions($permissions)->createElement(['admin' => false])->id);
}

function statefulGraphql(array $headers, string $query = STATEFUL_QUERY): TestResponse
{
    app(Gql::class)->flushCaches();

    return graphQL($query, $headers);
}

function activeSchemaHasSession(): bool
{
    return app(Gql::class)->getActiveSchema()->session;
}

it('gives signed-in users their own schema', function () {
    actingAs(statefulUser());

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-CSRF-TOKEN' => 'csrf'])
        ->assertOk()
        ->assertJsonPath('data', ['ping' => 'pong', 'users' => []])
        ->assertHeader('Access-Control-Allow-Origin', STATEFUL_ORIGIN)
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeaderContains('Cache-Control', 'no-store');

    expect(activeSchemaHasSession())->toBeTrue();
});

it('gives users without GraphQL access the public schema', function () {
    actingAs(statefulUser(false));

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-CSRF-TOKEN' => 'csrf'])
        ->assertOk()
        ->assertJsonPath('errors.0.message', 'Cannot query field "users" on type "Query".');

    expect(activeSchemaHasSession())->toBeTrue();
});

it('requires a valid CSRF token from signed-in users', function (array $headers) {
    actingAs(statefulUser());

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, ...$headers])->assertStatus(419);
})->with([
    'no token' => [[]],
    'wrong token' => [['X-CSRF-TOKEN' => 'nope']],
]);

it('gives guests the public schema with their session when they send a CSRF token', function () {
    statefulGraphql(['Origin' => STATEFUL_ORIGIN], '{ ping }')
        ->assertOk()
        ->assertJsonPath('data.ping', 'pong');
    expect(activeSchemaHasSession())->toBeFalse();

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-CSRF-TOKEN' => 'csrf'], '{ ping }')
        ->assertOk()
        ->assertJsonPath('data.ping', 'pong');
    expect(activeSchemaHasSession())->toBeTrue();

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-CSRF-TOKEN' => 'nope'], '{ ping }')
        ->assertStatus(419);
});

it('doesn’t give unlisted origins the session', function () {
    actingAs(statefulUser());

    statefulGraphql(['Origin' => 'https://evil.example.com', 'X-CSRF-TOKEN' => 'csrf'])
        ->assertOk()
        ->assertJsonPath('errors.0.message', 'Cannot query field "users" on type "Query".')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    expect(activeSchemaHasSession())->toBeFalse();
});

it('requires a valid CSRF token for admins’ schema overrides, whatever tokens they send', function (array $tokens) {
    actingAs(User::findOne());

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-Craft-Gql-Schema' => '*', ...$tokens], '{ ping }')
        ->assertStatus(419);

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-Craft-Gql-Schema' => '*', 'X-CSRF-TOKEN' => 'csrf', ...$tokens], '{ ping }')
        ->assertOk()
        ->assertJsonPath('data.ping', 'pong');

    expect(activeSchemaHasSession())->toBeTrue();
})->with([
    'no token' => [[]],
    'GraphQL token' => [['X-Craft-Gql-Token' => 'bogus']],
    'bearer token' => [['Authorization' => 'Bearer bogus']],
]);

it('rejects schema overrides from stateful domains that aren’t POST requests', function () {
    actingAs(User::findOne());

    get(route('craft.graphql.api').'?query=%7Bping%7D', ['Origin' => STATEFUL_ORIGIN, 'X-Craft-Gql-Schema' => '*'])
        ->assertBadRequest();

    get(route('craft.graphql.api').'?query=%7Bping%7D', ['X-Craft-Gql-Schema' => '*'])
        ->assertOk()
        ->assertJsonPath('data.ping', 'pong');
});

it('gives custom routes to the API the session', function () {
    Route::middleware(['web', 'craft', 'craft.web'])->any('custom-api', ApiController::class);
    actingAs(statefulUser());

    postJson('/custom-api', ['query' => STATEFUL_QUERY], ['Origin' => STATEFUL_ORIGIN, 'X-CSRF-TOKEN' => 'csrf'])
        ->assertOk()
        ->assertJsonPath('data', ['ping' => 'pong', 'users' => []]);
});

it('lets GraphQL tokens take precedence over the session', function () {
    $schema = new GqlSchema(['name' => 'Ping only', 'scope' => [statefulSiteScope()]]);
    GqlFacade::saveSchema($schema);
    $token = new GqlToken([
        'name' => 'Ping only',
        'accessToken' => Str::random(32),
        'enabled' => true,
        'schemaId' => $schema->id,
    ]);
    GqlFacade::saveToken($token);

    actingAs(statefulUser());

    statefulGraphql(['Origin' => STATEFUL_ORIGIN, 'X-Craft-Gql-Token' => $token->accessToken])
        ->assertOk()
        ->assertJsonPath('errors.0.message', 'Cannot query field "users" on type "Query".');

    expect(activeSchemaHasSession())->toBeFalse();
});

it('answers preflight requests from stateful domains', function () {
    call('OPTIONS', '/actions/users/login', server: [
        'HTTP_ORIGIN' => STATEFUL_ORIGIN,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-csrf-token',
    ])
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', STATEFUL_ORIGIN)
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Access-Control-Allow-Headers', 'content-type,x-csrf-token')
        ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');

    call('OPTIONS', '/actions/users/login', server: [
        'HTTP_ORIGIN' => 'https://evil.example.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
});

it('varies responses by Origin while stateful domains are set', function () {
    expect(get('/')->headers->all('Vary'))->toContain('Origin');

    Cms::config()->security->statefulDomains = [];

    expect(implode(',', get('/')->headers->all('Vary')))->not->toContain('Origin');
});
