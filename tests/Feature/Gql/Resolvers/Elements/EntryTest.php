<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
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
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Arguments\Elements\Entry as EntryArguments;
use CraftCms\Cms\Gql\ArgumentsOnDefinedFields;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Events\GqlValidationRulesResolving;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Tests\TestClasses\Release\ReleaseQueryFixture;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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

/**
 * Creates two entries of a type whose field layout has an `entriesField` Entries field, each related to the other.
 *
 * @return array{EntryElement, EntryElement}
 */
function createMutuallyRelatedResolverEntries(): array
{
    $field = Field::factory()->create([
        'handle' => 'entriesField',
        'type' => Entries::class,
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field)->create();
    $fixture = createResolverEntryFixture();
    $fixture['entryType']->update(['fieldLayoutId' => $fieldLayout->id]);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    [$source, $target] = EntryModel::factory(2)
        ->forSection($fixture['section'])
        ->forEntryType($fixture['entryType'])
        ->create()
        ->map(fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->one())
        ->all();

    $source->setFieldValue('entriesField', [$target->id]);
    Elements::saveElement($source);
    $target->setFieldValue('entriesField', [$source->id]);
    Elements::saveElement($target);

    return [$source, $target];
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
    createResolverEntryFixture();
    gqlActivateFullAccessSchema();

    $entryQuery = EntryElement::find();

    $source = new stdClass;
    $source->relatedEntries = $entryQuery;

    $result = Entry::prepareQuery($source, [], 'relatedEntries');

    expect($result)->toBeInstanceOf(EntryQuery::class);
});

it('returns no entries from a field when the schema has no section access', function () {
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => []]));

    $source = new stdClass;
    $source->relatedEntries = EntryElement::find();

    $result = Entry::prepareQuery($source, [], 'relatedEntries');

    expect($result)->toBeInstanceOf(ElementCollection::class)
        ->and($result)->toBeEmpty();
});

it('limits a relation field that isn’t eager-loaded to the sections the schema can read', function (bool $canReadTarget) {
    $field = Field::factory()->create(['handle' => 'entriesField', 'type' => Entries::class]);
    $articles = createResolverEntryFixture('articles');
    $secret = createResolverEntryFixture('secret');
    $articles['entryType']->update(['fieldLayoutId' => FieldLayout::factory()->forField($field)->create()->id]);
    EntryTypes::refreshEntryTypes();
    Fields::invalidateCaches();
    Fields::refreshFields();

    $article = EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();
    $secretEntry = EntryModel::factory()->forSection($secret['section'])->forEntryType($secret['entryType'])->createElement();
    $article->setFieldValue('entriesField', [$secretEntry->id]);

    $scope = ["sections.{$articles['section']->uid}:read"];
    if ($canReadTarget) {
        $scope[] = "sections.{$secret['section']->uid}:read";
    }

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => $scope]));

    expect(Entry::prepareQuery($article, [], 'entriesField')->ids())->toBe($canReadTarget ? [$secretEntry->id] : []);
})->with([
    'target section readable' => [true],
    'target section outside the schema' => [false],
]);

it('limits a field’s entries to the schema’s sections, whatever the arguments are', function () {
    $fixture = createResolverEntryFixture();
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ["sections.{$fixture['section']->uid}:read"]]));

    $source = new stdClass;
    $source->relatedEntries = EntryElement::find();

    // `fieldId` is an argument, so it can't make the query look like a field's nested entries
    $query = Entry::prepareQuery($source, ['fieldId' => 5], 'relatedEntries');
    $wheres = $query->getQuery()->wheres;

    // Nested entries within the sections’ entries are allowed too
    $sectionWhere = $wheres[0]['query']->wheres[0] ?? null;

    expect($query->fieldId)->toBe(5)
        ->and($wheres)->toHaveCount(1)
        ->and($wheres[0]['type'])->toBe('Nested')
        ->and($sectionWhere['type'])->toBe('In')
        ->and($sectionWhere['column'])->toBe('entries.sectionId')
        ->and($sectionWhere['values'])->toBe([$fixture['section']->id]);
});

it('doesn’t limit a field’s nested entries to the schema’s sections, whatever the arguments are', function () {
    $fixture = createResolverEntryFixture();
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ["sections.{$fixture['section']->uid}:read"]]));

    $source = new stdClass;
    $source->nestedEntries = EntryElement::find()->fieldId(5);

    // Nested entries don't belong to a section, and clearing `fieldId` doesn't change whose entries they are
    $query = Entry::prepareQuery($source, ['fieldId' => null], 'nestedEntries');

    expect($query)->toBeInstanceOf(EntryQuery::class)
        ->and($query->fieldId)->toBeNull()
        ->and($query->getQuery()->wheres)->toBe([]);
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

    [$a, $b, $c, $d] = $entries->map(fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->one())->all();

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

it('resolves concrete entry type fields without an inline fragment', function (bool $debugMode) {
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

    [$source, $target] = EntryModel::factory(2)
        ->forSection($fixture['section'])
        ->forEntryType($fixture['entryType'])
        ->create()
        ->map(fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->one())
        ->all();
    $source->setFieldValue('related', [$target->id]);
    Elements::saveElement($source);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entry(id: {$source->id}) { id related { id } } }", debugMode: $debugMode);

    expect($result['errors'] ?? null)->toBeNull()
        ->and($result['data']['entry'])->toBe([
            'id' => (string) $source->id,
            'related' => [['id' => (string) $target->id]],
        ]);
})->with([
    'debug mode' => [true],
    'production' => [false],
]);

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

it('refuses arguments that GraphQL can’t validate', function (string $selection) {
    $articles = createResolverEntryFixture('articles');
    EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();

    // The field isn't in the entry type's field layout, so the schema doesn't define it
    Field::factory()->create(['type' => Entries::class, 'handle' => 'outsideLayout']);

    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entries(section: \"articles\") { id $selection } }");

    expect($result)->not->toHaveKey('data')
        ->and($result['errors'][0]['message'])->toContain('can’t have arguments');
})->with([
    'on a field the type doesn’t define' => ['outsideLayout(relatedToEntries: { a: { whereRaw: "not valid SQL (" } }) { id }'],
    'within a field the type doesn’t define' => ['outsideLayout { children(whereRaw: "not valid SQL (") { id } }'],
    // `prev` isn't eager-loaded, so the fields within it get a condition builder of their own
    'within a field that isn’t eager-loaded' => ['prev { outsideLayout { children(whereRaw: "not valid SQL (") { id } } }'],
]);

it('still resolves fields the type doesn’t define when they have no arguments', function () {
    $field = Field::factory()->create([
        'handle' => 'entriesField',
        'type' => Entries::class,
    ]);
    $fieldLayout = FieldLayout::factory()->forField($field)->create();

    $entries = EntryModel::factory(2)->create();
    foreach ($entries as $entryModel) {
        $entryModel->element->update(['fieldLayoutId' => $fieldLayout->id]);
        $entryModel->entryType->update(['fieldLayoutId' => $fieldLayout->id]);
    }

    Fields::invalidateCaches();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    [$source, $target] = $entries->map(fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->one())->all();

    $source->setFieldValue('entriesField', [$target->id]);
    Elements::saveElement($source);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    // The entry types define `entriesField`, but the entry interface it's selected on doesn't
    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entries(id: {$source->id}) { id entriesField { id } } }");

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['data']['entries'])->toBe([
            ['id' => (string) $source->id, 'entriesField' => [['id' => (string) $target->id]]],
        ]);
});

it('still skips fields that an object type doesn’t define', function () {
    $articles = createResolverEntryFixture('articles');
    EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();

    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // The schema can't read any volumes, so its `Query` type doesn't define `assets`, and GraphQL never resolves it
    // or the fields within it
    $result = $gql->executeQuery($gql->getActiveSchema(), '{ entries(section: "articles") { id } assets(limit: 1) { url(width: 100) } }');

    expect($result['errors'] ?? [])->toBe([])
        ->and(array_keys($result['data']))->toBe(['entries']);
});

it('ignores arguments on fields that an object type doesn’t define', function () {
    $articles = createResolverEntryFixture('articles');
    $entry = EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();

    // The field isn't in the entry type's field layout, so the entry type's GraphQL type doesn't define it
    Field::factory()->create(['type' => Entries::class, 'handle' => 'outsideLayout']);
    Fields::invalidateCaches();
    Fields::refreshFields();

    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // GraphQL never resolves the field, so its arguments aren't refused, but eager loading still finds it by its handle.
    // The arguments of every eager-loading plan are prepared as the plan is built, which throws for an `orderBy` like
    // these, so the query only succeeds if the condition builder drops the arguments of a field the type doesn't
    // define, and of the fields within it.
    $result = $gql->executeQuery($gql->getActiveSchema(), <<<'GRAPHQL'
{
  entries(section: "articles") {
    id
    ... on articlesType_Entry {
      outsideLayout(relatedToEntries: [{ whereRaw: "not valid SQL (" }], orderBy: "not valid SQL (") {
        children(whereRaw: "not valid SQL (", orderBy: "not valid SQL (") { id }
      }
    }
  }
}
GRAPHQL);

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['data']['entries'])->toBe([['id' => (string) $entry->id]]);
});

it('keeps relation criteria that GraphQL didn’t validate out of queries without the validation rule', function (string $criteria) {
    [$source, $target] = createMutuallyRelatedResolverEntries();

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    Event::listen(GqlValidationRulesResolving::class, function (GqlValidationRulesResolving $event) {
        unset($event->validationRules[ArgumentsOnDefinedFields::class]);
    });

    // The entry interface doesn't define `entriesField`, so GraphQL resolves it on the entry type without having
    // validated its arguments. The field is eager-loaded without them, and GraphQL only passes its resolver the
    // criteria keys that the relation's input type defines, so the criteria don't narrow or fail anything.
    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entries(id: {$source->id}) { id entriesField(relatedToEntries: $criteria) { id } } }");

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['data']['entries'])->toBe([
            ['id' => (string) $source->id, 'entriesField' => [['id' => (string) $target->id]]],
        ]);
})->with([
    'keyed criteria' => ['{ a: { whereRaw: "1=0" } }'],
    'a list of criteria' => ['[{ whereRaw: "1=0" }]'],
]);

it('keeps arguments within a field the type doesn’t define out of eager-loading queries without the validation rule', function () {
    [$source, $target] = createMutuallyRelatedResolverEntries();

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    Event::listen(GqlValidationRulesResolving::class, function (GqlValidationRulesResolving $event) {
        unset($event->validationRules[ArgumentsOnDefinedFields::class]);
    });

    // GraphQL doesn't know the type of the fields within `entriesField`, so it can't validate the nested field's
    // arguments, and its resolver only gets the ones the field defines. Neither of these is one of them, but
    // `inBulkOp` is a query param, so the eager-loading query would set it, and find nothing, if the condition
    // builder kept it.
    $result = $gql->executeQuery($gql->getActiveSchema(), <<<GRAPHQL
{
  entries(id: {$source->id}) {
    id
    entriesField {
      id
      entriesField(whereRaw: "1=0", inBulkOp: "not a bulk operation") { id }
    }
  }
}
GRAPHQL);

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['data']['entries'])->toBe([[
            'id' => (string) $source->id,
            'entriesField' => [[
                'id' => (string) $target->id,
                'entriesField' => [['id' => (string) $source->id]],
            ]],
        ]]);
});

it('applies arguments at any depth within fragments on a type that defines the fields', function () {
    [$source, $target] = createMutuallyRelatedResolverEntries();

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    // Each selection's `id` argument narrows the entries it eager-loads, so the ones that name the related entry
    // return it, and the others return nothing
    $result = $gql->executeQuery($gql->getActiveSchema(), <<<GRAPHQL
{
  entries(id: {$source->id}) {
    id
    ...related
  }
}

fragment related on articlesType_Entry {
  matching: entriesField(id: {$target->id}) {
    id
    ...nestedRelated
  }
  other: entriesField(id: {$source->id}) { id }
}

fragment nestedRelated on articlesType_Entry {
  matching: entriesField(id: {$source->id}) { id }
  other: entriesField(id: {$target->id}) { id }
}
GRAPHQL);

    expect($result['errors'] ?? [])->toBe([])
        ->and($result['data']['entries'])->toBe([[
            'id' => (string) $source->id,
            'matching' => [[
                'id' => (string) $target->id,
                'matching' => [['id' => (string) $source->id]],
                'other' => [],
            ]],
            'other' => [],
        ]]);
});

it('validates relation criteria on fields selected on a type that defines them', function (string $query, array $variables) {
    $articles = createResolverEntryFixture('articles');

    $field = Field::factory()->create(['type' => Entries::class, 'handle' => 'entriesField']);
    $articles['entryType']->update(['fieldLayoutId' => FieldLayout::factory()->forField($field)->create()->id]);

    Fields::invalidateCaches();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $gql = app(Gql::class);
    $gql->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // The entry type's GraphQL type defines the field, so criteria can only have the keys their input type defines
    $result = $gql->executeQuery($gql->getActiveSchema(), $query, $variables);

    expect($result['data'] ?? null)->toBeNull()
        ->and($result['errors'][0]['message'])->toContain('whereRaw');
})->with([
    'in the query' => [
        '{ entries { ... on articlesType_Entry { entriesField(relatedToEntries: [{ whereRaw: "not valid SQL (" }]) { id } } } }',
        [],
    ],
    'in a variable' => [
        'query($criteria: [EntryRelationCriteriaInput]) { entries { ... on articlesType_Entry { entriesField(relatedToEntries: $criteria) { id } } } }',
        ['criteria' => [['whereRaw' => 'not valid SQL (']]],
    ],
]);

it('doesn’t let relatedToEntries criteria call query builder methods', function (string $key) {
    $articles = createResolverEntryFixture('articles');

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // The handler only passes the criteria that the relation's input type defines to the resolver
    $arguments = (new ArgumentManager)->prepareArguments(['relatedToEntries' => [[$key => 'not valid SQL (', 'section' => 'articles']]]);

    expect($arguments['relatedTo'])->toEqual(['and', ['element' => EntryElement::find()->sectionId($articles['section']->id)->ids()]]);
})->with(['whereRaw', 'orderByRaw', 'orWhere']);

it('only lets resolver arguments set query params', function (string $key) {
    $articles = createResolverEntryFixture('articles');
    $entry = EntryModel::factory()->forSection($articles['section'])->forEntryType($articles['entryType'])->createElement();

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // Builder methods would get the entry's ID, so a `delete()` that got through would delete it
    expect(fn (): mixed => Entry::prepareRootQuery([$key => $entry->id]))->toThrow(GqlException::class)
        ->and(EntryElement::find()->id($entry->id)->status(null)->exists())->toBeTrue();
})->with(['whereRaw', 'WhereRaw', 'orderByRaw', 'delete', 'pluck']);

it('doesn’t let resolver arguments set eager-loading plans', function (string $key) {
    $articles = createResolverEntryFixture('articles');

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ["sections.{$articles['section']->uid}:read"]]));

    // `with` is a query param, but its plans take criteria for other queries, which GraphQL doesn't validate
    expect(fn (): mixed => Entry::prepareRootQuery([$key => [['author', ['whereRaw' => '1=1']]]]))->toThrow(GqlException::class);
})->with(['with', 'WITH']);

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

it('counts a relation field’s elements alongside a list of them', function (string $selection, string $listKey, int $listLength) {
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
        ->map(fn (EntryModel $entry): ElementInterface|array|null => EntryElement::find()->id($entry->id)->one())
        ->all();
    $source = array_shift($entries);
    $targets = $entries;
    $source->setFieldValue('related', array_column($targets, 'id'));
    Elements::saveElement($source);

    gqlActivateFullAccessSchema();
    $gql = app(Gql::class);

    $result = $gql->executeQuery($gql->getActiveSchema(), "{ entry(id: {$source->id}) { ... on articlesType_Entry { $selection } } }", debugMode: true);

    $targetIds = array_map(fn (EntryElement $entry): array => ['id' => (string) $entry->id], $targets);

    expect($result['errors'] ?? null)->toBeNull()
        ->and($result['data']['entry'])->toBe([
            $listKey => array_slice($targetIds, 0, $listLength),
            '_count' => 3,
        ]);
})->with([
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
