<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Http\Controllers\Gql\SchemasController;
use CraftCms\Cms\Http\Controllers\Gql\SettingsController as GqlSettingsController;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Inertia\Testing\AssertableInertia;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\patch;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    Session::passwordConfirmed();
});

it('requires authentication for schema pages', function (): void {
    $schema = createSchemaForSchemasControllerTest();

    Auth::logout();

    get(cp_url('settings/graphql'))->assertRedirect();
    get(cp_url('settings/graphql/schemas/new'))->assertRedirect();
    get(cp_url('settings/graphql/schemas/public'))->assertRedirect();
    get(action([SchemasController::class, 'edit'], ['schemaId' => $schema->id]))->assertRedirect();
});

it('requires admin access for schema pages and actions', function (): void {
    $schema = createSchemaForSchemasControllerTest();

    CraftCms\Cms\User\Models\User::first()->update(['admin' => false]);
    UserPermissions::saveUserPermissions(CraftCms\Cms\User\Models\User::first()->id, ['accessCp']);
    actingAs(User::findOne());

    get(cp_url('settings/graphql'))->assertForbidden();
    get(cp_url('settings/graphql/schemas/new'))->assertForbidden();
    get(cp_url('settings/graphql/schemas/public'))->assertForbidden();
    get(action([SchemasController::class, 'edit'], ['schemaId' => $schema->id]))->assertForbidden();

    postJson(action([SchemasController::class, 'store']), [
        'name' => 'Protected Schema',
        'permissions' => schemaControllerScope(),
    ])->assertForbidden();

    deleteJson(action([SchemasController::class, 'destroy'], ['schemaId' => $schema->id]))->assertForbidden();
});

it('shows schemas read-only when admin changes are disabled', function (): void {
    $schema = createSchemaForSchemasControllerTest();
    Cms::config()->allowAdminChanges = false;

    get(action([SchemasController::class, 'create']))->assertForbidden();
    get(action([SchemasController::class, 'edit'], ['schemaId' => $schema->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', true));
    patchJson(action([SchemasController::class, 'update'], ['schemaId' => $schema->id]), [
        'name' => 'Changed',
        'permissions' => schemaControllerScope(),
    ])->assertForbidden();
    deleteJson(action([SchemasController::class, 'destroy'], ['schemaId' => $schema->id]))->assertForbidden();

    $table = collect(flattenUiNodes(get(action([GqlSettingsController::class, 'index']))->inertiaProps('ui.nodes')))
        ->firstWhere('component', 'craft:admin-table');

    expect(collect($table['props']['rows'])->pluck('name.label'))->toContain($schema->name)
        ->and($table['props']['createUrl'] ?? null)->toBeNull()
        ->and(collect($table['props']['rows'])->firstWhere('id', $schema->id))->not->toHaveKey('_deleteUrl');
});

it('redirects the old schema URLs to the settings screen', function (): void {
    $schema = createSchemaForSchemasControllerTest();

    get(cp_url('graphql/schemas'))->assertRedirect(cp_url('settings/graphql'));
    get(cp_url("graphql/schemas/$schema->id"))->assertRedirect(cp_url("settings/graphql/schemas/$schema->id"));
    get(cp_url('settings/graphql/schemas/public'))->assertRedirect(cp_url('settings/graphql'));
    get(action([SchemasController::class, 'edit'], ['schemaId' => Gql::getPublicSchema()->id]))->assertNotFound();
});

it('renders the schemas table, and the create and edit screens', function (): void {
    $schema = createSchemaForSchemasControllerTest([
        'name' => 'Short scope',
        'scope' => ['directive:parseRefs'],
    ]);
    $expandedSchema = createSchemaForSchemasControllerTest([
        'name' => 'Expanded scope',
        'scope' => ['entries:read', 'assets:read', 'users:read', 'entries:save', 'directive:parseRefs'],
    ]);
    $emptySchema = createSchemaForSchemasControllerTest([
        'name' => 'Empty scope',
        'scope' => [],
    ]);

    $response = get(action([GqlSettingsController::class, 'index']))
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Ui'));
    $table = collect(flattenUiNodes($response->inertiaProps('ui.nodes')))
        ->firstWhere('component', 'craft:admin-table');
    $rows = collect($table['props']['rows'])->keyBy('id');

    expect($table['props']['createUrl'])->toBe(action([SchemasController::class, 'create']))
        ->and($rows[$schema->id])->toMatchArray([
            'name' => ['label' => 'Short scope', 'url' => action([SchemasController::class, 'edit'], ['schemaId' => $schema->id])],
            'scope' => '1 directive',
            '_deleteUrl' => action([SchemasController::class, 'destroy'], ['schemaId' => $schema->id]),
            '_deleteConfirmMessage' => 'Are you sure you want to delete the “Short scope” schema?',
        ])
        ->and($rows[$expandedSchema->id]['scope'])->toBe('3 queries, 1 mutation, 1 directive')
        ->and($rows[$emptySchema->id]['scope'])->toBe('Empty');

    // The public schema has its own tab rather than a row
    expect($rows)->not->toHaveKey(Gql::getPublicSchema()->id);

    // The Schemas tab has nothing of its own to save
    $tabs = collect($response->inertiaProps('ui.nodes'))->keyBy('uid');
    expect($tabs['graphql-schemas-tab']['props']['hideFooter'] ?? null)->toBeTrue()
        ->and($tabs['graphql-settings']['props'])->not->toHaveKey('hideFooter');

    get(action([SchemasController::class, 'create']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('graphql/schemas/Edit')
            ->where('schema.id', null)
            ->where('title', 'Create a new GraphQL Schema')
            ->where('permissions', fn ($permissions) => collect($permissions)
                ->pluck('permissions')
                ->contains(fn (array $groupPermissions) => array_key_exists('directive:parseRefs', $groupPermissions))));

    get(action([SchemasController::class, 'edit'], ['schemaId' => $schema->id]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('graphql/schemas/Edit')
            ->where('schema.id', $schema->id)
            ->where('schema.scope', ['directive:parseRefs'])
            ->where('title', $schema->name));
});

it('creates and updates schemas', function (): void {
    $scope = schemaControllerScope();

    postJson(action([SchemasController::class, 'store']), [
        'name' => 'Created Schema',
        'permissions' => $scope,
    ])->assertOk();

    $schema = collect(Gql::getSchemas())->first(fn (GqlSchema $schema) => $schema->name === 'Created Schema');

    expect($schema)->not->toBeNull()
        ->and($schema?->scope)->toBe($scope);

    $updatedScope = ['directive:parseRefs'];

    patchJson(action([SchemasController::class, 'update'], ['schemaId' => $schema->id]), [
        'name' => 'Renamed Schema',
        'permissions' => $updatedScope,
    ])->assertOk();

    $updatedSchema = Gql::getSchemaById($schema->id);

    expect($updatedSchema?->name)->toBe('Renamed Schema')
        ->and($updatedSchema?->scope)->toBe($updatedScope);
});

it('redirects to the saved schema edit page when saving and continuing', function (): void {
    $response = post(action([SchemasController::class, 'store']), [
        'name' => 'Continued Schema',
        'permissions' => schemaControllerScope(),
    ]);

    $schema = collect(Gql::getSchemas())->first(fn (GqlSchema $schema) => $schema->name === 'Continued Schema');

    expect($schema)->not->toBeNull();

    $response->assertRedirect(action([SchemasController::class, 'edit'], ['schemaId' => $schema->id]));
});

it('redirects to the schema index when saving normally', function (): void {
    $schema = createSchemaForSchemasControllerTest();

    patch(action([SchemasController::class, 'update'], ['schemaId' => $schema->id]), [
        'name' => 'Normally Saved Schema',
        'permissions' => schemaControllerScope(),
        'redirect' => Crypt::encrypt('settings/graphql'),
    ])->assertRedirect(Url::cpUrl('settings/graphql'));
});

it('returns inertia validation errors for schema save failures', function (): void {
    post(action([SchemasController::class, 'store']), [
        'permissions' => schemaControllerScope(),
    ])->assertSessionHasErrors('name');
});

it('returns not found when updating an unknown schema id', function (): void {
    patchJson(action([SchemasController::class, 'update'], ['schemaId' => 999999]), [
        'name' => 'Missing Schema',
        'permissions' => schemaControllerScope(),
    ])->assertNotFound();
});

it('requires password confirmation for schema mutations', function (): void {
    $schema = createSchemaForSchemasControllerTest();

    Session::forget('auth.password_confirmed_at');

    postJson(action([SchemasController::class, 'store']), [
        'name' => 'Protected Schema',
        'permissions' => schemaControllerScope(),
    ])->assertStatus(423);

    patchJson(action([SchemasController::class, 'update'], ['schemaId' => $schema->id]), [
        'name' => 'Protected Schema',
        'permissions' => schemaControllerScope(),
    ])->assertStatus(423);
});

it('requires a schemaId before deletion', function (): void {
    expect(fn () => deleteJson(action([SchemasController::class, 'destroy']), []))
        ->toThrow(UrlGenerationException::class);
});

it('deletes private schemas and preserves the public schema', function (bool $public): void {
    $schema = $public ? Gql::getPublicSchema() : createSchemaForSchemasControllerTest();

    $response = deleteJson(action([SchemasController::class, 'destroy'], ['schemaId' => $schema->id]));

    if ($public) {
        $response->assertForbidden();
    } else {
        $response->assertOk();
    }

    expect(Gql::getSchemaById($schema->id)?->id)->toBe($public ? $schema->id : null);
})->with(['private' => false, 'public' => true]);

function schemaControllerScope(): array
{
    return GqlHelper::createFullAccessSchema()->scope;
}

function createSchemaForSchemasControllerTest(array $overrides = []): GqlSchema
{
    $schema = new GqlSchema(array_merge([
        'name' => 'Schema '.bin2hex(random_bytes(4)),
        'scope' => schemaControllerScope(),
    ], $overrides));

    expect(Gql::saveSchema($schema))->toBeTrue();

    return $schema;
}

it('enables and disables the public schema from the settings screen', function (): void {
    Gql::getPublicToken();
    $stored = fn (): bool => (bool) app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.enabled');
    $save = fn (bool $enabled) => postJson(action([GqlSettingsController::class, 'store']), [
        'enabled' => true,
        'route' => '/graphql',
        'publicSchemaEnabled' => $enabled,
    ])->assertOk();

    expect($stored())->toBeFalse();

    $save(true);
    expect($stored())->toBeTrue()
        ->and(get(action([GqlSettingsController::class, 'index']))->inertiaProps('ui.values.publicSchemaEnabled'))->toBeTrue();

    $save(false);
    expect($stored())->toBeFalse();
});

it('shows the public schema’s settings on the settings screen', function (): void {
    Gql::getPublicToken();

    $response = get(action([GqlSettingsController::class, 'index']));
    $nodes = collect(flattenUiNodes($response->inertiaProps('ui.nodes')));

    expect($nodes->pluck('control.path.0')->filter()->values()->all())
        ->toContain('publicSchemaEnabled', 'publicSchemaExpiryDate', 'publicSchemaScope')
        ->and($response->inertiaProps('elevatedFields'))->toBe(['publicSchemaScope'])
        ->and($response->inertiaProps('ui.values.publicSchemaScope'))->toBe(Gql::getPublicSchema()->scope);
});

it('shows every tab and setting while the API is disabled', function (): void {
    Gql::getPublicToken();
    enableGql(['enabled' => false, 'route' => '/saved-endpoint']);

    $response = get(action([GqlSettingsController::class, 'index']))->assertOk();
    $nodes = $response->inertiaProps('ui.nodes');

    expect(collect($nodes)->pluck('uid')->all())
        ->toBe(['graphql-settings', 'graphql-public-schema-tab', 'graphql-schemas-tab'])
        ->and(collect(flattenUiNodes($nodes))->pluck('control.path.0')->filter()->values()->all())
        ->toContain('enabled', 'authenticatedEnabled', 'route', 'publicSchemaEnabled', 'publicSchemaScope')
        ->and($response->inertiaProps('ui.values.route'))->toBe('/saved-endpoint');
});

it('saves the public schema’s scope and expiry date from the settings screen', function (): void {
    Gql::getPublicToken();
    $expiryDate = ['date' => '2026-12-31', 'time' => '15:30', 'timezone' => Cms::timezone()];
    $expectedExpiryDate = new DateTimeImmutable('2026-12-31 15:30', new DateTimeZone(Cms::timezone()));
    $scope = ['directive:parseRefs', 'directive:transform'];

    postJson(action([GqlSettingsController::class, 'store']), [
        'enabled' => true,
        'route' => '/graphql',
        'publicSchemaEnabled' => true,
        'publicSchemaExpiryDate' => $expiryDate,
        'publicSchemaScope' => $scope,
    ])->assertOk();

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN))->toMatchArray([
        'enabled' => true,
        'expiryDate' => $expectedExpiryDate->getTimestamp(),
    ])
        ->and(Gql::getSchemaById(Gql::getPublicSchema()->id)->scope)->toBe($scope);

    // A blank date clears the expiry
    postJson(action([GqlSettingsController::class, 'store']), [
        'publicSchemaExpiryDate' => ['date' => '', 'time' => '', 'timezone' => Cms::timezone()],
    ])->assertOk();

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.expiryDate'))->toBeNull();
});

it('rejects a public schema expiry date it can’t read, without saving anything', function (): void {
    Gql::getPublicToken();
    $expiryDate = ['date' => '2026-12-31', 'time' => '15:30', 'timezone' => Cms::timezone()];
    postJson(action([GqlSettingsController::class, 'store']), ['publicSchemaExpiryDate' => $expiryDate])->assertOk();
    $saved = app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.expiryDate');
    $enabled = (bool) app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL.'.enabled');

    postJson(action([GqlSettingsController::class, 'store']), [
        'enabled' => ! $enabled,
        'publicSchemaExpiryDate' => ['date' => 'not a date', 'time' => '', 'timezone' => Cms::timezone()],
    ])->assertUnprocessable()->assertJsonValidationErrors(['publicSchemaExpiryDate']);

    expect($saved)->not->toBeNull()
        ->and(app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL_PUBLIC_TOKEN.'.expiryDate'))->toBe($saved)
        ->and((bool) app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL.'.enabled'))->toBe($enabled);
});

it('requires password confirmation to change the public schema’s scope', function (): void {
    $current = Gql::getPublicSchema()->scope;
    Session::forget('auth.password_confirmed_at');

    // Saving the same scope, or no scope at all, doesn't need it
    postJson(action([GqlSettingsController::class, 'store']), ['publicSchemaScope' => $current, 'publicSchemaEnabled' => true])->assertOk();

    postJson(action([GqlSettingsController::class, 'store']), [
        'publicSchemaScope' => [...$current, 'directive:transform'],
    ])->assertStatus(423);

    expect(Gql::getSchemaById(Gql::getPublicSchema()->id)->scope)->toBe($current);
});

it('returns validation errors for an invalid endpoint without saving anything', function (): void {
    postJson(action([GqlSettingsController::class, 'store']), [
        'enabled' => true,
        'route' => 'graphql',
    ])->assertUnprocessable()->assertJsonValidationErrors(['route']);

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_GRAPHQL.'.route'))->toBe('/graphql');
});
