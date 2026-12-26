<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Arguments\Elements\Entry as EntryArguments;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\TestClasses\Release\ReleaseQueryFixture;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

function createResolverEntryFixture(string $sectionHandle = 'articles'): array
{
    $entryType = EntryType::factory()->create([
        'name' => 'Article',
        'handle' => $sectionHandle.'Type',
    ]);

    $section = Section::factory()
        ->withEntryTypes($entryType)
        ->create([
            'name' => ucfirst($sectionHandle),
            'handle' => $sectionHandle,
        ]);

    EntryTypes::refreshEntryTypes();

    return ['section' => $section, 'entryType' => $entryType];
}

beforeEach(function () {
    actingAs(User::findOne());
    app(Gql::class)->flushCaches();
});

it('returns an EntryQuery for top-level resolution with full access schema', function () {
    createResolverEntryFixture();
    gqlActivateFullAccessSchema();

    $query = Entry::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(EntryQuery::class);
});

it('returns empty collection when schema has no section or nested entry field access', function () {
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => [],
    ]));

    $result = Entry::prepareQuery(null, []);

    expect($result)->toBeInstanceOf(ElementCollection::class)
        ->and($result)->toBeEmpty();
});

it('exposes releaseId only to schemas with draft read access', function () {
    $fixture = createResolverEntryFixture('news');
    $gql = app(Gql::class);

    $gql->setActiveSchema(new GqlSchema([
        'scope' => ["sections.{$fixture['section']->uid}:read"],
    ]));

    expect(EntryArguments::getArguments())->not->toHaveKey('releaseId');

    $gql->setActiveSchema(new GqlSchema([
        'scope' => [
            "sections.{$fixture['section']->uid}:read",
            'elements.drafts:read',
        ],
    ]));

    expect(EntryArguments::getArguments())->toHaveKey('releaseId');
});

it('keeps release queries within the schema section scope', function () {
    $allowed = createResolverEntryFixture('allowed');
    $restricted = createResolverEntryFixture('restricted');
    $drafts = app(Drafts::class);
    $userId = User::findOne()->id;

    $allowedDraft = $drafts->createDraft(EntryModel::factory()
        ->forSection($allowed['section'])
        ->forEntryType($allowed['entryType'])
        ->createElement(), $userId);
    $restrictedDraft = $drafts->createDraft(EntryModel::factory()
        ->forSection($restricted['section'])
        ->forEntryType($restricted['entryType'])
        ->createElement(), $userId);

    $release = ReleaseQueryFixture::create([$allowedDraft, $restrictedDraft]);

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => [
            "sections.{$allowed['section']->uid}:read",
            'elements.drafts:read',
        ],
    ]));

    $query = Entry::prepareQuery(null, ['releaseId' => $release->id]);

    expect($query->ids())->toBe([$allowedDraft->id]);
});

it('returns preloaded data when source field is not a query', function () {
    gqlActivateFullAccessSchema();

    $preloaded = collect([
        (object) ['id' => 1, 'title' => 'Test'],
    ]);

    $source = new stdClass;
    $source->entries = $preloaded;

    $result = Entry::prepareQuery($source, [], 'entries');

    expect($result)->toBe($preloaded);
});

it('applies arguments as method calls on the query', function () {
    createResolverEntryFixture();
    gqlActivateFullAccessSchema();

    $query = Entry::prepareQuery(null, [
        'limit' => 10,
    ]);

    expect($query)->toBeInstanceOf(EntryQuery::class);
});

it('ignores null argument values without throwing', function () {
    createResolverEntryFixture();
    gqlActivateFullAccessSchema();

    $query = Entry::prepareQuery(null, [
        'nonExistentMethod' => null,
    ]);

    expect($query)->toBeInstanceOf(EntryQuery::class);
});

it('reads from source field for relational resolution', function () {
    gqlActivateFullAccessSchema();

    $entryQuery = EntryElement::find();

    $source = new stdClass;
    $source->relatedEntries = $entryQuery;

    $result = Entry::prepareQuery($source, [], 'relatedEntries');

    expect($result)->toBeInstanceOf(EntryQuery::class);
});

it('narrows entries to those related to all relatedToAll ids', function () {
    $field = Field::factory()->create([
        'handle' => 'entriesField',
        'type' => Entries::class,
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field)->create();

    $entries = EntryModel::factory(4)->create();
    foreach ($entries as $entryModel) {
        $entryModel->element->update(['fieldLayoutId' => $fieldLayout->id]);
        $entryModel->entryType->update(['fieldLayoutId' => $fieldLayout->id]);
    }

    Fields::invalidateCaches();
    Fields::refreshFields();

    [$a, $b, $c, $d] = $entries->map(fn (EntryModel $entry) => EntryElement::find()->id($entry->id)->one())->all();

    $a->setFieldValue('entriesField', [$b->id, $c->id]);
    Elements::saveElement($a);
    $d->setFieldValue('entriesField', [$b->id]);
    Elements::saveElement($d);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entries(relatedToAll: [{$b->id}, {$c->id}]) { id } }", debugMode: true);

    expect($result['errors'] ?? null)->toBeNull()
        ->and(array_column($result['data']['entries'], 'id'))->toBe([(string) $a->id]);
});

it('only matches relatedToEntries criteria against entries the schema can read', function (bool $canReadTarget, bool $expectMatch) {
    $articles = createResolverEntryFixture('articles');
    $secret = createResolverEntryFixture('secret');
    $field = Field::factory()->create(['type' => Entries::class]);

    $article = EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();
    $secretEntry = EntryModel::factory()->forSection($secret['section'])->forEntryType($secret['entryType'])->createElement();

    DB::table(Table::RELATIONS)->insert([
        'fieldId' => $field->id,
        'sourceId' => $article->id,
        'targetId' => $secretEntry->id,
        'sortOrder' => 1,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => fake()->uuid(),
    ]);

    $scope = ["sections.{$articles['section']->uid}:read"];
    if ($canReadTarget) {
        $scope[] = "sections.{$secret['section']->uid}:read";
    }

    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => $scope]));

    $result = $gql->executeQuery($gql->getActiveSchema(), '{ entries(section: "articles", relatedToEntries: [{ section: "secret" }]) { id } }', debugMode: true);

    expect($result['errors'] ?? null)->toBeNull()
        ->and(array_column($result['data']['entries'], 'id'))->toBe($expectMatch ? [(string) $article->id] : []);
})->with([
    'target section readable' => [true, true],
    'target section outside the schema' => [false, false],
]);

it('resolves the deprecated sourceId and sourceUid fields to the canonical entry', function () {
    $fixture = createResolverEntryFixture();
    $canonical = EntryModel::factory()
        ->forSection($fixture['section'])
        ->forEntryType($fixture['entryType'])
        ->createElement();
    $draft = app(Drafts::class)->createDraft($canonical, User::findOne()->id);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entry(draftId: {$draft->draftId}) { id sourceId sourceUid } }", debugMode: true);

    expect($result['errors'] ?? null)->toBeNull()
        ->and($result['data']['entry'])->toBe([
            'id' => (string) $draft->id,
            'sourceId' => $canonical->id,
            'sourceUid' => $canonical->uid,
        ]);
});

it('counts a relation field’s elements alongside a list of them', function (string $selection, string $listKey, int $listLength, bool $mutation = false, int $count = 3) {
    $field = Field::factory()->create([
        'handle' => 'related',
        'type' => Entries::class,
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field)->create();
    $fixture = createResolverEntryFixture();
    $fixture['entryType']->update(['fieldLayoutId' => $fieldLayout->id]);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entries = EntryModel::factory(4)
        ->forSection($fixture['section'])
        ->forEntryType($fixture['entryType'])
        ->create()
        ->map(fn (EntryModel $entry) => EntryElement::find()->id($entry->id)->one())
        ->all();
    $source = array_shift($entries);
    $targets = $entries;
    $source->setFieldValue('related', array_column($targets, 'id'));
    Elements::saveElement($source);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    if ($mutation) {
        foreach ($targets as $target) {
            $target->title = 'Target';
            app(Search::class)->indexElementAttributes($target);
        }
        Cms::config()->gql->maxResults = 2;
        $variables = str_contains($selection, '$right') ? '$limit: Int, $right: Boolean' : '$limit: Int';
        $query = "mutation ($variables) { entry: save_articles_articlesType_Entry(id: {$source->id}, title: \"Updated\") { $selection } }";
    } else {
        $query = "{ entry(id: {$source->id}) { ... on articlesType_Entry { $selection } } }";
    }
    $result = $gql->executeQuery($gql->getActiveSchema(), $query, debugMode: true);

    $targetIds = array_map(fn (EntryElement $entry) => ['id' => (string) $entry->id], $targets);
    if ($listKey === 'descending') {
        $targetIds = array_reverse($targetIds);
    }

    expect($result['errors'] ?? null)->toBeNull($result['errors'][0]['debugMessage'] ?? $result['errors'][0]['message'] ?? '')
        ->and($result['data']['entry'])->toBe([
            $listKey => array_slice($targetIds, 0, $listLength),
            '_count' => $count,
        ]);
})->with([
    'mutation with an omitted limit and a configured maximum' => ['related(limit: $limit) { id } _count(field: "related")', 'related', 2, true],
    'mutation with an explicit zero limit' => ['related(limit: 0, offset: $limit) { id } _count(field: "related")', 'related', 0, true],
    'mutation with a negative limit' => ['related(limit: -1, offset: $limit) { id } _count(field: "related")', 'related', 0, true],
    'mutation with a random tie breaker' => ['descending: related(orderBy: "id desc, random()", limit: $limit) { id } _count(field: "related")', 'descending', 2, true],
    'mutation with a prefixed count' => ['related(limit: $limit, id: 999999) { id } _count(field: "articlesType:related")', 'related', 0, true, 0],
    'mutation with a typeless fragment' => ['... @include(if: true) { related(limit: $limit) { id } } _count(field: "related")', 'related', 2, true],
    'mutation with search options' => ['related(limit: $limit, search: "arge", searchTermOptions: {subLeft: true, subRight: $right}) { id } _count(field: "related")', 'related', 2, true],
    'list with a limit of 0' => ['related(limit: 0) { id } _count(field: "related")', 'related', 3],
    'limited list' => ['related(limit: 2) { id } _count(field: "related")', 'related', 2],
    'aliased list' => ['items: related { id } _count(field: "related")', 'items', 3],
    'aliased limited list' => ['items: related(limit: 1) { id } _count(field: "related")', 'items', 1],
]);

it('only counts the related elements the schema allows', function (string $entryTypeHandle, string $countedHandle) {
    $field = Field::factory()->create([
        'handle' => 'related',
        'type' => Entries::class,
    ]);
    $article = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $field->uid])]))
        ->create(['handle' => 'article']);
    $renamed = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'relatedItems'])]))
        ->create(['handle' => 'renamed']);
    $news = Section::factory()->withEntryTypes($article, $renamed)->create(['handle' => 'news']);
    $secret = Section::factory()->withEntryTypes($article)->create(['handle' => 'secret']);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $entryType = $entryTypeHandle === 'article' ? $article : $renamed;
    $source = EntryModel::factory()->forSection($news)->forEntryType($entryType)->createElement();
    $allowedTarget = EntryModel::factory()->forSection($news)->forEntryType($article)->createElement();
    $excludedTarget = EntryModel::factory()->forSection($secret)->forEntryType($article)->createElement();
    $source->setFieldValue($entryTypeHandle === 'article' ? 'related' : 'relatedItems', [$allowedTarget->id, $excludedTarget->id]);
    expect(Elements::saveElement($source))->toBeTrue();

    $schema = new GqlSchema([
        'name' => 'News only',
        'scope' => ["sections.$news->uid:read", 'sites.'.Sites::getPrimarySite()->uid.':read'],
    ]);

    $result = app(Gql::class)->executeQuery($schema, "{ entry(id: $source->id) { _count(field: \"$countedHandle\") } }", debugMode: true);

    expect($result['errors'] ?? null)->toBeNull()
        ->and($result['data']['entry'])->toBe(['_count' => 1]);
})->with([
    'field handle' => ['article', 'related'],
    'layout handle' => ['renamed', 'relatedItems'],
    'provider-prefixed handle' => ['article', 'article:related'],
]);
