<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\PersonalAccessTokens\PersonalAccessTokens;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Gql as GqlFacade;
use CraftCms\Cms\Support\Facades\Revisions;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $key = passportKey();
    openssl_pkey_export($key, $privateKey);
    config()->set('passport.private_key', $privateKey);
    config()->set('passport.public_key', openssl_pkey_get_details($key)['key']);

    gqlDisablePublicToken();

    $entryType = EntryType::factory()->create(['handle' => 'article']);
    $this->section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    EntryTypes::refreshEntryTypes();
    $this->editor = UserModel::factory()
        ->withPermissions([
            'accessCp',
            'accessGraphql',
            "viewEntries:{$this->section->uid}",
            "saveEntries:{$this->section->uid}",
            "deleteEntries:{$this->section->uid}",
        ])
        ->createElement(['admin' => false]);

    $this->own = EntryModel::factory()->forSection($this->section)->forEntryType($entryType)->createElement();
    $this->own->setAuthorIds([$this->editor->id]);
    Elements::saveElement($this->own);
    $this->peer = EntryModel::factory()->forSection($this->section)->forEntryType($entryType)->createElement();
});

function gqlUserToken(User $user, array $scopes = ['graphql:read']): string
{
    return app(PersonalAccessTokens::class)->create($user, 'Test', $scopes, new DateInterval('P7D'));
}

function gqlAsUser(string $token, string $query): TestResponse
{
    app(Factory::class)->forgetGuards();

    return graphQL($query, ['Authorization' => "Bearer $token"]);
}

it('only returns the entries the token’s user can view', function (): void {
    gqlAsUser(gqlUserToken($this->editor), '{ entries(section: "news") { id } }')
        ->assertOk()
        ->assertJsonPath('data.entries', [['id' => (string) $this->own->id]]);
});

it('varies cached results by the user’s permissions', function (): void {
    Cms::config()->gql->enableCaching = true;
    actingAs(UserModel::findOrFail($this->editor->id));
    $gql = app(Gql::class);
    $query = '{ entries(section: "news") { id } }';
    $ids = fn (): array => collect($gql->executeQuery($gql->getSchemaForUser($this->editor, false), $query)['data']['entries'])->pluck('id')->all();

    expect($ids())->toBe([(string) $this->own->id]);

    app(UserPermissions::class)->saveUserPermissions($this->editor->id, [
        'accessCp',
        "viewEntries:{$this->section->uid}",
        "viewPeerEntries:{$this->section->uid}",
    ]);

    expect($ids())->toEqualCanonicalizing([(string) $this->own->id, (string) $this->peer->id]);
});

it('only lets write tokens delete entries the user may delete', function (): void {
    $writeToken = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($writeToken, "mutation { deleteEntry(id: {$this->peer->id}) }")
        ->assertJsonPath('errors.0.message', 'Unable to perform the action.');

    gqlAsUser(gqlUserToken($this->editor), "mutation { deleteEntry(id: {$this->own->id}) }")
        ->assertJsonPath('data', null);

    expect(Entry::find()->id([$this->own->id, $this->peer->id])->status(null)->count())->toBe(2);

    gqlAsUser($writeToken, "mutation { deleteEntry(id: {$this->own->id}) }")
        ->assertJsonPath('data.deleteEntry', true);

    expect(Entry::find()->id($this->own->id)->status(null)->exists())->toBeFalse()
        ->and(Entry::find()->id($this->peer->id)->status(null)->exists())->toBeTrue();
});

it('limits and counts only visible children in a mutation', function (): void {
    $structure = Structure::factory()->create();
    $this->section->type = SectionType::Structure;
    $this->section->structureId = $structure->id;
    $this->section->save();
    Sections::refreshSections();
    $child = EntryModel::factory()->forSection($this->section)->forEntryType(EntryType::findOrFail($this->own->typeId))->createElement();
    $child->setAuthorIds([$this->editor->id]);
    Elements::saveElement($child);
    Structures::appendToRoot($structure->id, $this->own);
    Structures::append($structure->id, $this->peer, $this->own);
    Structures::append($structure->id, $child, $this->own);
    $token = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($token, <<<GRAPHQL
        mutation {
          saved: save_news_article_Entry(id: {$this->own->id}, title: "Updated") {
            children(orderBy: "id asc", limit: 1) { id }
            _count(field: "children")
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved', ['children' => [['id' => (string) $child->id]], '_count' => 1]);
});

it('limits and counts only visible revisions in a mutation', function (): void {
    $this->own->setAuthorIds([User::find()->admin()->one()->id]);
    $hidden = Revisions::createRevision($this->own, force: true);
    $this->own->setAuthorIds([$this->editor->id]);
    $visible = Revisions::createRevision($this->own, force: true);
    $token = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($token, <<<GRAPHQL
        mutation {
          saved: save_news_article_Entry(id: {$this->own->id}, title: "Updated") {
            revisions(id: [$hidden, $visible], orderBy: "id asc", limit: 1) { id }
            _count(field: "revisions")
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved', ['revisions' => [['id' => (string) $visible]], '_count' => 1]);
});

it('returns a Matrix field named drafts on the saved entry', function (): void {
    $block = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $owner = EntryModel::factory()->forSection($this->section)->forEntryType(EntryType::findOrFail($this->own->typeId))
        ->withField('drafts', Matrix::class, ['entryTypes' => [$block->id]])
        ->createElementWithFields()->element;
    $owner->setAuthorIds([$this->editor->id]);
    $owner->setFieldValue('drafts', ['new1' => ['type' => 'block', 'title' => 'First']]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $token = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($token, <<<GRAPHQL
        mutation {
          saved: save_news_article_Entry(id: {$owner->id}, title: "Updated") {
            drafts { ... on block_Entry { title } }
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved.drafts', [['title' => 'First']]);
});

it('limits mutation results to the first visible draft', function (): void {
    $drafts = app(Drafts::class);
    $drafts->createDraft($this->own, User::find()->admin()->one()->id, 'Peer');
    $drafts->createDraft($this->own, $this->editor->id, 'Mine');
    $token = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($token, <<<GRAPHQL
        mutation {
          saved: save_news_article_Entry(id: {$this->own->id}, title: "Updated") {
            drafts(orderBy: "id asc", limit: 1) { draftName }
            _count(field: "drafts")
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved.drafts', [['draftName' => 'Mine']])
        ->assertJsonPath('data.saved._count', 1);
});

it('returns drafts of a Matrix entry the editor can view through its owner', function (): void {
    $block = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $owner = EntryModel::factory()->forSection($this->section)->forEntryType(EntryType::findOrFail($this->own->typeId))
        ->withField('blocks', Matrix::class, ['entryTypes' => [$block->id]])
        ->createElementWithFields()->element;
    $owner->setAuthorIds([$this->editor->id]);
    $owner->setFieldValue('blocks', ['new1' => ['type' => 'block', 'title' => 'First']]);
    expect(Elements::saveElement($owner))->toBeTrue();
    $entry = Entry::find()->ownerId($owner->id)->one();
    $draft = app(Drafts::class)->createDraft($entry, $this->editor->id, 'Mine');
    expect($this->editor->can('view', $draft))->toBeTrue();
    $token = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($token, <<<GRAPHQL
        mutation {
          saved: save_blocksField_block_Entry(id: {$entry->id}, ownerId: {$owner->id}, title: "Updated") {
            drafts { draftName }
            _count(field: "drafts")
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved.drafts', [['draftName' => 'Mine']])
        ->assertJsonPath('data.saved._count', 1);
});

it('only lets write tokens create drafts of entries the user can view', function (): void {
    $writeToken = gqlUserToken($this->editor, ['graphql:read', 'graphql:write']);

    gqlAsUser($writeToken, "mutation { createDraft(id: {$this->peer->id}, name: \"Peer\") }")
        ->assertJsonPath('errors.0.message', 'Unable to perform the action.');

    expect(Entry::find()->draftOf($this->peer)->draftCreator($this->editor)->status(null)->exists())->toBeFalse();

    $draftId = (int) gqlAsUser($writeToken, "mutation { createDraft(id: {$this->own->id}, name: \"Mine\") }")
        ->assertJsonMissingPath('errors')
        ->json('data.createDraft');

    expect(Entry::find()->draftId($draftId)->status(null)->exists())->toBeTrue();
});

it('returns the token’s user as currentUser', function (): void {
    gqlAsUser(gqlUserToken($this->editor), '{ currentUser { id } }')
        ->assertOk()
        ->assertJsonPath('data.currentUser.id', (string) $this->editor->id);
});

it('rejects invalid access tokens and tokens without a GraphQL scope', function (Closure $token): void {
    gqlAsUser($token($this->editor), '{ __typename }')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token", resource_metadata="'.url('/.well-known/oauth-protected-resource/graphql').'", scope="graphql:read graphql:write"');
})->with([
    'malformed' => [fn (User $user): string => 'not.a.jwt'],
    'no GraphQL scope' => [function (User $user): string {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Personal Access Client', 'craft');

        return UserModel::findOrFail($user->id)->createToken('MCP', ['mcp:read'])->accessToken;
    }],
    'user suspended after the token was issued' => [function (User $user): string {
        $token = gqlUserToken($user);
        Users::suspendUser($user);

        return $token;
    }],
]);

it('rejects invalid access tokens without OAuth keys', function (): void {
    config()->set('passport.private_key');
    config()->set('passport.public_key');
    $previousKeyPath = Passport::$keyPath;
    Passport::loadKeysFrom(sys_get_temp_dir().'/craft-missing-passport-keys');

    try {
        gqlAsUser('a.b.c', '{ __typename }')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Invalid access token.')
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token", resource_metadata="'.url('/.well-known/oauth-protected-resource/graphql').'", scope="graphql:read graphql:write"');
    } finally {
        Passport::$keyPath = $previousKeyPath;
    }
});

it('only accepts access tokens while authenticated access is enabled', function (): void {
    $schema = new GqlSchema(['name' => 'Front end', 'scope' => GqlHelper::createFullAccessSchema()->scope]);
    GqlFacade::saveSchema($schema);
    GqlFacade::saveToken(new GqlToken(['name' => 'Front end', 'schemaId' => $schema->id, 'accessToken' => 'front-end', 'enabled' => true]));
    $userToken = gqlUserToken($this->editor);

    enableGql(['authenticatedEnabled' => false]);

    gqlAsUser($userToken, '{ currentUser { id } }')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'The GraphQL API doesn’t accept access tokens.');
    // GraphQL tokens are tied to their schemas, so they keep working
    graphQL('{ entries(section: "news") { id } }', ['Authorization' => 'Bearer front-end'])
        ->assertOk()
        ->assertJsonCount(2, 'data.entries');
    $this->get('/.well-known/oauth-protected-resource/graphql')->assertNotFound();
    expect(app(PersonalAccessTokens::class)->scopeGroups()->keys())->not->toContain('graphql');

    enableGql(['authenticatedEnabled' => true]);

    expect(app(PersonalAccessTokens::class)->scopeGroups()->keys())->toContain('graphql');
    gqlAsUser($userToken, '{ currentUser { id } }')
        ->assertOk()
        ->assertJsonPath('data.currentUser.id', (string) $this->editor->id);
});

it('keeps the request’s site token out of its OAuth discovery metadata', function (): void {
    $headers = ['X-Craft-Site-Token' => Crypt::encrypt(Sites::getPrimarySite()->id.':'.time())];

    $resource = $this->getJson('https://localhost/.well-known/oauth-protected-resource/graphql', $headers)
        ->assertOk()
        ->assertJsonPath('resource', config('app.url').'/graphql')
        ->json();

    expect($resource['authorization_servers'])->toBe([config('app.url').'/graphql']);
});

it('lets OAuth clients discover, register for, and use the API with the access level the user chooses', function (?string $access, array $granted, bool $canDelete): void {
    $challenge = gqlAsUser('not.a.jwt', '{ __typename }')->assertUnauthorized()->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', $challenge, $match);

    $resource = $this->getJson($match[1])
        ->assertOk()
        ->assertJsonPath('resource', url('/graphql'))
        ->assertJsonPath('scopes_supported', ['graphql:read', 'graphql:write'])
        ->json();
    $issuer = parse_url($resource['authorization_servers'][0]);
    $metadata = $this->getJson("{$issuer['scheme']}://{$issuer['host']}/.well-known/oauth-authorization-server{$issuer['path']}")
        ->assertOk()
        ->assertJsonPath('token_endpoint', route('passport.token'))
        ->json();

    $clientId = $this->postJson($metadata['registration_endpoint'], [
        'client_name' => 'Test GraphQL client',
        'redirect_uris' => ['https://client.example/callback'],
    ])->assertCreated()->assertJsonPath('scope', 'graphql:read graphql:write')->json('client_id');

    actingAs(UserModel::findOrFail($this->editor->id), Cms::config()->security->getAuthGuard());
    $this->get($metadata['authorization_endpoint'].'?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example/callback',
        'scope' => 'graphql:read graphql:write',
        'state' => 'client-state',
        'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 43), true)), '+/', '-_'), '='),
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('clientName', 'Test GraphQL client')
            ->where('accessOptions', fn ($options): bool => collect($options)->pluck('value')->all() === ['graphql:read', 'graphql:write'])
            ->where('approveAction', route('craft.graphql.oauth.approve')));

    $location = $this->post(route('craft.graphql.oauth.approve'), array_filter([
        'auth_token' => session('authToken'),
        'access' => $access,
    ]))->assertRedirect()->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $callback);

    $accessToken = $this->postJson($metadata['token_endpoint'], [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'https://client.example/callback',
        'code' => $callback['code'],
        'code_verifier' => str_repeat('v', 43),
    ])->assertOk()->json('access_token');

    expect(Passport::token()->newQuery()->sole()->scopes)->toBe($granted);

    gqlAsUser($accessToken, '{ entries(section: "news") { id } }')
        ->assertOk()
        ->assertJsonPath('data.entries', [['id' => (string) $this->own->id]]);
    gqlAsUser($accessToken, "mutation { deleteEntry(id: {$this->own->id}) }");

    expect(Entry::find()->id($this->own->id)->status(null)->exists())->toBe(! $canDelete);
})->with([
    'read only by default' => [null, ['graphql:read'], false],
    'read and write' => ['graphql:write', ['graphql:read', 'graphql:write'], true],
]);

it('lets OAuth clients discover the API’s OAuth endpoints', function (bool $headlessMode, bool $cpRequest): void {
    Cms::config()->headlessMode = $headlessMode;
    $apiPath = ($cpRequest ? Cms::config()->routing->cpTrigger.'/' : '').'api/graphql';
    enableGql(['route' => "/$apiPath"]);

    $challenge = $this->postJson("/$apiPath", ['query' => '{ __typename }'], ['Authorization' => 'Bearer not.a.jwt'])
        ->assertUnauthorized()
        ->headers->get('WWW-Authenticate');
    preg_match('/resource_metadata="([^"]+)"/', $challenge, $match);

    $resource = $this->getJson($match[1])->assertOk()->json();
    $issuer = parse_url($resource['authorization_servers'][0]);
    $metadata = $this->getJson("{$issuer['scheme']}://{$issuer['host']}/.well-known/oauth-authorization-server{$issuer['path']}")
        ->assertOk()
        ->json();

    expect($resource['resource'])->toEndWith("://localhost/$apiPath")
        ->and($metadata['issuer'])->toBe($resource['authorization_servers'][0]);
    $this->postJson($metadata['token_endpoint'])->assertStatus(400);
    $this->postJson($metadata['registration_endpoint'])->assertStatus(400);
    $this->get($metadata['authorization_endpoint'])->assertStatus(400);
})->with([
    'in headless mode' => [true, false],
    'at a control panel endpoint' => [false, true],
]);

it('pairs X-Craft-Gql-Token headers with the user’s access token or session', function (): void {
    Cms::config()->gql->enableCaching = true;
    $schema = new GqlSchema(['name' => 'Front end', 'scope' => GqlHelper::createFullAccessSchema()->scope]);
    GqlFacade::saveSchema($schema);
    GqlFacade::saveToken(new GqlToken(['name' => 'Front end', 'schemaId' => $schema->id, 'accessToken' => 'front-end', 'enabled' => true]));

    // The user can only use the API, so the schema can only come from the GraphQL token
    $user = UserModel::factory()->withPermissions(['accessGraphql'])->createElement(['admin' => false]);
    $draft = app(Drafts::class)->createDraft($this->peer, $user->id, provisional: true);
    $draft->title = 'Unsaved changes';
    Elements::saveElement($draft);
    $userToken = gqlUserToken($user);
    $published = $this->peer->title;
    $title = function (array $headers): ?string {
        app(Factory::class)->forgetGuards();

        return graphQL("{ entry(id: {$this->peer->id}, withProvisionalDrafts: true) { title } }", $headers)
            ->assertOk()
            ->json('data.entry.title');
    };

    // Results are cached, so the user's provisional drafts must not leak into other requests. Save the pending project
    // config first, so the cache keys don't change between requests.
    app(ProjectConfig::class)->saveModifiedConfigData();
    expect($title(['X-Craft-Gql-Token' => 'front-end', 'Authorization' => "Bearer $userToken"]))->toBe('Unsaved changes')
        ->and($title(['X-Craft-Gql-Token' => 'front-end']))->toBe($published)
        // Without the GraphQL token, the schema is the user's own, which can't query entries
        ->and($title(['Authorization' => "Bearer $userToken"]))->toBeNull();

    // Results that depend on the user's permissions change with them
    $editable = fn (): array => graphQL('{ entries(section: "news", editable: true) { id } }', [
        'X-Craft-Gql-Token' => 'front-end',
        'Authorization' => "Bearer $userToken",
    ])->assertOk()->json('data.entries');
    app(Factory::class)->forgetGuards();
    expect($editable())->toBe([]);
    app(UserPermissions::class)->saveUserPermissions($user->id, ['accessGraphql', "viewEntries:{$this->section->uid}", "viewPeerEntries:{$this->section->uid}"]);
    app(Factory::class)->forgetGuards();
    expect($editable())->toEqualCanonicalizing([['id' => (string) $this->own->id], ['id' => (string) $this->peer->id]]);

    app(Factory::class)->forgetGuards();
    graphQL('{ __typename }', ['X-Craft-Gql-Token' => 'nope', 'Authorization' => "Bearer $userToken"])->assertBadRequest();
    app(Factory::class)->forgetGuards();
    graphQL('{ __typename }', ['X-Craft-Gql-Token' => 'front-end', 'Authorization' => 'Bearer aaa.bbb.ccc'])->assertUnauthorized();

    // The same goes for users authenticated by their session
    app(Factory::class)->forgetGuards();
    actingAs(UserModel::findOrFail($user->id), Cms::config()->security->getAuthGuard());
    graphQL("{ entry(id: {$this->peer->id}, withProvisionalDrafts: true) { title } }", ['X-Craft-Gql-Token' => 'front-end'])
        ->assertOk()
        ->assertJsonPath('data.entry.title', 'Unsaved changes');
});

it('requires control panel access for access tokens sent to a control panel endpoint', function (): void {
    $cpPath = '/'.Cms::config()->routing->cpTrigger.'/api/graphql';
    $request = function (string $token, string $path = '/graphql'): TestResponse {
        app(Factory::class)->forgetGuards();

        return $this->postJson($path, ['query' => '{ ping }'], ['Authorization' => "Bearer $token"]);
    };
    $siteUser = UserModel::factory()->withPermissions(['accessGraphql'])->createElement(['admin' => false]);
    $siteToken = gqlUserToken($siteUser);
    $editorToken = gqlUserToken($this->editor);

    $request($siteToken)->assertOk()->assertJsonPath('data.ping', 'pong');

    enableGql(['route' => $cpPath]);
    $request($siteToken, $cpPath)->assertForbidden();
    $request($editorToken, $cpPath)->assertOk()->assertJsonPath('data.ping', 'pong');
});

it('requires offline access for access tokens while the system is offline', function (): void {
    $cpPath = '/'.Cms::config()->routing->cpTrigger.'/api/graphql';
    $request = function (string $token, string $path = '/graphql'): TestResponse {
        app(Factory::class)->forgetGuards();

        return $this->postJson($path, ['query' => '{ ping }'], ['Authorization' => "Bearer $token"]);
    };
    $user = fn (array $permissions) => UserModel::factory()->withPermissions(['accessGraphql', ...$permissions])->createElement(['admin' => false]);
    $tokens = [
        'none' => gqlUserToken($user([])),
        'site' => gqlUserToken($user(['accessSiteWhenSystemIsOff'])),
        'cp' => gqlUserToken($user(['accessCp'])),
        'cpOffline' => gqlUserToken($user(['accessCp', 'accessCpWhenSystemIsOff'])),
    ];
    app()->maintenanceMode()->activate([]);

    try {
        $request($tokens['none'])->assertServiceUnavailable();
        $request($tokens['site'])->assertOk()->assertJsonPath('data.ping', 'pong');
        enableGql(['route' => $cpPath]);
        $request($tokens['cp'], $cpPath)->assertServiceUnavailable();
        $request($tokens['cpOffline'], $cpPath)->assertOk()->assertJsonPath('data.ping', 'pong');
    } finally {
        app()->maintenanceMode()->deactivate();
    }
});

it('requires the GraphQL permission for access tokens, unless the user is an admin', function (): void {
    $user = UserModel::factory()->withPermissions(['accessCp'])->createElement(['admin' => false]);

    expect(app(PersonalAccessTokens::class)->scopeGroupsFor($user)->has('graphql'))->toBeFalse()
        ->and(fn () => gqlUserToken($user))->toThrow(InvalidArgumentException::class);

    $admin = UserModel::factory()->createElement(['admin' => true]);
    gqlAsUser(gqlUserToken($admin), '{ ping }')->assertOk()->assertJsonPath('data.ping', 'pong');

    // Tokens stop working when their user loses it
    $token = gqlUserToken($this->editor);
    gqlAsUser($token, '{ ping }')->assertOk()->assertJsonPath('data.ping', 'pong');
    app(UserPermissions::class)->saveUserPermissions($this->editor->id, ['accessCp']);
    gqlAsUser($token, '{ ping }')->assertUnauthorized();
});
