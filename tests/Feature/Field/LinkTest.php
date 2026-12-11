<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Gql\Types\Generators\LinkDataType;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;

it('resolves link metadata in GraphQL', function () {
    $field = new Link([
        'types' => ['url'],
        'advancedFields' => ['urlSuffix', 'target', 'title', 'class', 'id', 'rel', 'ariaLabel', 'download'],
    ]);
    $metadata = [
        'urlSuffix' => '?page=2', 'target' => '_blank', 'title' => 'Link title', 'class' => 'button',
        'id' => 'my-link', 'rel' => 'nofollow', 'ariaLabel' => 'Read more', 'download' => true, 'filename' => 'guide.pdf',
    ];
    $link = $field->normalizeValue(['type' => 'url', 'value' => 'https://example.com', ...$metadata], null);
    $schema = new Schema(['query' => new ObjectType([
        'name' => 'Query',
        'fields' => ['link' => ['type' => LinkDataType::generateType($field), 'resolve' => fn () => $link]],
    ])]);

    $result = GraphQL::executeQuery($schema, '{ link { '.implode(' ', array_keys($metadata)).' } }')->toArray();

    expect($result)->toBe(['data' => ['link' => $metadata]]);
});
