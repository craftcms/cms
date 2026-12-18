<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;

it('only returns and counts linked entries the schema can query', function (bool $canQuerySecret) {
    Cms::config()->gql->enableCaching = false;

    $fullField = Field::factory()->create(['handle' => 'fullLink', 'type' => Link::class, 'settings' => ['types' => ['entry', 'url'], 'fullGraphqlData' => true]]);
    $stringField = Field::factory()->create(['handle' => 'stringLink', 'type' => Link::class, 'settings' => ['types' => ['entry', 'url'], 'fullGraphqlData' => false]]);
    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $fullField->uid]),
            new CustomField(config: ['fieldUid' => $stringField->uid]),
        ]))
        ->create(['handle' => 'article']);
    $news = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    $secretSection = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'secret']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $secret = EntryModel::factory()->forSection($secretSection)->forEntryType($entryType)->createElement(['title' => 'Secret']);
    $source = EntryModel::factory()->forSection($news)->forEntryType($entryType)->createElement(['title' => 'Public']);
    $source->setFieldValue('fullLink', ['type' => 'entry', 'value' => $secret->id]);
    $source->setFieldValue('stringLink', ['type' => 'entry', 'value' => $secret->id]);
    expect(Elements::saveElement($source))->toBeTrue();

    $scope = ["sections.$news->uid:read", 'sites.'.Sites::getPrimarySite()->uid.':read'];
    if ($canQuerySecret) {
        $scope[] = "sections.$secretSection->uid:read";
    }

    $gql = app(Gql::class);
    $gql->flushCaches();
    $result = $gql->executeQuery(
        new GqlSchema(['name' => 'Restricted', 'uid' => Str::uuid()->toString(), 'scope' => $scope]),
        '{ entries(section: "news") { _count(field: "fullLink") ... on article_Entry { fullLink { url elementTitle element { title } } stringLink } } }',
    );

    expect($result)->not->toHaveKey('errors');
    $entry = $result['data']['entries'][0];

    if ($canQuerySecret) {
        expect($entry['_count'])->toBe(1)
            ->and($entry['fullLink']['elementTitle'])->toBe('Secret')
            ->and($entry['fullLink']['element']['title'])->toBe('Secret')
            ->and($entry['stringLink'])->toBe($secret->getUrl());
    } else {
        expect($entry['_count'])->toBe(0)
            ->and($entry['fullLink'])->toBeNull()
            ->and($entry['stringLink'])->toBeNull();
    }
})->with([
    'schema can query the linked entry' => true,
    'schema can’t query the linked entry' => false,
]);
