<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Models\Field;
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
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;

beforeEach(function () {
    Cms::config()->gql->enableCaching = false;

    $fullField = Field::factory()->create(['handle' => 'fullLink', 'type' => Link::class, 'settings' => ['types' => ['entry', 'url'], 'fullGraphqlData' => true]]);
    $stringField = Field::factory()->create(['handle' => 'stringLink', 'type' => Link::class, 'settings' => ['types' => ['entry', 'url'], 'fullGraphqlData' => false]]);
    $draftsField = Field::factory()->create(['handle' => 'draftsLink', 'type' => Link::class, 'settings' => ['types' => ['entry', 'url']]]);
    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $fullField->uid]),
            new CustomField(config: ['fieldUid' => $stringField->uid]),
            new CustomField(config: ['fieldUid' => $draftsField->uid, 'handle' => 'drafts']),
        ]))
        ->create(['handle' => 'article']);
    $this->news = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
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
 * Links the `news` entry to a value and queries it with a schema that can read `news` in the primary site, plus the
 * given scope.
 *
 * @param  string[]  $scope
 * @return array<string, mixed>
 */
function queryLinkingEntry(Entry $source, int|string $value, array $scope): array
{
    foreach (['fullLink', 'stringLink', 'drafts'] as $handle) {
        $source->setFieldValue($handle, ['type' => 'entry', 'value' => $value]);
    }
    expect(Elements::saveElement($source))->toBeTrue();

    $section = Section::query()->where('handle', 'news')->firstOrFail();
    $gql = app(Gql::class);
    $gql->flushCaches();
    $result = $gql->executeQuery(
        new GqlSchema(['name' => 'Restricted', 'uid' => Str::uuid()->toString(), 'scope' => [
            "sections.$section->uid:read",
            'sites.'.Sites::getPrimarySite()->uid.':read',
            ...$scope,
        ]]),
        '{ entries(section: "news") { _count(field: "fullLink") draftCount: _count(field: "drafts") linkCount: _count(field: "article:drafts") ... on article_Entry { fullLink { url elementTitle element { title } } stringLink } } }',
    );

    expect($result)->not->toHaveKey('errors');

    return $result['data']['entries'][0];
}

it('only returns and counts linked entries in sections the schema can query', function (bool $canQuerySecret) {
    $entry = queryLinkingEntry($this->source, $this->secret->id, $canQuerySecret ? ["sections.{$this->secretSection->uid}:read"] : []);

    if ($canQuerySecret) {
        expect($entry['_count'])->toBe(1)
            ->and($entry['linkCount'])->toBe(1)
            ->and($entry['fullLink']['elementTitle'])->toBe('Secret')
            ->and($entry['fullLink']['element']['title'])->toBe('Secret')
            ->and($entry['stringLink'])->toBe($this->secret->getUrl());
    } else {
        expect($entry['_count'])->toBe(0)
            ->and($entry['linkCount'])->toBe(0)
            ->and($entry['fullLink'])->toBeNull()
            ->and($entry['stringLink'])->toBeNull();
    }

    // Element types resolve `drafts` before the Link field with that handle
    expect($entry['draftCount'])->toBe(0);
})->with([
    'schema can query the linked entry' => true,
    'schema can’t query the linked entry' => false,
]);

it('only returns and counts linked entries the schema can query in their state or site', function (Closure $link, string $scope) {
    $secretScope = "sections.{$this->secretSection->uid}:read";
    $value = $link->call($this);

    foreach ([false, true] as $hasScope) {
        $entry = queryLinkingEntry($this->source, $value, $hasScope ? [$secretScope, $scope === 'site' ? "sites.{$this->otherSite->uid}:read" : $scope] : [$secretScope]);

        if ($hasScope) {
            expect($entry['_count'])->toBe(1)
                ->and($entry['fullLink']['elementTitle'])->toBe('Secret');
        } else {
            expect($entry['_count'])->toBe(0)
                ->and($entry['fullLink'])->toBeNull()
                ->and($entry['stringLink'])->toBeNull();
        }
    }
})->with([
    'disabled entry' => [function () {
        $this->secret->enabled = false;
        expect(Elements::saveElement($this->secret))->toBeTrue();

        return $this->secret->id;
    }, 'elements.inactive:read'],
    'draft' => [fn () => Drafts::createDraft($this->secret, User::findOne()->id)->id, 'elements.drafts:read'],
    'entry in another site' => [function () {
        $this->secret->setEnabledForSite([$this->secret->siteId => true, $this->otherSite->id => true]);
        expect(Elements::saveElement($this->secret))->toBeTrue();

        return sprintf('{entry:%s@%s:url}', $this->secret->id, $this->otherSite->id);
    }, 'site'],
]);
