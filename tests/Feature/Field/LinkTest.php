<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\LinkTypes;
use CraftCms\Cms\Field\LinkTypes\Phone;
use CraftCms\Cms\Gql\Types\Generators\LinkDataType;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;

it('keeps an unavailable link when saving other changes to an entry', function () {
    $value = ['type' => 'tel', 'value' => 'tel:5551234', 'label' => 'Call'];
    $entry = Entry::factory()
        ->withField('contact', Link::class, ['types' => ['url', 'tel'], 'showLabelField' => true], value: $value)
        ->createElementWithFields()->element;

    app(LinkTypes::class)->remove(Phone::class);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();
    $this->actingAs(User::findOne())->get($entry->getCpEditUrl())->assertOk();

    $entry = $entry::find()->id($entry->id)->one();
    expect($entry->contact->getUrl())->toBe('');

    $field = $entry->getFieldLayout()->getFieldByHandle('contact');
    $picker = $field->uiControl(new FieldContext('contact', $entry->contact, $entry));
    $entry->setFieldValueFromRequest('contact', $picker->getValue());
    $entry->title = 'Updated title';

    expect(Elements::saveElement($entry))->toBeTrue();

    $site = Site::factory()->create();
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $entry->sectionId, 'siteId' => $site->id]);
    Sections::refreshSections();

    $entry = $entry::find()->id($entry->id)->one();
    $entry->title = 'Title on both sites';
    expect(Elements::saveElement($entry, crossSiteValidate: true))->toBeTrue()
        ->and($entry::find()->id($entry->id)->siteId($site->id)->one()->contact->serialize())->toEqual($value);

    new ResaveElements($entry::class, ['id' => $entry->id], set: 'title', to: '=Resaved title')->handle();
    $resaved = $entry::find()->id($entry->id)->one();
    expect($resaved->title)->toBe('Resaved title')
        ->and($resaved->contact->serialize())->toEqual($value);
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
        'fields' => ['link' => ['type' => LinkDataType::generateType($field), 'resolve' => fn (): ?LinkData => $link]],
    ])]);

    $result = GraphQL::executeQuery($schema, '{ link { '.implode(' ', array_keys($metadata)).' } }')->toArray();

    expect($result)->toBe(['data' => ['link' => $metadata]]);
});
