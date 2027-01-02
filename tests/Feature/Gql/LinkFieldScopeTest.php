<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table as DbTable;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Cms::config()->gql->enableCaching = false;

    $types = ['entry', 'asset', 'url'];
    $fullField = Field::factory()->create(['handle' => 'fullLink', 'type' => Link::class, 'settings' => ['types' => $types, 'fullGraphqlData' => true]]);
    $stringField = Field::factory()->create(['handle' => 'stringLink', 'type' => Link::class, 'settings' => ['types' => $types, 'fullGraphqlData' => false]]);
    $draftsField = Field::factory()->create(['handle' => 'draftsLink', 'type' => Link::class, 'settings' => ['types' => $types]]);
    // Links can keep types that were removed from their field
    $urlField = Field::factory()->create(['handle' => 'urlLink', 'type' => Link::class, 'settings' => ['types' => ['url'], 'fullGraphqlData' => true]]);
    $tableField = Field::factory()->create(['handle' => 'links', 'type' => Table::class, 'settings' => [
        'columns' => ['col1' => ['heading' => 'Link', 'handle' => 'link', 'type' => 'link', 'types' => $types]],
    ]]);
    $this->blockType = EntryType::factory()->create(['handle' => 'block']);
    $this->matrixField = Field::factory()->create(['handle' => 'blocks', 'type' => Matrix::class, 'settings' => ['entryTypes' => [$this->blockType->id]]]);

    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $fullField->uid]),
            new CustomField(config: ['fieldUid' => $stringField->uid]),
            new CustomField(config: ['fieldUid' => $draftsField->uid, 'handle' => 'drafts']),
            new CustomField(config: ['fieldUid' => $urlField->uid]),
            new CustomField(config: ['fieldUid' => $tableField->uid]),
            new CustomField(config: ['fieldUid' => $this->matrixField->uid]),
        ]))
        ->create(['handle' => 'article']);
    // Another entry type that shares the Link field
    $otherType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $fullField->uid])]))
        ->create(['handle' => 'other']);
    $this->news = Section::factory()->withEntryTypes($entryType, $otherType, $this->blockType)->create(['handle' => 'news']);
    $this->secretSection = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'secret']);

    $this->otherSite = Site::factory()->create(['handle' => 'other']);
    Sites::refreshSites();
    SectionSiteSettings::factory()->create(['sectionId' => $this->secretSection->id, 'siteId' => $this->otherSite->id, 'hasUrls' => true]);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $this->secret = EntryModel::factory()->forSection($this->secretSection)->forEntryType($entryType)->createElement(['title' => 'Secret']);
    $this->source = EntryModel::factory()->forSection($this->news)->forEntryType($entryType)->createElement(['title' => 'Public']);
});

/**
 * Links the `news` entry to an element and queries it with a schema that can read `news` in the primary site, plus
 * the given scope.
 *
 * @param  array{type: string, value: int|string}  $link
 * @param  string[]  $scope
 * @return array<string, mixed>
 */
function queryLinkingEntry(Entry $source, array $link, array $scope): array
{
    foreach (['fullLink', 'stringLink', 'drafts', 'urlLink'] as $handle) {
        $source->setFieldValue($handle, $link);
    }
    $source->setFieldValue('links', [['col1' => $link]]);
    // Skip validation, which rejects new links of types the field no longer allows
    expect(Elements::saveElement($source, false))->toBeTrue();

    $section = Section::query()->where('handle', 'news')->firstOrFail();
    $gql = app(Gql::class);
    $gql->flushCaches();
    $result = $gql->executeQuery(
        new GqlSchema(['name' => 'Restricted', 'uid' => Str::uuid()->toString(), 'scope' => [
            "sections.$section->uid:read",
            'sites.'.Sites::getPrimarySite()->uid.':read',
            ...$scope,
        ]]),
        <<<'GQL'
        {
          entries(section: "news", title: "Public") {
            _count(field: "fullLink")
            draftCount: _count(field: "drafts")
            prefixedCount: _count(field: "article:drafts")
            sharedCount: _count(field: "other:fullLink")
            ... on article_Entry {
              fullLink { url elementTitle element { title } }
              stringLink
              urlLink { elementTitle }
              links { link { elementTitle } }
            }
          }
        }
        GQL,
    );

    expect($result)->not->toHaveKey('errors');

    return $result['data']['entries'][0];
}

it('only returns and counts linked elements the schema can query', function (array $link, array $deniedScope, array $allowedScope) {
    [$value, $title] = $link;

    $entry = queryLinkingEntry($this->source, $value, $deniedScope);
    expect($entry['_count'])->toBe(0)
        ->and($entry['prefixedCount'])->toBe(0)
        ->and($entry['sharedCount'])->toBe(0)
        ->and($entry['fullLink'])->toBeNull()
        ->and($entry['stringLink'])->toBeNull()
        ->and($entry['urlLink'])->toBeNull()
        ->and($entry['links'][0]['link'])->toBeNull()
        // Element types resolve `drafts` before the Link field with that handle
        ->and($entry['draftCount'])->toBe(0);

    $entry = queryLinkingEntry($this->source, $value, $allowedScope);
    expect($entry['_count'])->toBe(1)
        ->and($entry['prefixedCount'])->toBe(1)
        ->and($entry['sharedCount'])->toBe(1)
        ->and($entry['fullLink']['elementTitle'])->toBe($title)
        ->and($entry['fullLink']['element']['title'])->toBe($title)
        ->and($entry['stringLink'])->not->toBeNull()
        ->and($entry['urlLink']['elementTitle'])->toBe($title)
        ->and($entry['links'][0]['link']['elementTitle'])->toBe($title)
        ->and($entry['draftCount'])->toBe(0);
})->with([
    'entry in another section' => [
        fn (): array => [['type' => 'entry', 'value' => $this->secret->id], 'Secret'],
        [],
        fn (): array => ["sections.{$this->secretSection->uid}:read"],
    ],
    'disabled entry' => [
        function () {
            $this->secret->enabled = false;
            expect(Elements::saveElement($this->secret))->toBeTrue();

            return [['type' => 'entry', 'value' => $this->secret->id], 'Secret'];
        },
        fn (): array => ["sections.{$this->secretSection->uid}:read"],
        fn (): array => ["sections.{$this->secretSection->uid}:read", 'elements.inactive:read'],
    ],
    'draft' => [
        fn (): array => [['type' => 'entry', 'value' => Drafts::createDraft($this->secret, User::findOne()->id)->id], 'Secret'],
        fn (): array => ["sections.{$this->secretSection->uid}:read"],
        fn (): array => ["sections.{$this->secretSection->uid}:read", 'elements.drafts:read'],
    ],
    'entry in another site' => [
        function () {
            $this->secret->setEnabledForSite([$this->secret->siteId => true, $this->otherSite->id => true]);
            expect(Elements::saveElement($this->secret))->toBeTrue();

            return [['type' => 'entry', 'value' => sprintf('{entry:%s@%s:url}', $this->secret->id, $this->otherSite->id)], 'Secret'];
        },
        fn (): array => ["sections.{$this->secretSection->uid}:read"],
        fn (): array => ["sections.{$this->secretSection->uid}:read", "sites.{$this->otherSite->uid}:read"],
    ],
    'nested entry' => [
        function () {
            $nested = EntryModel::factory()
                ->forSection($this->news)
                ->forEntryType($this->blockType)
                ->create(['fieldId' => $this->matrixField->id, 'primaryOwnerId' => $this->source->id]);
            DB::table(DbTable::ENTRIES)->where('id', $nested->id)->update(['sectionId' => null]);
            DB::table(DbTable::ELEMENTS_OWNERS)->insert(['elementId' => $nested->id, 'ownerId' => $this->source->id, 'sortOrder' => 1]);

            return [['type' => 'entry', 'value' => $nested->id], Entry::find()->id($nested->id)->status(null)->one()->title];
        },
        [],
        fn (): array => ["nestedentryfields.{$this->matrixField->uid}:read"],
    ],
    'asset in another volume' => [
        function () {
            $this->asset = AssetModel::factory()->createElement();

            return [['type' => 'asset', 'value' => $this->asset->id], $this->asset->title];
        },
        [],
        fn (): array => ['volumes.'.Volumes::getVolumeById($this->asset->volumeId)->uid.':read'],
    ],
]);
