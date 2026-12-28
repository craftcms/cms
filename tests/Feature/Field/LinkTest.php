<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\LinkTypes;
use CraftCms\Cms\Field\LinkTypes\Phone;
use CraftCms\Cms\Gql\Types\Generators\LinkDataType;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;

it('opens an entry without turning an unavailable link into a URL', function () {
    $value = ['type' => 'tel', 'value' => 'tel:5551234', 'label' => 'Call'];
    $entry = Entry::factory()
        ->withField('contact', Link::class, ['types' => ['url', 'tel'], 'showLabelField' => true], value: $value)
        ->createElementWithFields()->element;

    app(LinkTypes::class)->remove(Phone::class);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();
    $this->actingAs(User::findOne())->get($entry->getCpEditUrl())->assertOk();

    $link = $entry::find()->id($entry->id)->one()->contact;
    expect($link->getUrl())->toBe('')
        ->and($link->serialize())->toEqual($value);
});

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
