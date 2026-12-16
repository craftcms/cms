<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume as VolumeModel;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentInterface;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\ElementQueryConditionBuilder;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup as UserGroupModel;
use CraftCms\Cms\User\Users as UsersService;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use GraphQL\Type\Schema;

beforeEach(function () {
    app(Gql::class)->flushCaches();
    Cms::config()->gql->enableCaching = false;
});

afterEach(function () {
    app(Gql::class)->setActiveSchema();
});

it('scopes eager-loading plans to the sites allowed by the active schema', function () {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    $primarySite = Sites::getPrimarySite();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["sites.{$primarySite->uid}:read"],
    ]));

    $document = Parser::parse(<<<'GRAPHQL'
query {
  entries {
    children {
      id
    }
  }
}
GRAPHQL);
    $operation = $document->definitions[0];
    $fieldNode = $operation->selectionSet->selections[0];
    $returnType = new ObjectType(['name' => 'EntryInterface', 'fields' => []]);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$fieldNode]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        new Schema([]),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);
    $conditions = $builder->extractQueryConditions();

    expect($conditions['with'][0]->siteIds)->toBe([$primarySite->id]);
});

it('scopes eager-loading plans to no sites when the schema has no site scope', function () {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => []]));

    $document = Parser::parse(<<<'GRAPHQL'
query {
  entries {
    children {
      id
    }
  }
}
GRAPHQL);
    $operation = $document->definitions[0];
    $fieldNode = $operation->selectionSet->selections[0];
    $returnType = new ObjectType(['name' => 'EntryInterface', 'fields' => []]);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$fieldNode]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        new Schema([]),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);
    $conditions = $builder->extractQueryConditions();

    expect($conditions['with'][0]->siteIds)->toBe([]);
});

/**
 * @param  array<string, array<string, FieldInterface>>  $layoutFieldsByEntryType
 * @param  array<string, list<string>>  $generatedFieldsByEntryType
 * @param  list<string>  $scope  The active schema’s scope
 * @return list<EagerLoadPlan>
 */
function eagerLoadPlansForMatrixQuery(
    string $query,
    array $layoutFieldsByEntryType,
    array $generatedFieldsByEntryType = [],
    array $fields = [],
    array $scope = ['elements.drafts:read', 'elements.revisions:read', 'usergroups.everyone:read'],
): array {
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => $scope]));

    $blocks = new class(['handle' => 'blocks', 'context' => 'global']) extends Matrix
    {
        public Closure $fragmentEntityResolver;

        public function getEagerLoadingGqlConditions(): array
        {
            return [];
        }

        public function getGqlFragmentEntityByName(string $fragmentName): GqlInlineFragmentInterface
        {
            return ($this->fragmentEntityResolver)($fragmentName);
        }
    };
    $entryTypes = [];
    foreach ($layoutFieldsByEntryType as $handle => $layoutFields) {
        $fieldLayout = Mockery::mock(FieldLayout::class);
        $fieldLayout->shouldReceive('getFieldByHandle')->andReturnUsing(fn (string $fieldHandle) => $layoutFields[$fieldHandle] ?? null);
        $fieldLayout->shouldReceive('getGeneratedFields')->andReturn(array_map(
            fn (string $generatedHandle) => ['uid' => Str::uuid()->toString(), 'handle' => $generatedHandle, 'template' => ''],
            $generatedFieldsByEntryType[$handle] ?? [],
        ));

        $entryType = new EntryType(['handle' => $handle]);
        $entryType->setFieldLayout($fieldLayout);
        $fieldLayout->provider = $entryType;
        $entryTypes[$handle] = $entryType;
    }

    $blocks->fragmentEntityResolver = fn (string $fragmentName): EntryType => $entryTypes[Str::chopEnd($fragmentName, '_Entry')]
        ?? throw new InvalidArgumentException("Invalid fragment name: $fragmentName");

    // Root-level entry type fragments are resolved through all entry types
    EntryTypes::partialMock()->shouldReceive('getAllEntryTypes')->andReturn(collect(array_values($entryTypes)));

    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([...$fields, $blocks]));
    // Until an entry type loads its field layout, the layout has no provider, so handles are resolved through the entry
    // types' field layouts, as the eager-loader resolves them
    Fields::shouldReceive('getAllLayouts')->andReturn(collect());
    // Other element types' field layouts, such as addresses'
    Fields::shouldReceive('getLayoutsByType')->andReturn(collect());

    $document = Parser::parse($query);
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entry', 'type' => new ObjectType(['name' => 'EntryInterface', 'fields' => []])]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entry'],
        new Schema([]),
        collect($document->definitions)
            ->whereInstanceOf(FragmentDefinitionNode::class)
            ->keyBy(fn (FragmentDefinitionNode $fragment) => $fragment->name->value)
            ->all(),
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    return $builder->extractQueryConditions()['with'];
}

/**
 * @param  list<EagerLoadPlan>  $plans
 * @return list<array{handle: string|null, alias: string|null, criteria: array<string, mixed>, nested: list<mixed>, count?: true}>
 */
function summarizeEagerLoadPlans(array $plans): array
{
    return array_map(fn (EagerLoadPlan $plan) => [
        'handle' => $plan->handle,
        'alias' => $plan->alias,
        'criteria' => $plan->criteria,
        'nested' => summarizeEagerLoadPlans($plan->nested),
        ...($plan->count ? ['count' => true] : []),
    ], $plans);
}

function draftsNamedEntriesField(int $id, string $handle): Entries
{
    return new class(['id' => $id, 'handle' => $handle, 'context' => 'global']) extends Entries
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['sectionId' => [5]];
        }
    };
}

it('eager-loads the drafts and revisions of nested entries without an entry type prefix', function (string $fragment) {
    $plans = eagerLoadPlansForMatrixQuery(
        "{ entry { blocks { ... on $fragment { drafts { id } revisions { id } } } } }",
        ['block' => []],
    );

    expect(summarizeEagerLoadPlans($plans))->toBe([[
        'handle' => 'blocks',
        'alias' => 'blocks',
        'criteria' => [],
        'nested' => [
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => []],
            ['handle' => 'revisions', 'alias' => 'revisions', 'criteria' => [], 'nested' => []],
        ],
    ]]);
})->with([
    'interface fragment' => 'EntryInterface',
    'entry type fragment' => 'block_Entry',
]);

it('resolves fields in entry type fragments by their layout handles, apart from element attributes', function (string $query, array $expectedPlans) {
    $draftsField = draftsNamedEntriesField(101, 'drafts');
    $relatedField = draftsNamedEntriesField(102, 'related');
    $overriddenField = clone $relatedField;
    $overriddenField->handle = 'drafts';
    $renamedField = clone $relatedField;
    $renamedField->handle = 'relatedItems';

    $plans = eagerLoadPlansForMatrixQuery($query, [
        'custom' => ['drafts' => $draftsField],
        'override' => ['drafts' => $overriddenField],
        'rename' => ['relatedItems' => $renamedField],
        'collision' => ['blocks' => new PlainText(['id' => 103, 'handle' => 'blocks', 'context' => 'global'])],
        'link' => ['website' => new Link(['id' => 104, 'handle' => 'website', 'context' => 'global'])],
        'plain' => [],
        'generated' => [],
    ], ['generated' => ['drafts']], [$draftsField, $relatedField]);

    expect(summarizeEagerLoadPlans($plans))->toBe($expectedPlans);
})->with([
    'aliased custom field' => [
        '{ entry { blocks { ... on custom_Entry { first: drafts(id: 1) { id } second: drafts(id: 2) { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'custom:drafts', 'alias' => 'first', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'custom:drafts', 'alias' => 'second', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'nested' => []],
        ]]],
    ],
    'aliased custom field in a nested interface fragment' => [
        '{ entry { blocks { ... on custom_Entry { ... on EntryInterface { first: drafts(id: 1) { id } second: drafts(id: 2) { id } } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'custom:drafts', 'alias' => 'first', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'custom:drafts', 'alias' => 'second', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'nested' => []],
        ]]],
    ],
    'drafts attribute in an interface fragment beside a custom field elsewhere' => [
        '{ entry { blocks { ... on EntryInterface { drafts { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => []],
        ]]],
    ],
    'field with an overridden handle' => [
        '{ entry { blocks { ... on override_Entry { drafts { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'override:drafts', 'alias' => 'override:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => []],
        ]]],
    ],
    'field with an overridden handle in a root fragment' => [
        '{ entry { ... on override_Entry { drafts { id } } } }',
        [['handle' => 'override:drafts', 'alias' => 'override:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => []]],
    ],
    'field with a layout handle that differs from its global handle in a root fragment' => [
        '{ entry { ... on rename_Entry { relatedItems { id } } } }',
        [['handle' => 'rename:relatedItems', 'alias' => 'rename:relatedItems', 'criteria' => ['sectionId' => [5]], 'nested' => []]],
    ],
    'field in a named fragment nested in a root fragment on the same type' => [
        '{ entry { ... on rename_Entry { ...RenameFields } } } fragment RenameFields on rename_Entry { relatedItems { id } }',
        [['handle' => 'rename:relatedItems', 'alias' => 'rename:relatedItems', 'criteria' => ['sectionId' => [5]], 'nested' => []]],
    ],
    'field with a layout handle that matches another field’s global handle in a root fragment' => [
        '{ entry { ... on collision_Entry { blocks } } }',
        [],
    ],
    'Link field in a root fragment' => [
        '{ entry { ... on link_Entry { website { url } } } }',
        [],
    ],
    'Link field in a Matrix fragment' => [
        '{ entry { blocks { ... on link_Entry { website { url } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => []]],
    ],
    'count of a field selected in a root fragment' => [
        '{ entry { _count(field: "drafts") ... on custom_Entry { drafts { id } } } }',
        [['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true]],
    ],
    'count of a built-in handle in a root fragment' => [
        '{ entry { ... on plain_Entry { _count(field: "authors") } } }',
        [['handle' => 'authors', 'alias' => 'authors', 'criteria' => [], 'nested' => [], 'count' => true]],
    ],
    'count of a built-in handle in a Matrix fragment' => [
        '{ entry { blocks { ... on plain_Entry { _count(field: "owner") } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'owner', 'alias' => 'owner', 'criteria' => [], 'nested' => [], 'count' => true],
        ]]],
    ],
    'aliased drafts attribute beside a custom field elsewhere' => [
        '{ entry { revisions: drafts { id } } }',
        [['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['sectionId' => [5]], 'nested' => []]],
    ],
    'generated field' => [
        '{ entry { blocks { ... on generated_Entry { drafts } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => []]],
    ],
    'drafts attribute beside a custom field elsewhere' => [
        '{ entry { blocks { ... on plain_Entry { drafts { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => []],
        ]]],
    ],
]);

it('doesn’t eager-load or count special nodes the schema doesn’t define', function () {
    // The schema can't query users, drafts, or revisions
    $plans = eagerLoadPlansForMatrixQuery(
        '{ entry {
            _count(field: "author") authorsCount: _count(field: "authors") author(email: "x*", admin: true) { id }
            draftsCount: _count(field: "drafts") drafts(title: "x*") { id draftCreator(email: "x*") { id } }
            revisions(title: "x*") { id revisionCreator(email: "x*") { id } } currentRevision(title: "x*") { id }
            childrenCount: _count(field: "children") children(title: "x*") { id }
        } }',
        [],
        scope: [],
    );

    // Special nodes that every schema defines are still eager-loaded and counted
    expect(summarizeEagerLoadPlans($plans))->toBe([
        ['handle' => 'children', 'alias' => 'children', 'criteria' => ['title' => 'x*'], 'nested' => [], 'count' => true],
    ]);
});

it('doesn’t let a custom field named like a special node bypass the schema', function (string $query, array $expectedPlans) {
    $draftsField = draftsNamedEntriesField(101, 'drafts');

    // The schema can't query drafts
    $plans = eagerLoadPlansForMatrixQuery($query, [
        'custom' => ['drafts' => $draftsField],
        'plain' => [],
    ], fields: [$draftsField], scope: ['usergroups.everyone:read']);

    expect(summarizeEagerLoadPlans($plans))->toBe($expectedPlans);
})->with([
    'drafts attribute' => [
        '{ entry { _count(field: "drafts") drafts(title: "x*") { id } } }',
        [],
    ],
    'drafts attribute in a Matrix fragment' => [
        '{ entry { blocks { ... on plain_Entry { _count(field: "drafts") drafts(title: "x*") { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => []]],
    ],
    'custom field in a Matrix fragment' => [
        '{ entry { blocks { ... on custom_Entry { _count(field: "drafts") drafts(id: 1) { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
]);

it('doesn’t eager-load or count user photos for schemas that can’t query the photo volume', function () {
    $people = new class(['id' => 104, 'handle' => 'people', 'context' => 'global']) extends Users
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return [];
        }
    };

    $plans = eagerLoadPlansForMatrixQuery(
        '{ entry { people { _count(field: "photo") photo(filename: "x*") { id } } } }',
        [],
        fields: [$people],
        scope: ['usergroups.everyone:read'],
    );

    expect(summarizeEagerLoadPlans($plans))->toBe([
        ['handle' => 'people', 'alias' => 'people', 'criteria' => [], 'nested' => []],
    ]);
});

it('limits counts of handles resolved through field layouts to what the schema allows', function (string $query, array $expectedPlans) {
    $relatedField = draftsNamedEntriesField(102, 'related');
    $scopedField = draftsNamedEntriesField(105, 'scopedItems');
    $renamedField = clone $relatedField;
    $renamedField->handle = 'relatedItems';
    $shadowField = new class(['id' => 106, 'handle' => 'shadow', 'context' => 'global']) extends Entries
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['sectionId' => [6]];
        }
    };

    $plans = eagerLoadPlansForMatrixQuery($query, [
        'rename' => ['relatedItems' => $renamedField],
        // `relatedItems` is another field's handle in the `rename` layout
        'scoped' => ['scopedItems' => $scopedField, 'relatedItems' => $scopedField],
        // `related` is another field's global handle
        'shadow' => ['related' => $shadowField],
        // No field has `photo` as its global handle
        'photo' => ['photo' => draftsNamedEntriesField(107, 'relatedPhotos')],
    ], fields: [$relatedField]);

    expect(summarizeEagerLoadPlans($plans))->toBe($expectedPlans);
})->with([
    'layout handle that no field has globally' => [
        '{ entry { _count(field: "scopedItems") } }',
        [['handle' => 'scopedItems', 'alias' => 'scopedItems', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true]],
    ],
    'handle with a provider prefix' => [
        '{ entry { _count(field: "scoped:relatedItems") } }',
        [['handle' => 'scoped:relatedItems', 'alias' => 'scoped:relatedItems', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true]],
    ],
    'global handle that a field layout gives another field' => [
        '{ entry { _count(field: "related") } }',
        [['handle' => 'related', 'alias' => 'related', 'criteria' => ['sectionId' => [6]], 'nested' => [], 'count' => true]],
    ],
    'layout handle named like a built-in relation of another element type' => [
        '{ entry { _count(field: "photo") photo(id: 1) { id } } }',
        [['handle' => 'photo', 'alias' => 'photo', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true]],
    ],
    'layout handle that different fields have' => [
        '{ entry { _count(field: "relatedItems") } }',
        [],
    ],
]);

it('eager-loads custom fields named like built-in relations of other element types', function (string $query, array $expectedPlans) {
    $images = new class(['id' => 103, 'handle' => 'images', 'context' => 'global']) extends Assets
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return [];
        }
    };

    $people = new class(['id' => 104, 'handle' => 'people', 'context' => 'global']) extends Users
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return [];
        }
    };

    $contactAddresses = new class(['id' => 105, 'handle' => 'contactAddresses', 'context' => 'global']) extends Addresses
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return [];
        }
    };

    // The schema can't query users, but it can query the user photo volume
    $plans = eagerLoadPlansForMatrixQuery($query, [], fields: [
        draftsNamedEntriesField(101, 'author'),
        draftsNamedEntriesField(102, 'uploader'),
        $images,
        $people,
        $contactAddresses,
    ], scope: ['volumes.'.ProjectConfig::get('users.photoVolumeUid').':read']);

    expect(summarizeEagerLoadPlans($plans))->toBe($expectedPlans);
})->with([
    'author on related assets' => [
        '{ entry { images { _count(field: "author") author(id: 1) { id } } } }',
        [['handle' => 'images', 'alias' => 'images', 'criteria' => [], 'nested' => [
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
    'author on the children of related assets' => [
        '{ entry { images { children { _count(field: "author") author(id: 1) { id } } } } }',
        [['handle' => 'images', 'alias' => 'images', 'criteria' => [], 'nested' => [
            ['handle' => 'children', 'alias' => 'children', 'criteria' => [], 'nested' => [
                ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
            ]],
        ]]],
    ],
    'uploader on entries' => [
        '{ entry { _count(field: "uploader") uploader(id: 1) { id } } }',
        [['handle' => 'uploader', 'alias' => 'uploader', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true]],
    ],
    // On the element types that have them, the built-in relations are still left out
    'author on entries' => [
        '{ entry { _count(field: "author") author(id: 1) { id } } }',
        [],
    ],
    'author on addresses' => [
        '{ entry { contactAddresses { _count(field: "author") author(id: 1) { id } } } }',
        [['handle' => 'contactAddresses', 'alias' => 'contactAddresses', 'criteria' => [], 'nested' => [
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
    'uploader on the photos of related users' => [
        '{ entry { people { photo { _count(field: "uploader") uploader(id: 1) { id } } } } }',
        [['handle' => 'people', 'alias' => 'people', 'criteria' => [], 'nested' => [
            ['handle' => 'photo', 'alias' => 'photo', 'criteria' => [], 'nested' => []],
        ]]],
    ],
    'uploader on related assets' => [
        '{ entry { images { _count(field: "uploader") uploader(id: 1) { id } } } }',
        [['handle' => 'images', 'alias' => 'images', 'criteria' => [], 'nested' => []]],
    ],
]);

it('resolves fields queried on a union of entry types as entry fields', function (Type $memberType) {
    $contacts = new class(['id' => 110, 'handle' => 'contacts', 'context' => 'global']) extends Users
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['groupId' => [5]];
        }
    };
    $fieldLayout = Mockery::mock(FieldLayout::class);
    $fieldLayout->shouldReceive('getFieldByHandle')->andReturnUsing(fn (string $handle) => $handle === 'addresses' ? $contacts : null);
    $fieldLayout->shouldReceive('getGeneratedFields')->andReturn([]);
    $entryType = new EntryType(['handle' => 'news']);
    $entryType->setFieldLayout($fieldLayout);
    $fieldLayout->provider = $entryType;

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ['usergroups.everyone:read']]));
    EntryTypes::partialMock()->shouldReceive('getAllEntryTypes')->andReturn(collect([$entryType]));
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());
    Fields::shouldReceive('getAllLayouts')->andReturn(collect());

    $document = Parser::parse('{ newsEntries { _count(field: "addresses") addresses(email: "x*") { id } } }');
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'newsEntries', 'type' => Type::listOf(new UnionType(['name' => 'news_SectionEntryUnion', 'types' => [$memberType]]))]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['newsEntries'],
        new Schema([]),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    expect(summarizeEagerLoadPlans($builder->extractQueryConditions()['with']))->toBe([
        ['handle' => 'addresses', 'alias' => 'addresses', 'criteria' => ['email' => 'x*', 'groupId' => [5]], 'nested' => [], 'count' => true],
    ]);
})->with([
    'entry type' => fn () => new ObjectType(['name' => 'news_Entry', 'fields' => []]),
    'type implementing the entry interface' => fn () => new ObjectType([
        'name' => 'other_Thing',
        'fields' => [],
        'interfaces' => [new InterfaceType(['name' => 'EntryInterface', 'fields' => []])],
    ]),
]);

it('doesn’t count Link fields', function (string $query, array $expectedPlans) {
    $plans = eagerLoadPlansForMatrixQuery($query, [
        'link' => ['website' => new Link(['id' => 104, 'handle' => 'website', 'context' => 'global'])],
    ]);

    expect(summarizeEagerLoadPlans($plans))->toBe($expectedPlans);
})->with([
    'layout handle' => ['{ entry { _count(field: "website") } }', []],
    'handle with a provider prefix' => ['{ entry { _count(field: "link:website") } }', []],
    'entry type fragment' => ['{ entry { ... on link_Entry { _count(field: "website") } } }', []],
]);

it('doesn’t apply a custom field’s schema conditions to counts of the built-in relation with its handle', function () {
    $plans = eagerLoadPlansForMatrixQuery(
        '{ entry { _count(field: "author") } }',
        [],
        fields: [draftsNamedEntriesField(101, 'author')],
    );

    expect(summarizeEagerLoadPlans($plans))->toBe([
        ['handle' => 'author', 'alias' => 'author', 'criteria' => [], 'nested' => [], 'count' => true],
    ]);
});

it('limits counts of unselected fields to what the schema allows', function () {
    $plans = eagerLoadPlansForMatrixQuery(
        '{ entry { _count(field: "related") } }',
        [],
        fields: [draftsNamedEntriesField(102, 'related')],
    );

    expect(summarizeEagerLoadPlans($plans))->toBe([
        ['handle' => 'related', 'alias' => 'related', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true],
    ]);
});

/**
 * Returns the criteria of the eager-loading plan for a relation field queried with the given arguments.
 *
 * @param  class-string<BaseRelationField>  $fieldClass
 * @param  array<string, mixed>  $schemaConditions
 * @return array<string, mixed>
 */
function relationFieldPlanCriteria(string $fieldClass, string $arguments, array $schemaConditions): array
{
    $config = ['handle' => 'related', 'context' => 'global'];
    $relationField = match ($fieldClass) {
        Assets::class => new class($config) extends Assets
        {
            public array $schemaConditions;

            public function getEagerLoadingGqlConditions(): array
            {
                return $this->schemaConditions;
            }
        },
        Entries::class => new class($config) extends Entries
        {
            public array $schemaConditions;

            public function getEagerLoadingGqlConditions(): array
            {
                return $this->schemaConditions;
            }
        },
        Users::class => new class($config) extends Users
        {
            public array $schemaConditions;

            public function getEagerLoadingGqlConditions(): array
            {
                return $this->schemaConditions;
            }
        },
    };
    $relationField->schemaConditions = $schemaConditions;

    Fields::partialMock()->shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([$relationField]));

    $document = Parser::parse("{ entry { related($arguments) { id } } }");
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entry', 'type' => new ObjectType(['name' => 'EntryInterface', 'fields' => []])]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entry'],
        new Schema([]),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    return $builder->extractQueryConditions()['with'][0]->criteria;
}

it('narrows relation fields by their scoping arguments within what the schema allows', function (string $fieldClass, string $arguments, string $idParam, ?array $expectedHandles) {
    $volumes = collect(['volume1', 'volume2'])->mapWithKeys(fn (string $handle) => [$handle => VolumeModel::factory()->create(['handle' => $handle])->id]);
    app()->forgetInstance(Volumes::class);
    $entryTypes = collect(['type1', 'type2'])->mapWithKeys(fn (string $handle) => [$handle => EntryTypeModel::factory()->create(['handle' => $handle])]);
    $sections = collect(['section1', 'section2'])->mapWithKeys(fn (string $handle, int $i) => [
        $handle => SectionModel::factory()->withEntryTypes($entryTypes->values()[$i])->create(['handle' => $handle])->id,
    ]);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $ids = [...$volumes, ...$sections, ...$entryTypes->map->id];
    $schemaConditions = $fieldClass === Assets::class
        ? ['volumeId' => [$volumes['volume1']]]
        : ['sectionId' => [$sections['section1']], 'typeId' => [$entryTypes['type1']->id]];

    $query = Typecast::configure(
        ($fieldClass::elementType())::find(),
        relationFieldPlanCriteria($fieldClass, $arguments, $schemaConditions),
    );

    if ($expectedHandles === null) {
        expect($query->id)->toBe(['and', 1, 2]);
    } else {
        expect($query->id)->toBeNull()
            ->and($query->$idParam)->toEqual(array_map(fn (string $handle) => $ids[$handle], $expectedHandles));
    }
})->with([
    'assets in an allowed volume' => [Assets::class, 'volume: "volume1"', 'volumeId', ['volume1']],
    'assets in another volume' => [Assets::class, 'volume: "volume2"', 'volumeId', null],
    'assets outside another volume' => [Assets::class, 'volume: ["not", "volume2"]', 'volumeId', ['volume1']],
    'assets outside the allowed volume' => [Assets::class, 'volume: ["not", "volume1"]', 'volumeId', null],
    'assets in two volumes at once' => [Assets::class, 'volume: ["and", "volume1", "volume2"]', 'volumeId', null],
    'entries in an allowed section' => [Entries::class, 'section: "section1"', 'sectionId', ['section1']],
    'entries in another section' => [Entries::class, 'section: "section2"', 'sectionId', null],
    'entries of an allowed type' => [Entries::class, 'type: "type1"', 'typeId', ['type1']],
    'entries of another type' => [Entries::class, 'type: "type2"', 'typeId', null],
    'entries of a nonexistent type' => [Entries::class, 'type: "nonexistent"', 'typeId', null],
]);

it('keeps schema-enforced IDs when a scoping argument names something the schema doesn’t allow', function (string $fieldClass, string $arguments) {
    $volumes = collect(['volume1', 'volume2'])->mapWithKeys(fn (string $handle) => [$handle => VolumeModel::factory()->create(['handle' => $handle])->id]);
    app()->forgetInstance(Volumes::class);
    $entryTypes = collect(['type1', 'type2'])->mapWithKeys(fn (string $handle) => [$handle => EntryTypeModel::factory()->create(['handle' => $handle])]);
    $sections = collect(['section1', 'section2'])->mapWithKeys(fn (string $handle, int $i) => [
        $handle => SectionModel::factory()->withEntryTypes($entryTypes->values()[$i])->create(['handle' => $handle])->id,
    ]);
    $groups = collect(['group1', 'group2'])->mapWithKeys(fn (string $handle) => [$handle => UserGroupModel::factory()->create(['handle' => $handle])->id]);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $ids = [...$volumes, ...$sections, ...$entryTypes->map->id, ...$groups];
    $schemaConditions = match ($fieldClass) {
        Assets::class => ['volumeId' => [$ids['volume1']]],
        Users::class => ['groupId' => [$ids['group1']]],
        default => ['sectionId' => [$ids['section1']], 'typeId' => [$ids['type1']]],
    };
    $arguments = preg_replace_callback('/\{(\w+)\}/', fn (array $match) => (string) $ids[$match[1]], $arguments);

    $query = Typecast::configure(
        ($fieldClass::elementType())::find(),
        relationFieldPlanCriteria($fieldClass, $arguments, $schemaConditions),
    );

    if ($fieldClass === Users::class) {
        // Users can belong to both groups, so the schema’s group is required alongside the requested one
        expect($query->id)->toBeNull()
            ->and($query->groupId)->toBe(['and', [$ids['group1']], ['or', $ids['group2']], ['or', $ids['group1']]]);
    } else {
        // Every other element has one volume, section, or type, so nothing can match
        expect($query->id)->toBe(['and', 1, 2]);
    }
})->with([
    'section after an allowed sectionId' => [Entries::class, 'sectionId: [{section1}], section: "section2"'],
    'type after an allowed typeId' => [Entries::class, 'typeId: [{type1}], type: "type2", sectionId: [{section1}]'],
    'volume after an allowed volumeId' => [Assets::class, 'volumeId: [{volume1}], volume: ["volume2"]'],
    'group after an allowed groupId' => [Users::class, 'groupId: [{group1}], group: ["group2"]'],
]);

it('keeps the and and not operators of a Users field’s group argument', function (string $arguments, array $expectedUsernames, array $allowedGroups = ['group1', 'group2']) {
    $groups = collect(['group1', 'group2', 'group3'])->mapWithKeys(fn (string $handle) => [$handle => UserGroupModel::factory()->create(['handle' => $handle])->id]);
    $users = collect([
        'user1' => ['group1', 'group2'],
        'user2' => ['group1'],
        'user3' => ['group2'],
    ])->map(function (array $userGroups, string $username) use ($groups) {
        $user = UserModel::factory()->active()->createElement(['username' => $username]);
        app(UsersService::class)->assignUserToGroups($user->id, $groups->only($userGroups)->values()->all());

        return $user->id;
    });

    $criteria = relationFieldPlanCriteria(Users::class, $arguments, [
        'groupId' => $groups->only($allowedGroups)->values()->all(),
    ]);

    $usernames = collect(Typecast::configure(User::find()->status(null), $criteria)->all())
        ->filter(fn (User $user) => $users->contains($user->id))
        ->map(fn (User $user) => $user->username)
        ->sort()
        ->values()
        ->all();

    expect($usernames)->toBe($expectedUsernames);
})->with([
    'users in a group' => ['group: "group1"', ['user1', 'user2']],
    'users outside a group' => ['group: ["not", "group2"]', ['user2']],
    'users in both groups' => ['group: ["and", "group1", "group2"]', ['user1']],
    'users in another group' => ['group: "group3"', []],
    'users in a nonexistent group' => ['group: "nonexistent"', []],
    'users in a group when the schema’s groups were deleted' => ['group: "group1"', [], []],
]);
