<?php

declare(strict_types=1);

require_once __DIR__.'/GraphqlMutationTestHelpers.php';

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(User::findOne());
    gqlDisablePublicToken();

    $this->channelFixture = createGraphqlMutationSectionFixture(
        sectionName: 'Articles',
        sectionHandle: 'articles',
        entryTypeName: 'Article',
        entryTypeHandle: 'article',
    );

    gqlActivateFullAccessSchema();
});

it('creates a channel entry with the save entry mutation', function () {
    graphQL(<<<'GRAPHQL'
mutation {
  save_articles_article_Entry(title: "Mutation Entry", slug: "mutation-entry") {
    title
    slug
    sectionHandle
  }
}
GRAPHQL)
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json')
        ->assertExactJson([
            'data' => [
                'save_articles_article_Entry' => [
                    'title' => 'Mutation Entry',
                    'slug' => 'mutation-entry',
                    'sectionHandle' => 'articles',
                ],
            ],
        ]);
});

it('updates an existing channel entry with the save entry mutation', function () {
    $entry = createGraphqlMutationEntry(
        section: $this->channelFixture['section'],
        entryType: $this->channelFixture['entryType'],
        title: 'Original Title',
        slug: 'original-title',
    );

    graphQL(<<<GRAPHQL
mutation {
  save_articles_article_Entry(id: {$entry->id}, title: "Updated Title", slug: "updated-title") {
    title
    slug
    sectionHandle
  }
}
GRAPHQL)
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json')
        ->assertExactJson([
            'data' => [
                'save_articles_article_Entry' => [
                    'title' => 'Updated Title',
                    'slug' => 'updated-title',
                    'sectionHandle' => 'articles',
                ],
            ],
        ]);
});

it('saves a single entry with the single-section mutation', function () {
    $fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Homepage',
        sectionHandle: 'homepage',
        entryTypeName: 'Homepage',
        entryTypeHandle: 'homepage',
        sectionType: SectionType::Single,
    );

    createGraphqlMutationEntry(
        section: $fixture['section'],
        entryType: $fixture['entryType'],
        title: 'Existing Homepage',
        slug: 'existing-homepage',
    );

    gqlActivateFullAccessSchema();

    graphQL(<<<'GRAPHQL'
mutation {
  save_homepage_homepage_Entry(title: "Homepage Title", slug: "homepage-title") {
    title
    slug
    sectionHandle
  }
}
GRAPHQL)
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json')
        ->assertExactJson([
            'data' => [
                'save_homepage_homepage_Entry' => [
                    'title' => 'Homepage Title',
                    'slug' => 'homepage-title',
                    'sectionHandle' => 'homepage',
                ],
            ],
        ]);
});

it('places a new structure entry with the save entry mutation', function (string $argument, array $expectedTree) {
    $fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Pages',
        sectionHandle: 'pages',
        entryTypeName: 'Page',
        entryTypeHandle: 'page',
        sectionType: SectionType::Structure,
    );
    Sections::refreshSections();
    $section = Sections::getSectionById($fixture['section']->id);
    $siteIds = [Sites::getPrimarySite()->id];

    $target = saveEntryWithSlug($section, $fixture['entryType'], 'target', $siteIds);
    saveEntryWithSlug($section, $fixture['entryType'], 'child', $siteIds, $target->id);
    saveEntryWithSlug($section, $fixture['entryType'], 'other', $siteIds);

    gqlActivateFullAccessSchema();

    graphQL(<<<GRAPHQL
mutation {
  save_pages_page_Entry(title: "New", slug: "new", {$argument}: "{$target->id}") {
    slug
  }
}
GRAPHQL)
        ->assertOk()
        ->assertExactJson(['data' => ['save_pages_page_Entry' => ['slug' => 'new']]]);

    $tree = array_map(
        fn (Entry $entry) => "$entry->slug:$entry->level",
        Entry::find()->sectionId($section->id)->status(null)->orderBy('lft')->all(),
    );

    expect($tree)->toBe($expectedTree);
})->with([
    'prependTo' => ['prependTo', ['target:1', 'new:2', 'child:2', 'other:1']],
    'appendTo' => ['appendTo', ['target:1', 'child:2', 'new:2', 'other:1']],
    'insertBefore' => ['insertBefore', ['new:1', 'target:1', 'child:2', 'other:1']],
    'insertAfter' => ['insertAfter', ['target:1', 'child:2', 'new:1', 'other:1']],
]);

it('rejects a structure target ID that isn’t an integer', function () {
    $fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Pages',
        sectionHandle: 'pages',
        entryTypeName: 'Page',
        entryTypeHandle: 'page',
        sectionType: SectionType::Structure,
    );
    Sections::refreshSections();
    $section = Sections::getSectionById($fixture['section']->id);
    $target = saveEntryWithSlug($section, $fixture['entryType'], 'target', [Sites::getPrimarySite()->id]);

    gqlActivateFullAccessSchema();

    $response = graphQL(<<<GRAPHQL
mutation {
  save_pages_page_Entry(title: "New", slug: "new", prependTo: "{$target->id}junk") {
    slug
  }
}
GRAPHQL)->assertOk();

    expect($response->json('errors.0.message'))->toBe('Unable to move element in a structure')
        ->and(Entry::find()->slug('new')->status(null)->one()->level)->toBe(1);
});

it('creates a nested entry for an owner with the save entry mutation', function () {
    $blockType = EntryType::factory()->create(['handle' => 'block']);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $ownerType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $blocks->uid])]))
        ->create(['handle' => 'post']);
    $section = Section::factory()->withEntryTypes($ownerType)->create(['handle' => 'posts']);
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();

    $owner = EntryModel::factory()->forSection($section)->forEntryType($ownerType)->createElement(['title' => 'Owner']);

    gqlActivateFullAccessSchema();

    $response = graphQL(<<<GRAPHQL
mutation {
  save_blocksField_block_Entry(ownerId: {$owner->id}, title: "Block") {
    id
    ownerId
  }
}
GRAPHQL)->assertOk();

    expect($response->json('data.save_blocksField_block_Entry.ownerId'))->toBe($owner->id)
        ->and(Entry::find()->ownerId($owner->id)->fieldId($blocks->id)->status(null)->ids())
        ->toBe([(int) $response->json('data.save_blocksField_block_Entry.id')]);
});
