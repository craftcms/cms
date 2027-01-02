<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;

beforeEach(function (): void {
    $this->primarySite = Site::first();
    // Two sites with the same language, so a schema can allow one and not the other
    $this->siteB = Site::factory()->create(['language' => 'nl']);
    $this->siteC = Site::factory()->create(['language' => 'nl']);
    Sites::refreshSites();

    // GraphQL type names come from these handles, so they can't use the factories' hyphenated slugs
    $entryType = EntryType::factory()->create(['handle' => 'siteScopedArticle']);
    $this->section = Section::factory()
        ->withEntryTypes($entryType)
        ->withSites($this->siteB, $this->siteC)
        ->create(['handle' => 'siteScopedNews', 'propagationMethod' => PropagationMethod::Custom]);
    EntryTypes::refreshEntryTypes();

    foreach (range(1, 2) as $i) {
        EntryModel::factory()
            ->forSection($this->section)
            ->forEntryType($entryType)
            ->enabledForSites($this->siteB, $this->siteC)
            ->createElement();
    }

    $this->query = function (string $query, Site ...$sites): array {
        $schema = new GqlSchema([
            'scope' => [
                "sections.{$this->section->uid}:read",
                ...array_map(fn (Site $site) => "sites.$site->uid:read", $sites),
            ],
        ]);

        $gql = app(Gql::class);
        $gql->flushCaches();
        $gql->setActiveSchema($schema);
        $response = $gql->executeQuery($schema, $query);

        expect($response)->not->toHaveKey('errors');

        return $response['data'];
    };
});

afterEach(function (): void {
    app(Gql::class)->setActiveSchema();
});

it('limits the language argument to the sites the schema can read', function (string $languages, array $allowed, array $expected): void {
    $allowedSites = array_map(fn (string $prop) => $this->{$prop}, $allowed);
    $expectedHandles = array_map(fn (string $prop) => $this->{$prop}->handle, $expected);

    $data = ($this->query)(
        "{ entries(section: \"{$this->section->handle}\", language: $languages) { siteHandle } entryCount(section: \"{$this->section->handle}\", language: $languages) }",
        ...$allowedSites,
    );

    expect(array_unique(array_column($data['entries'], 'siteHandle')))->toEqualCanonicalizing($expectedHandles)
        ->and($data['entryCount'])->toBe(count($expectedHandles) * 2);
})->with([
    'excludes a disallowed site with the same language' => ['["nl"]', ['primarySite', 'siteB'], ['siteB']],
    'no allowed site has the language' => ['["nl"]', ['primarySite'], []],
    'not only negates within allowed sites' => ['["not", "nl"]', ['primarySite', 'siteB'], ['primarySite']],
    'not excludes a disallowed site that it would otherwise match' => ['["not", "en-US"]', ['primarySite', 'siteB'], ['siteB']],
    'every allowed site with the language' => ['["nl"]', ['primarySite', 'siteB', 'siteC'], ['siteB', 'siteC']],
]);

it('limits localized under next to the sites the schema can read', function (): void {
    $query = "{ entries(section: \"{$this->section->handle}\") { next { localized { siteHandle prev { siteHandle } next { siteHandle } } } } }";
    $localized = fn (Site ...$sites) => ($this->query)($query, ...$sites)['entries'][0]['next']['localized'];

    // Control: with every site in scope, the other two sites' copies come back
    expect(array_column($localized($this->primarySite, $this->siteB, $this->siteC), 'siteHandle'))
        ->toEqualCanonicalizing([$this->siteB->handle, $this->siteC->handle]);

    // The excluded site's copy can't be reached through the allowed copy's prev/next either
    expect($localized($this->primarySite, $this->siteB))->toBe([
        ['siteHandle' => $this->siteB->handle, 'prev' => null, 'next' => null],
    ])->and($localized($this->primarySite))->toBe([]);
});

it('limits the language argument on eager-loaded relation fields to the sites the schema can read', function (): void {
    // The source entry and the entry it relates to are both in the primary site
    $related = Field::factory()->create(['handle' => 'siteScopedRelated', 'type' => Entries::class]);
    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $related->uid])]))
        ->create(['handle' => 'siteScopedLinker']);
    $section = Section::factory()
        ->withEntryTypes($entryType)
        ->withSites($this->primarySite)
        ->create(['handle' => 'siteScopedLinks']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $target = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Target']);
    $source = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement(['title' => 'Source']);
    $source->setFieldValue('siteScopedRelated', [$target->id]);
    Elements::saveElement($source);

    $schema = new GqlSchema([
        'scope' => ["sections.$section->uid:read", "sites.{$this->primarySite->uid}:read"],
    ]);
    $relatedTitles = function (string $language) use ($schema): array {
        $gql = app(Gql::class);
        $gql->flushCaches();
        $gql->setActiveSchema($schema);
        $response = $gql->executeQuery($schema, "{ entries(section: \"siteScopedLinks\", title: \"Source\") { ... on siteScopedLinker_Entry { siteScopedRelated(language: [\"$language\"]) { title } } } }");

        expect($response)->not->toHaveKey('errors');

        return array_column($response['data']['entries'][0]['siteScopedRelated'], 'title');
    };

    // Control: the source's own language matches the related entry
    expect($relatedTitles($this->primarySite->language))->toBe(['Target'])
        // No allowed site has this language, so nothing comes back, rather than the source site's entries
        ->and($relatedTitles('nl'))->toBe([]);
});
