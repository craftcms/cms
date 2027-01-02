<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume as VolumeModel;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentInterface;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Directives\Transform as TransformDirective;
use CraftCms\Cms\Gql\ElementQueryConditionBuilder;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Support\Facades\Elements;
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
use GraphQL\Error\Error as GraphQLError;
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
    $returnType = gqlTypeWithAnyField('EntryInterface');
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$fieldNode]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        gqlSchemaWithAnyField(),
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
    $returnType = gqlTypeWithAnyField('EntryInterface');
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$fieldNode]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        gqlSchemaWithAnyField(),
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
            fn (string $generatedHandle): array => ['uid' => Str::uuid()->toString(), 'handle' => $generatedHandle, 'template' => ''],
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
    Fields::shouldReceive('getAllLayouts')->andReturn(collect());
    // Other element types' field layouts, such as addresses'
    Fields::shouldReceive('getLayoutsByType')->andReturn(collect());
    Elements::partialMock()->shouldReceive('getAllElementTypes')->andReturn([]);

    $document = Parser::parse($query);
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entry', 'type' => gqlTypeWithAnyField('EntryInterface', $document)]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entry'],
        gqlSchemaWithAnyField($document),
        collect($document->definitions)
            ->whereInstanceOf(FragmentDefinitionNode::class)
            ->keyBy(fn (FragmentDefinitionNode $fragment): string => $fragment->name->value)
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
    return array_map(fn (EagerLoadPlan $plan): array => [
        'handle' => $plan->handle,
        'alias' => $plan->alias,
        'criteria' => $plan->criteria,
        'nested' => summarizeEagerLoadPlans($plan->nested),
        ...($plan->count ? ['count' => true] : []),
    ], $plans);
}

/**
 * Returns the summary of a count plan that matches nothing, as built-in relations the schema doesn't define get.
 *
 * @return array{handle: string, alias: string, criteria: array<string, mixed>, nested: list<mixed>, count: true}
 */
function countsNothing(string $handle): array
{
    return ['handle' => $handle, 'alias' => $handle, 'criteria' => ['id' => ['and', 1, 2]], 'nested' => [], 'count' => true];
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
    $secretField = new class(['id' => 105, 'handle' => 'drafts', 'context' => 'global']) extends Entries
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['sectionId' => [9]];
        }
    };
    $secretAuthorsField = clone $secretField;
    $secretAuthorsField->id = 106;
    $secretAuthorsField->handle = 'authors';

    $plans = eagerLoadPlansForMatrixQuery($query, [
        'custom' => ['drafts' => $draftsField],
        'override' => ['drafts' => $overriddenField],
        'rename' => ['relatedItems' => $renamedField],
        'collision' => ['blocks' => new PlainText(['id' => 103, 'handle' => 'blocks', 'context' => 'global'])],
        'link' => ['website' => new Link(['id' => 104, 'handle' => 'website', 'context' => 'global'])],
        'secret' => ['drafts' => $secretField, 'authors' => $secretAuthorsField],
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
        [
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => []],
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true],
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => [], 'count' => true],
        ],
    ],
    'count of an attribute selected in fragments on different types' => [
        '{ entry { _count(field: "drafts") ... on plain_Entry { drafts(id: 1) { id } } ... on link_Entry { drafts(id: 2) { id } } } }',
        [
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'nested' => [], 'count' => true],
            ['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => [], 'count' => true],
        ],
    ],
    'count of a field with a built-in handle in a root fragment' => [
        '{ entry { ... on secret_Entry { _count(field: "drafts") } } }',
        [['handle' => 'secret:drafts', 'alias' => 'secret:drafts', 'criteria' => ['sectionId' => [9]], 'nested' => [], 'count' => true]],
    ],
    'count of a field with an entry type’s built-in handle in a root fragment' => [
        '{ entry { ... on secret_Entry { _count(field: "authors") } } }',
        [['handle' => 'secret:authors', 'alias' => 'secret:authors', 'criteria' => ['sectionId' => [9]], 'nested' => [], 'count' => true]],
    ],
    'count of a built-in handle that a global field also has' => [
        '{ entry { _count(field: "drafts") } }',
        [['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'nested' => [], 'count' => true]],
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

    // Special nodes that every schema defines are still eager-loaded and counted, and the others count nothing
    expect(summarizeEagerLoadPlans($plans))->toBe([
        ['handle' => 'children', 'alias' => 'children', 'criteria' => ['title' => 'x*'], 'nested' => []],
        countsNothing('author'),
        countsNothing('authors'),
        countsNothing('drafts'),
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
        [countsNothing('drafts')],
    ],
    'drafts attribute in a Matrix fragment' => [
        '{ entry { blocks { ... on plain_Entry { _count(field: "drafts") drafts(title: "x*") { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [countsNothing('drafts')]]],
    ],
    'custom field in a Matrix fragment' => [
        '{ entry { blocks { ... on custom_Entry { _count(field: "drafts") drafts(id: 1) { id } } } } }',
        [['handle' => 'blocks', 'alias' => 'blocks', 'criteria' => [], 'nested' => [
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
            // Elements outside the fragment count the field within what the schema allows
            ['handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
]);

it('doesn’t eager-load a Link field named like a special node', function (string $query, array $scope) {
    $plans = eagerLoadPlansForMatrixQuery($query, [
        'link' => ['drafts' => new Link(['id' => 107, 'handle' => 'drafts', 'context' => 'global'])],
    ], scope: $scope);

    // No plan, selected or counted, may carry the node's arguments
    $flatten = function (array $plans) use (&$flatten): array {
        $all = [];
        foreach ($plans as $plan) {
            $all[] = $plan;
            array_push($all, ...$flatten($plan['nested']));
        }

        return $all;
    };
    $withArguments = array_filter($flatten(summarizeEagerLoadPlans($plans)), fn (array $plan): bool => ($plan['criteria']['id'] ?? null) === 1);

    expect($withArguments)->toBe([]);
})->with([
    'root fragment' => ['{ entry { ... on link_Entry { _count(field: "drafts") drafts(id: 1) { url } } } }'],
    'Matrix fragment' => ['{ entry { blocks { ... on link_Entry { _count(field: "drafts") drafts(id: 1) { url } } } } }'],
])->with([
    'schema without drafts' => [['usergroups.everyone:read']],
    'schema with drafts' => [['elements.drafts:read', 'usergroups.everyone:read']],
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
        ['handle' => 'people', 'alias' => 'people', 'criteria' => [], 'nested' => [countsNothing('photo')]],
    ]);
});

it('scopes a selected layout field named like another element type’s built-in relation', function (string $query, array $expectedPlans) {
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
    'layout handle named like a built-in relation of another element type' => [
        '{ entry { _count(field: "photo") photo(id: 1) { id } } }',
        [
            ['handle' => 'photo', 'alias' => 'photo', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'photo', 'alias' => 'photo', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ],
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
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
    'author on the children of related assets' => [
        '{ entry { images { children { _count(field: "author") author(id: 1) { id } } } } }',
        [['handle' => 'images', 'alias' => 'images', 'criteria' => [], 'nested' => [
            ['handle' => 'children', 'alias' => 'children', 'criteria' => [], 'nested' => [
                ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
                ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
            ]],
        ]]],
    ],
    'uploader on entries' => [
        '{ entry { _count(field: "uploader") uploader(id: 1) { id } } }',
        [
            ['handle' => 'uploader', 'alias' => 'uploader', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'uploader', 'alias' => 'uploader', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ],
    ],
    // On the element types that have them, the built-in relations are still left out
    'author on entries' => [
        '{ entry { _count(field: "author") author(id: 1) { id } } }',
        [countsNothing('author')],
    ],
    'author on addresses' => [
        '{ entry { contactAddresses { _count(field: "author") author(id: 1) { id } } } }',
        [['handle' => 'contactAddresses', 'alias' => 'contactAddresses', 'criteria' => [], 'nested' => [
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'author', 'alias' => 'author', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'nested' => [], 'count' => true],
        ]]],
    ],
    'uploader on the photos of related users' => [
        '{ entry { people { photo { _count(field: "uploader") uploader(id: 1) { id } } } } }',
        [['handle' => 'people', 'alias' => 'people', 'criteria' => [], 'nested' => [
            ['handle' => 'photo', 'alias' => 'photo', 'criteria' => [], 'nested' => [countsNothing('uploader')]],
        ]]],
    ],
    'uploader on related assets' => [
        '{ entry { images { _count(field: "uploader") uploader(id: 1) { id } } } }',
        [['handle' => 'images', 'alias' => 'images', 'criteria' => [], 'nested' => [countsNothing('uploader')]]],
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
    $fieldLayout->shouldReceive('getFieldByHandle')->andReturnUsing(fn (string $handle): ?object => $handle === 'addresses' ? $contacts : null);
    $fieldLayout->shouldReceive('getGeneratedFields')->andReturn([]);
    $entryType = new EntryType(['handle' => 'news']);
    $entryType->setFieldLayout($fieldLayout);
    $fieldLayout->provider = $entryType;

    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ['usergroups.everyone:read']]));
    EntryTypes::partialMock()->shouldReceive('getAllEntryTypes')->andReturn(collect([$entryType]));
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());
    Fields::shouldReceive('getAllLayouts')->andReturn(collect());

    // GraphQL doesn't validate fields selected on a union outside of a fragment, so they don't get their arguments
    $document = Parser::parse('{ newsEntries { _count(field: "addresses") addresses(email: "x*") { id } } }');
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'newsEntries', 'type' => Type::listOf(new UnionType(['name' => 'news_SectionEntryUnion', 'types' => [$memberType]]))]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['newsEntries'],
        gqlSchemaWithAnyField(),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    expect(summarizeEagerLoadPlans($builder->extractQueryConditions()['with']))->toBe([
        ['handle' => 'addresses', 'alias' => 'addresses', 'criteria' => ['groupId' => [5]], 'nested' => []],
    ]);
})->with([
    'entry type' => fn (): ObjectType => new ObjectType(['name' => 'news_Entry', 'fields' => []]),
    'type implementing the entry interface' => fn (): ObjectType => new ObjectType([
        'name' => 'other_Thing',
        'fields' => [],
        'interfaces' => [new InterfaceType(['name' => 'EntryInterface', 'fields' => []])],
    ]),
]);

it('eager-loads fields that the type they’re selected on doesn’t define without their arguments', function () {
    $entriesField = fn (int $id, string $handle): object => new class(['id' => $id, 'handle' => $handle, 'context' => 'global']) extends Entries
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['sectionId' => [5]];
        }
    };
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([$entriesField(120, 'related'), $entriesField(121, 'other')]));
    Fields::shouldReceive('getAllLayouts')->andReturn(collect());
    Elements::partialMock()->shouldReceive('getAllElementTypes')->andReturn([]);

    // GraphQL doesn't validate the arguments of `other`, as the type doesn't define it, but resolves it on types that do.
    // Nor does it validate the fields within `other`, until a fragment names a type again. Fields that are resolved one
    // element at a time get a builder of their own, which can't tell whether GraphQL validated the fields within them,
    // so `related` only gets the argument it defines.
    $document = Parser::parse(<<<'GRAPHQL'
{
  entry {
    related(limit: 2, status: null, whereRaw: "1=1") { id }
    other(status: null, relatedToEntries: [{ whereRaw: "1=1" }]) {
      related(limit: 3, relatedToEntries: [{ whereRaw: "1=1" }]) { id }
      ... on EntryInterface {
        typed: related(limit: 4) { id }
        other(trashed: true) { id }
      }
      ...relatedFields
    }
    _count(field: "other")
  }
}

fragment relatedFields on EntryInterface {
  named: related(limit: 5) {
    other(limit: 6) { id }
  }
}
GRAPHQL);
    $operation = $document->definitions[0];
    $entryType = new ObjectType([
        'name' => 'EntryInterface',
        'fields' => function () use (&$entryType): array {
            return [
                'related' => ['type' => Type::listOf($entryType), 'args' => ['limit' => Type::int()]],
                '_count' => ['type' => Type::int(), 'args' => ['field' => Type::nonNull(Type::string())]],
            ];
        },
    ]);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entry', 'type' => $entryType]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entry'],
        new Schema(['typeLoader' => fn (string $name): ?Type => $name === 'EntryInterface' ? $entryType : null]),
        collect($document->definitions)
            ->whereInstanceOf(FragmentDefinitionNode::class)
            ->keyBy(fn (FragmentDefinitionNode $fragment): string => $fragment->name->value)
            ->all(),
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    // Every plan keeps the schema's conditions
    expect(summarizeEagerLoadPlans($builder->extractQueryConditions()['with']))->toBe([
        ['handle' => 'related', 'alias' => 'related', 'criteria' => ['limit' => 2, 'sectionId' => [5]], 'nested' => []],
        ['handle' => 'other', 'alias' => 'other', 'criteria' => ['sectionId' => [5]], 'nested' => [
            ['handle' => 'related', 'alias' => 'related', 'criteria' => ['sectionId' => [5]], 'nested' => []],
            ['handle' => 'related', 'alias' => 'typed', 'criteria' => ['limit' => 4, 'sectionId' => [5]], 'nested' => []],
            ['handle' => 'other', 'alias' => 'other', 'criteria' => ['sectionId' => [5]], 'nested' => []],
            ['handle' => 'related', 'alias' => 'named', 'criteria' => ['limit' => 5, 'sectionId' => [5]], 'nested' => [
                ['handle' => 'other', 'alias' => 'other', 'criteria' => ['sectionId' => [5]], 'nested' => []],
            ]],
        ]],
        ['handle' => 'other', 'alias' => 'other', 'criteria' => ['sectionId' => [5]], 'nested' => [], 'count' => true],
    ]);
});

it('doesn’t eager-load transforms from a `@transform` argument value that doesn’t fit its type', function () {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    $document = Parser::parse('{ assets @transform(width: "100") { url } }');
    $operation = $document->definitions[0];
    $assetType = new ObjectType(['name' => 'AssetInterface', 'fields' => ['url' => Type::string()]]);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'assets', 'type' => Type::listOf($assetType)]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['assets'],
        new Schema(['directives' => [TransformDirective::create()]]),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    expect(fn (): array => $builder->extractQueryConditions())
        ->toThrow(GraphQLError::class, 'Argument "width" has invalid value "100"');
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
        new FieldDefinition(['name' => 'entry', 'type' => gqlTypeWithAnyField('EntryInterface', $document)]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entry'],
        gqlSchemaWithAnyField($document),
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
    $volumes = collect(['volume1', 'volume2'])->mapWithKeys(fn (string $handle): array => [$handle => VolumeModel::factory()->create(['handle' => $handle])->id]);
    app()->forgetInstance(Volumes::class);
    $entryTypes = collect(['type1', 'type2'])->mapWithKeys(fn (string $handle): array => [$handle => EntryTypeModel::factory()->create(['handle' => $handle])]);
    $sections = collect(['section1', 'section2'])->mapWithKeys(fn (string $handle, int $i): array => [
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
            ->and($query->{$idParam})->toEqual(array_map(fn (string $handle) => $ids[$handle], $expectedHandles));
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
    $volumes = collect(['volume1', 'volume2'])->mapWithKeys(fn (string $handle): array => [$handle => VolumeModel::factory()->create(['handle' => $handle])->id]);
    app()->forgetInstance(Volumes::class);
    $entryTypes = collect(['type1', 'type2'])->mapWithKeys(fn (string $handle): array => [$handle => EntryTypeModel::factory()->create(['handle' => $handle])]);
    $sections = collect(['section1', 'section2'])->mapWithKeys(fn (string $handle, int $i): array => [
        $handle => SectionModel::factory()->withEntryTypes($entryTypes->values()[$i])->create(['handle' => $handle])->id,
    ]);
    $groups = collect(['group1', 'group2'])->mapWithKeys(fn (string $handle): array => [$handle => UserGroupModel::factory()->create(['handle' => $handle])->id]);
    Sections::refreshSections();
    EntryTypes::refreshEntryTypes();

    $ids = [...$volumes, ...$sections, ...$entryTypes->map->id, ...$groups];
    $schemaConditions = match ($fieldClass) {
        Assets::class => ['volumeId' => [$ids['volume1']]],
        Users::class => ['groupId' => [$ids['group1']]],
        default => ['sectionId' => [$ids['section1']], 'typeId' => [$ids['type1']]],
    };
    $arguments = preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => (string) $ids[$match[1]], $arguments);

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
    $groups = collect(['group1', 'group2', 'group3'])->mapWithKeys(fn (string $handle): array => [$handle => UserGroupModel::factory()->create(['handle' => $handle])->id]);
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
        ->map(fn (User $user): ?string => $user->username)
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

it('limits counts to the elements the schema allows the counted field to return', function (string $selections, array $expectedCriteria, ?array $expectedUserCriteria = null) {
    // Users only count their own photos for schemas that can read the photo volume
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => ['volumes.'.ProjectConfig::get('users.photoVolumeUid').':read']]));

    $images = new class(['handle' => 'images', 'context' => 'global']) extends Assets
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['volumeId' => [5]];
        }
    };
    $secrets = new class(['handle' => 'secrets', 'context' => 'global']) extends Assets
    {
        public function getEagerLoadingGqlConditions(): ?array
        {
            return null;
        }
    };
    $sections = new class(['handle' => 'mixed', 'context' => 'global']) extends Entries
    {
        public function getEagerLoadingGqlConditions(): array
        {
            return ['sectionId' => [5]];
        }
    };
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([$images, $secrets]));

    // Layouts that give fields handles other than their global ones
    $layout = function (string $providerHandle, array $fields, string $type = Entry::class): FieldLayout {
        $fieldLayout = Mockery::mock(FieldLayout::class);
        $fieldLayout->provider = new EntryType(['handle' => $providerHandle]);
        $fieldLayout->type = $type;
        $fieldLayout->shouldReceive('getFieldByHandle')->andReturnUsing(fn (string $handle) => $fields[$handle] ?? null);

        return $fieldLayout;
    };
    Fields::shouldReceive('getAllLayouts')->andReturn(collect([
        $layout('article', ['photos' => $images, 'mixed' => $images]),
        $layout('page', ['mixed' => $sections]),
        // Only users resolve `photo` before custom fields
        $layout('photos', ['photo' => $images]),
        $layout('users', ['photo' => $sections, 'owner' => $sections], User::class),
    ]));

    // An element type that defines a layout in code, which `getAllLayouts()` doesn’t return
    $codeDefinedType = (new class extends Entry
    {
        /** @var FieldLayout[] */
        public static array $layouts = [];

        public static function fieldLayouts(?string $source): array
        {
            return self::$layouts;
        }
    })::class;
    $codeDefinedType::$layouts = [$layout('code', ['codeDefined' => $images])];
    Elements::partialMock()->shouldReceive('getAllElementTypes')->andReturn([$codeDefinedType]);

    $document = Parser::parse("query { entries { $selections } }");
    $operation = $document->definitions[0];
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf(gqlTypeWithAnyField('EntryInterface', $document))]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        gqlSchemaWithAnyField($document),
        [],
        null,
        $operation,
        [],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);
    $countPlans = array_values(array_filter($builder->extractQueryConditions()['with'], fn (EagerLoadPlan $plan): bool => $plan->count));

    // The criteria of the count plans that apply to an element of the given type
    $criteriaFor = fn (Element $element): array => array_values(array_map(
        fn (EagerLoadPlan $plan): array => $plan->criteria,
        array_filter($countPlans, fn (EagerLoadPlan $plan): bool => $plan->when === null || ($plan->when)($element)),
    ));

    expect($criteriaFor(new Entry))->toBe([$expectedCriteria]);
    if ($expectedUserCriteria !== null) {
        expect($criteriaFor(new User))->toBe([$expectedUserCriteria]);
    }
})->with([
    'count only' => ['_count(field: "images")', ['volumeId' => [5]]],
    'count of a selected field' => ['_count(field: "images") images { id }', ['volumeId' => [5]]],
    'count of a field the schema doesn’t allow' => ['_count(field: "secrets")', ['id' => ['and', 1, 2]]],
    'count of a field by its layout handle' => ['_count(field: "photos")', ['volumeId' => [5]]],
    'count of a field by its provider-prefixed handle' => ['_count(field: "article:photos")', ['volumeId' => [5]]],
    'count of a handle that’s different fields in different layouts' => ['_count(field: "mixed")', ['id' => ['and', 1, 2]]],
    'count of a field whose layout handle is built into another element type' => ['_count(field: "photo")', ['volumeId' => [5]], []],
    'count of a provider-prefixed handle that resolves to no field' => ['_count(field: "unknown:photos")', ['id' => ['and', 1, 2]]],
    'count of a field in a layout defined in code' => ['_count(field: "codeDefined")', ['volumeId' => [5]]],
    'count of a field whose handle is built into nested elements' => ['_count(field: "owner")', [], ['sectionId' => [5]]],
]);

it('counts elements outside the fragment that selects the counted field', function () {
    $related = FieldModel::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $entryTypes = collect(['article', 'blog'])->mapWithKeys(fn (string $handle): array => [
        $handle => EntryTypeModel::factory()
            ->withFieldLayout(FieldLayoutModel::factory()->withContentTab([new CustomField(config: ['fieldUid' => $related->uid])]))
            ->create(['handle' => $handle]),
    ]);
    $news = SectionModel::factory()->withEntryTypes(...$entryTypes->values())->create(['handle' => 'news']);
    $secret = SectionModel::factory()->withEntryTypes($entryTypes['article'])->create(['handle' => 'secret']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $targets = [
        EntryModel::factory()->forSection($news)->forEntryType($entryTypes['article'])->createElement(['title' => 'Allowed'])->id,
        EntryModel::factory()->forSection($secret)->forEntryType($entryTypes['article'])->createElement(['title' => 'Excluded'])->id,
    ];
    foreach ($entryTypes as $handle => $entryType) {
        $source = EntryModel::factory()->forSection($news)->forEntryType($entryType)->createElement(['title' => ucfirst($handle)]);
        $source->setFieldValue('related', $targets);
        Elements::saveElement($source);
    }

    $gql = app(Gql::class);
    $schema = new GqlSchema(['scope' => ["sections.$news->uid:read", 'sites.'.Sites::getPrimarySite()->uid.':read']]);
    $result = $gql->executeQuery($schema, '{ entries(title: ["Article", "Blog"], orderBy: "title") { title _count(field: "related") ... on article_Entry { related { id } } } }');

    // Blog entries aren’t covered by the fragment, and still only count what the schema allows
    expect($result['data']['entries'])->toBe([
        ['title' => 'Article', '_count' => 1, 'related' => [['id' => (string) $targets[0]]]],
        ['title' => 'Blog', '_count' => 1],
    ]);
});

it('passes variables within list arguments to eager-loaded relation fields', function (string $definitions, string $arguments, array $variables, array $expectedTargets) {
    $related = FieldModel::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $entryType = EntryTypeModel::factory()
        ->withFieldLayout(FieldLayoutModel::factory()->withContentTab([new CustomField(config: ['fieldUid' => $related->uid])]))
        ->create(['handle' => 'article']);
    $news = SectionModel::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $targets = array_map(
        fn (int $i): string => (string) EntryModel::factory()->forSection($news)->forEntryType($entryType)->createElement(['title' => "Target $i"])->id,
        [0, 1, 2],
    );
    $source = EntryModel::factory()->forSection($news)->forEntryType($entryType)->createElement(['title' => 'Source']);
    $source->setFieldValue('related', $targets);
    Elements::saveElement($source);

    // `{0}`–`{2}` stand in for the targets’ IDs, and `{language}` for the primary site’s language
    $placeholders = ['{0}', '{1}', '{2}', '{language}'];
    $replacements = [...$targets, Sites::getPrimarySite()->language];
    $arguments = str_replace($placeholders, $replacements, $arguments);
    $variables = array_map(fn ($value) => is_string($value) ? str_replace($placeholders, $replacements, $value) : $value, $variables);

    $schema = new GqlSchema(['scope' => ["sections.$news->uid:read", 'sites.'.Sites::getPrimarySite()->uid.':read']]);
    $result = app(Gql::class)->executeQuery(
        $schema,
        sprintf('query (%s) { entry(id: %d) { ... on article_Entry { related(%s) { id } } } }', $definitions, $source->id, $arguments),
        $variables,
    );

    expect($result)->not->toHaveKey('errors')
        ->and($result['data']['entry']['related'])->toBe(array_map(fn (int $i): array => ['id' => $targets[$i]], $expectedTargets));
})->with([
    'variable and literal' => ['$first: QueryArgument', 'id: [$first, {2}]', ['first' => '{0}'], [0, 2]],
    'multiple variables' => ['$first: QueryArgument, $second: QueryArgument', 'id: [$first, $second]', ['first' => '{1}', 'second' => '{2}'], [1, 2]],
    'null and unset variables' => ['$first: QueryArgument, $second: QueryArgument', 'id: [$first, $second, {1}]', ['first' => null], [1]],
    'language' => ['$language: String', 'language: [$language]', ['language' => '{language}'], [0, 1, 2]],
]);
