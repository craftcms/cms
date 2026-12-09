<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\ElementQueryConditionBuilder;
use CraftCms\Cms\Support\Facades\Fields;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;

it('decodes standard GraphQL values in eager-loading conditions', function () {
    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect());

    $document = Parser::parse(<<<'GRAPHQL'
query Entries($criteria: [String]) {
  entries {
    children(
      slug: $criteria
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
        ['criteria' => ['one', 'two']],
    );

    $builder = new ElementQueryConditionBuilder(['resolveInfo' => $resolveInfo]);
    $builder->setArgumentManager(new ArgumentManager);
    $conditions = $builder->extractQueryConditions();

    expect($conditions['with'][0]->criteria)->toBe([
        'slug' => ['one', 'two'],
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

it('applies schema-enforced relational field criteria after client arguments', function (string $query, string $fieldClass, array $conditions, array $expected) {
    $field = Mockery::mock($fieldClass)->makePartial();
    $field->handle = 'relatedField';
    $field->context = 'global';
    $field->shouldReceive('getEagerLoadingGqlConditions')->andReturn($conditions);

    Fields::shouldReceive('getAllFields')->once()->with(false)->andReturn(collect([$field]));

    $document = Parser::parse($query);
    $operation = $document->definitions[0];
    expect($operation)->toBeInstanceOf(OperationDefinitionNode::class);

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

    // Criteria are applied to the query in order, so the enforced IDs must come after `section`, `type`, `volume`
    // and `group`, whose setters overwrite them
    expect($conditions['with'][0]->criteria)->toBe($expected);
})->with([
    'section after sectionId' => [
        '{ entries { relatedField(sectionId: [5], section: "private") { id } } }',
        Entries::class,
        ['sectionId' => [5], 'typeId' => [2]],
        ['section' => 'private', 'sectionId' => [5], 'typeId' => [2]],
    ],
    'type after typeId' => [
        '{ entries { relatedField(typeId: [2], type: "other", sectionId: [5]) { id } } }',
        Entries::class,
        ['sectionId' => [5], 'typeId' => [2]],
        ['type' => 'other', 'sectionId' => [5], 'typeId' => [2]],
    ],
    'volume after volumeId' => [
        '{ entries { relatedField(volumeId: [5], volume: ["private"]) { id } } }',
        Assets::class,
        ['volumeId' => [5]],
        ['volume' => ['private'], 'volumeId' => [5]],
    ],
    'group after groupId' => [
        '{ entries { relatedField(groupId: [3], group: ["admins"]) { id } } }',
        Users::class,
        ['groupId' => [3]],
        ['group' => ['admins'], 'groupId' => [3]],
    ],
    'section alone' => [
        '{ entries { relatedField(section: "private") { id } } }',
        Entries::class,
        ['sectionId' => [5], 'typeId' => [2]],
        ['section' => 'private', 'sectionId' => [5], 'typeId' => [2]],
    ],
]);
