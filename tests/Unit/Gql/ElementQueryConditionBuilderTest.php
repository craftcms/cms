<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\ElementQueryConditionBuilder;
use CraftCms\Cms\Support\Facades\Fields;
use GraphQL\Error\Error as GraphQLError;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;

/**
 * Returns the criteria of the eager-loading plan for a `children` field that defines typed arguments.
 *
 * @param  array<string, mixed>  $variables
 * @return array<string, mixed>
 */
function typedChildrenPlanCriteria(string $query, array $variables = []): array
{
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    $document = Parser::parse($query);
    $operation = $document->definitions[0];
    $entryType = new ObjectType([
        'name' => 'EntryInterface',
        'fields' => function () use (&$entryType): array {
            return [
                'children' => [
                    'type' => Type::listOf($entryType),
                    'args' => [
                        'id' => Type::listOf(Type::id()),
                        'sectionId' => Type::listOf(Type::int()),
                        'limit' => Type::int(),
                    ],
                ],
            ];
        },
    ]);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($entryType)]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        new Schema([]),
        [],
        null,
        $operation,
        $variables,
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);

    return $builder->extractQueryConditions()['with'][0]->criteria;
}

it('decodes standard GraphQL values in eager-loading conditions', function (): void {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    $document = Parser::parse(<<<'GRAPHQL'
query Entries($criteria: [String], $type: String) {
  entries {
    children(
      slug: $criteria
      type: [$type, "article"]
      status: null
      customEnum: DRAFT
      relatedTo: [{ source: "news", nested: { enabled: true } }]
      limit: 2
    ) {
      id
    }
  }
}
GRAPHQL);
    $operation = $document->definitions[0];
    expect($operation)->toBeInstanceOf(OperationDefinitionNode::class);

    $fieldNode = $operation->selectionSet->selections[0];
    $returnType = gqlTypeWithAnyField('EntryInterface', $document);
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$fieldNode]),
        new ObjectType(['name' => 'Query', 'fields' => []]),
        ['entries'],
        gqlSchemaWithAnyField($document),
        [],
        null,
        $operation,
        ['criteria' => ['one', 'two'], 'type' => 'page'],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);
    $conditions = $builder->extractQueryConditions();

    expect($conditions['with'][0]->criteria)->toBe([
        'slug' => ['one', 'two'],
        'type' => ['page', 'article'],
        'status' => null,
        'customEnum' => 'DRAFT',
        'relatedTo' => [
            [
                'source' => 'news',
                'nested' => ['enabled' => true],
            ],
        ],
        'limit' => 2,
    ]);
});

it('keeps arguments in the order they were written, and a single value for a list argument as it was written, in eager-loading conditions', function (): void {
    expect(typedChildrenPlanCriteria('{ entries { children(limit: 2, sectionId: 5, id: 7) { id } } }'))->toBe([
        'limit' => 2,
        'sectionId' => 5,
        'id' => '7',
    ]);
});

it('resolves variables within a list in eager-loading conditions, alongside values of the list’s type', function (): void {
    $criteria = typedChildrenPlanCriteria('query Entries($id: ID) { entries { children(id: [$id, 7]) { id } } }', ['id' => '5']);

    expect($criteria)->toBe(['id' => ['5', '7']]);
});

it('doesn’t build eager-loading conditions from an argument value that doesn’t fit its type', function (): void {
    expect(fn () => typedChildrenPlanCriteria('{ entries { children(limit: "2") { id } } }'))
        ->toThrow(GraphQLError::class, 'Argument "limit" has invalid value "2"');
});

it('doesn’t build eager-loading plans for Link fields', function (): void {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([
        new Link(['handle' => 'linkField', 'context' => 'global']),
        new Entries(['handle' => 'entry', 'context' => 'global']),
    ]));

    $document = Parser::parse('{ entries { linkField { url entry { title } } aliased: linkField { label } } }');
    $operation = $document->definitions[0];
    $returnType = gqlTypeWithAnyField('EntryInterface');
    $resolveInfo = new ResolveInfo(
        new FieldDefinition(['name' => 'entries', 'type' => Type::listOf($returnType)]),
        new ArrayObject([$operation->selectionSet->selections[0]]),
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

    expect($builder->extractQueryConditions()['with'] ?? [])->toBe([]);
});
