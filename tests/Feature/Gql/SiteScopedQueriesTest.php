<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sites;

beforeEach(function () {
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

afterEach(function () {
    app(Gql::class)->setActiveSchema();
});

it('limits the language argument to the sites the schema can read', function (string $languages, array $allowed, array $expected) {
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

it('limits localized under next to the sites the schema can read', function () {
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
