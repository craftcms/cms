<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Interfaces\Elements\Entry as EntryInterface;
use CraftCms\Cms\Gql\Queries\Release as ReleaseQuery;
use CraftCms\Cms\Release\Releases;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    app(Gql::class)->flushCaches();
    Cms::config()->gql->enableCaching = false;
    Edition::set(Edition::Pro);
    $this->actor = User::findOne();
    actingAs($this->actor);
});

it('nests the releases component under drafts', function (): void {
    $components = app(Gql::class)->getAllSchemaComponents();
    $elementComponents = array_merge(...array_values($components['queries']));

    expect($elementComponents['elements.drafts:read']['nested'] ?? [])->toHaveKey('elements.releases:read');
});

it('omits the releases component on editions without releases', function (): void {
    Edition::set(Edition::Team);

    $components = app(Gql::class)->getAllSchemaComponents();
    $elementComponents = array_merge(...array_values($components['queries']));

    expect($elementComponents['elements.drafts:read'])->not->toHaveKey('nested');
});

it('lets authenticated requests query releases for control panel users', function (array $permissions, bool $expected): void {
    $user = UserModel::factory()->withPermissions($permissions)->createElement(['admin' => false]);

    expect(in_array('elements.releases:read', app(Gql::class)->getSchemaForUser($user, false)->scope, true))->toBe($expected);
})->with([
    'control panel access' => [['accessCp'], true],
    'no control panel access' => [[], false],
]);

it('requires both the releases and drafts components', function (array $scope, bool $expected): void {
    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => $scope]));

    expect(array_keys(ReleaseQuery::getQueries()))->toBe($expected ? ['releases', 'release'] : [])
        ->and(array_key_exists('release', EntryInterface::getFieldDefinitions()))->toBe($expected);
})->with([
    'releases and drafts' => [['elements.drafts:read', 'elements.releases:read'], true],
    'releases only' => [['elements.releases:read'], false],
    'drafts only' => [['elements.drafts:read'], false],
]);

it('queries releases and the release a draft is attached to', function (): void {
    $releases = app(Releases::class);
    $canonical = EntryModel::factory()->createElement(['title' => 'Live title']);
    $draft = app(Drafts::class)->createDraft($canonical, $this->actor->id);
    expect(Elements::saveElement($draft))->toBeTrue();

    $launch = $releases->create('Launch', null, $this->actor, 'Spring launch');
    $releases->attach($launch, $draft, $this->actor);
    $releases->create('Other', null, $this->actor);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
          releases { name }
          release(uid: "{$launch->uid}") { id name description status }
          missing: release(status: "published") { id }
          entries(releaseId: {$launch->id}) { release { id name } }
        }
        GQL)
        ->assertOk()
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.releases', [['name' => 'Launch'], ['name' => 'Other']])
        ->assertJsonPath('data.release', [
            'id' => $launch->id,
            'name' => 'Launch',
            'description' => 'Spring launch',
            'status' => 'draft',
        ])
        ->assertJsonPath('data.missing', null)
        ->assertJsonPath('data.entries', [['release' => ['id' => $launch->id, 'name' => 'Launch']]]);
});

it('invalidates cached results that load releases when releases change', function (): void {
    Cms::config()->gql->enableCaching = true;
    $releases = app(Releases::class);
    $canonical = EntryModel::factory()->createElement(['title' => 'Live title']);
    $draft = app(Drafts::class)->createDraft($canonical, $this->actor->id);
    $draft->setAuthorIds([$this->actor->id]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $launch = $releases->create('Launch', null, $this->actor);
    $other = $releases->create('Other', null, $this->actor);

    $gql = app(Gql::class);
    $schema = GqlHelper::createFullAccessSchema();
    // Separate queries, so each is cached with only its own tags
    $query = fn () => [
        'releases' => $gql->executeQuery($schema, '{ releases { name status } }')['data']['releases'],
        'entries' => $gql->executeQuery($schema, '{ entries(drafts: true) { release { name } } }')['data']['entries'],
    ];
    $expectResult = fn (array $releases, ?string $draftRelease) => expect($query())->toBe([
        'releases' => array_map(fn ($release) => ['name' => $release[0], 'status' => $release[1]], $releases),
        'entries' => [['release' => $draftRelease ? ['name' => $draftRelease] : null]],
    ]);

    $expectResult([['Launch', 'draft'], ['Other', 'draft']], null);

    $releases->attach($launch, $draft, $this->actor);
    $expectResult([['Launch', 'draft'], ['Other', 'draft']], 'Launch');

    $releases->update($launch, 'Spring launch', null, $this->actor);
    $expectResult([['Spring launch', 'draft'], ['Other', 'draft']], 'Spring launch');

    $releases->delete($other, $this->actor);
    $expectResult([['Spring launch', 'draft']], 'Spring launch');

    $launch = $releases->schedule($launch, now()->addHour(), $this->actor);
    $expectResult([['Spring launch', 'scheduled']], 'Spring launch');

    $launch = $releases->unschedule($launch, $this->actor);
    $expectResult([['Spring launch', 'draft']], 'Spring launch');

    $releases->detach($launch, $draft, $this->actor);
    $expectResult([['Spring launch', 'draft']], null);

    $releases->attach($launch, $draft, $this->actor);
    $expectResult([['Spring launch', 'draft']], 'Spring launch');

    $releases->publish($launch, $this->actor);
    expect($query()['releases'])->toBe([['name' => 'Spring launch', 'status' => 'published']]);
});

it('invalidates cached element queries narrowed by release when drafts are attached', function (): void {
    Cms::config()->gql->enableCaching = true;
    $releases = app(Releases::class);
    $canonical = EntryModel::factory()->createElement(['title' => 'Live title']);
    $draft = app(Drafts::class)->createDraft($canonical, $this->actor->id);
    $draft->setAuthorIds([$this->actor->id]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $launch = $releases->create('Launch', null, $this->actor);

    $gql = app(Gql::class);
    $schema = GqlHelper::createFullAccessSchema();
    $query = fn () => [
        'entries' => $gql->executeQuery($schema, "{ entries(releaseId: {$launch->id}) { id } }")['data']['entries'],
        'entryCount' => $gql->executeQuery($schema, "{ entryCount(releaseId: {$launch->id}) }")['data']['entryCount'],
    ];

    expect($query())->toBe(['entries' => [], 'entryCount' => 0]);

    $releases->attach($launch, $draft, $this->actor);

    expect($query())->toBe(['entries' => [['id' => (string) $draft->id]], 'entryCount' => 1]);
});

it('keeps cached release results when elements outside releases are deleted', function (): void {
    Cms::config()->gql->enableCaching = true;
    $launch = app(Releases::class)->create('Launch', null, $this->actor);
    $entry = EntryModel::factory()->createElement();

    $gql = app(Gql::class);
    $schema = GqlHelper::createFullAccessSchema();
    $query = fn () => $gql->executeQuery($schema, '{ releases { name } }')['data']['releases'];

    expect($query())->toBe([['name' => 'Launch']]);

    // Rename the release without invalidating caches, so only a cached result keeps the old name
    DB::table(Table::RELEASES)->where('id', $launch->id)->update(['name' => 'Renamed']);
    expect(Elements::deleteElement($entry))->toBeTrue()
        ->and($query())->toBe([['name' => 'Launch']]);
});

it('invalidates cached release results when hard-deleting an element removes its drafts from releases', function (): void {
    Cms::config()->gql->enableCaching = true;
    $releases = app(Releases::class);
    $canonical = EntryModel::factory()->createElement(['title' => 'Live title']);
    $draft = app(Drafts::class)->createDraft($canonical, $this->actor->id);
    $draft->setAuthorIds([$this->actor->id]);
    expect(Elements::saveElement($draft))->toBeTrue();
    $launch = $releases->create('Launch', null, $this->actor);
    $releases->attach($launch, $draft, $this->actor);

    $gql = app(Gql::class);
    $schema = GqlHelper::createFullAccessSchema();
    $query = fn () => $gql->executeQuery($schema, "{ entryCount(id: {$draft->id}, releaseId: {$launch->id}) }")['data']['entryCount'];

    expect($query())->toBe(1);

    expect(Elements::deleteElement($canonical, hardDelete: true))->toBeTrue()
        ->and($query())->toBe(0);
});

it('queries whether a volume’s assets have URLs', function (): void {
    $asset = Asset::factory()->createElement();
    gqlActivateFullAccessSchema();

    graphQL("{ asset(id: {$asset->id}) { volume { hasUrls } } }")
        ->assertOk()
        ->assertJsonPath('data.asset.volume.hasUrls', $asset->volume->hasUrls);
});
