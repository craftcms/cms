<?php

declare(strict_types=1);

require_once __DIR__.'/GraphqlMutationTestHelpers.php';

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Revisions;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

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

it('returns the selected user in a Users field after saving an entry on Solo', function () {
    Edition::set(Edition::Solo);
    $user = User::findOne();
    $field = Field::factory()->create(['handle' => 'reviewers', 'type' => Users::class]);
    $entryType = EntryType::factory()->withField($field)->create(['handle' => 'book']);
    Section::factory()->withEntryTypes($entryType)->create(['handle' => 'books']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    graphQL(<<<GRAPHQL
        mutation {
          save_books_book_Entry(title: "Book", reviewers: [{$user->id}]) {
            reviewers { id }
          }
        }
        GRAPHQL)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.save_books_book_Entry.reviewers', [['id' => (string) $user->id]]);
});

it('reports a missing entry when saving by ID', function () {
    graphQL('mutation { save_articles_article_Entry(id: 999999, title: "Updated") { id } }')
        ->assertJsonPath('errors.0.message', 'No such entry exists');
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

it('returns custom fields named drafts and revisions after saving an entry', function () {
    $field = Field::factory()->create(['handle' => 'drafts', 'type' => PlainText::class]);
    $table = Field::factory()->create(['handle' => 'revisions', 'type' => Table::class, 'settings' => [
        'columns' => ['col1' => ['heading' => 'Note', 'handle' => 'note', 'type' => 'singleline']],
    ]]);
    $entryType = EntryType::factory()->withFieldLayout(FieldLayout::factory()->withContentTab([
        new CustomField(config: ['fieldUid' => $field->uid]),
        new CustomField(config: ['fieldUid' => $table->uid]),
    ]))->create(['handle' => 'book']);
    Section::factory()->withEntryTypes($entryType)->create(['handle' => 'books']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    graphQL('mutation { saved: save_books_book_Entry(title: "Book", drafts: "Draft text", revisions: [{note: "First"}]) { drafts revisions { note } } }')
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.saved.drafts', 'Draft text')
        ->assertJsonPath('data.saved.revisions', [['note' => 'First']]);
});

it('merges overlapping draft selections on related entries in a mutation', function () {
    $entry = createGraphqlMutationEntry($this->channelFixture['section'], $this->channelFixture['entryType'], 'Original', 'original');
    $draft = Drafts::createDraft($entry, User::findOne()->id);
    $field = Field::factory()->create(['handle' => 'related', 'type' => Entries::class]);
    $entryType = EntryType::factory()->withField($field)->create(['handle' => 'book']);
    Section::factory()->withEntryTypes($entryType)->create(['handle' => 'books']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    graphQL(<<<GRAPHQL
        mutation {
          saved: save_books_book_Entry(title: "Book", related: [{$entry->id}]) {
            title: related { id }
            unrelated: related(relatedToEntries: {id: {$entry->id}}) { id }
            parent: related(id: -1) { id }
            actualParent: parent { id }
            related {
              ... on article_Entry { drafts { revisions { id } } }
              drafts { id }
            }
          }
        }
        GRAPHQL)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.saved.title', [['id' => (string) $entry->id]])
        ->assertJsonPath('data.saved.unrelated', [])
        ->assertJsonPath('data.saved.parent', [])
        ->assertJsonPath('data.saved.actualParent', null)
        ->assertJsonPath('data.saved.related.0.drafts.0.id', (string) $draft->id)
        ->assertJsonPath('data.saved.related.0.drafts.0.revisions', []);
});

it('loads drafts on the next entry in a mutation', function () {
    $entries = EntryModel::factory()->forSection($this->channelFixture['section'])->forEntryType($this->channelFixture['entryType']);
    $entry = $entries->createElement(['title' => 'Original', 'postDate' => now()->subDay()]);
    $next = $entries->createElement(['title' => 'Next', 'postDate' => now()->subDays(2)]);
    $nextDraft = Drafts::createDraft($next, User::findOne()->id);

    graphQL(<<<GRAPHQL
        mutation {
          saved: save_articles_article_Entry(id: {$entry->id}, title: "Updated") {
            next(section: "articles") { id drafts { id } none: drafts(id: -1) { id } }
          }
        }
        GRAPHQL)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.saved.next.id', (string) $next->id)
        ->assertJsonPath('data.saved.next.drafts', [['id' => (string) $nextDraft->id]])
        ->assertJsonPath('data.saved.next.none', []);
});

it('returns drafts and revisions of the saved entry', function (string $prefix) {
    $entry = createGraphqlMutationEntry($this->channelFixture['section'], $this->channelFixture['entryType'], 'Original', 'original');
    $draft = Drafts::createDraft($entry, User::findOne()->id);
    $revisionId = Revisions::createRevision($entry, force: true);

    $previousPrefix = GqlEntityRegistry::getPrefix();
    GqlEntityRegistry::setPrefix($prefix);
    try {
        $response = graphQL(<<<GRAPHQL
mutation {
  saved: save_articles_article_Entry(id: {$entry->id}, title: "Updated") {
    revisions: drafts { revisions { id } }
    ignored: drafts(orderBy: "invalid()") @skip(if: true) { id }
  }
  saved: save_articles_article_Entry(id: {$entry->id}, title: "Updated") {
    ...History
  }
}
fragment History on {$prefix}article_Entry {
  revisions: drafts { id }
  drafts: revisions { id }
  parent: drafts(id: -1) { id }
  actualParent: parent { id }
  title: revisions(id: -1) { id }
}
GRAPHQL);
    } finally {
        GqlEntityRegistry::setPrefix($previousPrefix ?? '');
    }

    expect($response->json('errors'))->toBeNull($response->getContent())
        ->and($response->json('data.saved.revisions.0.id'))->toBe((string) $draft->id)
        ->and($response->json('data.saved.revisions.0.revisions'))->toBeArray()
        ->and($response->json('data.saved.parent'))->toBe([])
        ->and($response->json('data.saved.actualParent'))->toBeNull()
        ->and($response->json('data.saved.title'))->toBe([])
        ->and($response->json('data.saved.drafts'))->toContain(['id' => (string) $revisionId]);
})->with(['', 'Test_']);

it('rejects Money arguments that aren’t a whole number of minor units', function (string $argument, array $variables, ?string $error, string $stored) {
    $field = Field::factory()->create(['handle' => 'price', 'type' => Money::class, 'settings' => ['currency' => 'USD']]);
    $entryType = EntryType::factory()->withField($field)->create(['handle' => 'product']);
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'products']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    $entry = createGraphqlMutationEntry($section, $entryType, 'Product', 'product');
    $entry->setFieldValue('price', 500);
    Elements::saveElement($entry);

    $declaration = $variables ? '($price: Money)' : '';
    $response = postJson(route('craft.graphql.api'), [
        'query' => "mutation$declaration { save_products_product_Entry(id: {$entry->id}, price: $argument) { id } }",
        'variables' => $variables,
    ], ['Accept' => 'application/graphql-response+json']);

    expect($response->json('errors.0.message'))->toBe($error)
        ->and(Entry::find()->id($entry->id)->one()->getFieldValue('price')->getAmount())->toBe($stored);
})->with([
    'fractional literal' => ['19.99', [], 'Money must be a whole number of the currency’s minor unit, such as cents.', '500'],
    'fraction lost in float conversion' => ['"19.0000000000000001"', [], 'Money must be a whole number of the currency’s minor unit, such as cents.', '500'],
    'fraction that underflows a float' => ['1e-400', [], 'Money must be a whole number of the currency’s minor unit, such as cents.', '500'],
    'below the integer range' => ['-9223372036854775809', [], 'Money must be a whole number of the currency’s minor unit, such as cents.', '500'],
    'fractional variable' => ['$price', ['price' => 19.99], 'Money must be a whole number of the currency’s minor unit, such as cents.', '500'],
    'whole float variable' => ['$price', ['price' => 1999.0], null, '1999'],
]);

it('keeps the attributes an address update leaves out', function () {
    $field = Field::factory()->create(['handle' => 'addresses', 'type' => Addresses::class]);
    $entryType = EntryType::factory()->withField($field)->create(['handle' => 'place']);
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'places']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    $entry = createGraphqlMutationEntry($section, $entryType, 'Office', 'office');

    graphQL(<<<GRAPHQL
mutation {
  save_places_place_Entry(id: {$entry->id}, addresses: [{
    title: "HQ", countryCode: "BE", addressLine1: "Veldstraat 1", locality: "Brussels", postalCode: "1000"
  }]) { id }
}
GRAPHQL)->assertOk()->assertJsonMissingPath('errors');

    $address = Address::find()->ownerId($entry->id)->fieldId($field->id)->one();

    graphQL(<<<GRAPHQL
mutation {
  save_places_place_Entry(id: {$entry->id}, addresses: [{id: {$address->id}, countryCode: "BE", locality: "Ghent"}]) { id }
}
GRAPHQL)->assertOk()->assertJsonMissingPath('errors');

    $address = Address::find()->id($address->id)->one();

    expect($address->locality)->toBe('Ghent')
        ->and($address->title)->toBe('HQ')
        ->and($address->addressLine1)->toBe('Veldstraat 1')
        ->and($address->postalCode)->toBe('1000');
});

it('saves addressLine3 from an address input', function () {
    $field = Field::factory()->create(['handle' => 'addresses', 'type' => Addresses::class]);
    $entryType = EntryType::factory()->withField($field)->create(['handle' => 'place']);
    $section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'places']);
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();
    gqlActivateFullAccessSchema();

    $entry = createGraphqlMutationEntry($section, $entryType, 'Office', 'office');

    graphQL(<<<GRAPHQL
mutation {
  save_places_place_Entry(id: {$entry->id}, addresses: [{
    title: "HQ", countryCode: "BE", addressLine1: "Veldstraat 1", addressLine3: "Building C", locality: "Brussels", postalCode: "1000"
  }]) { id }
}
GRAPHQL)->assertOk()->assertJsonMissingPath('errors');

    expect(Address::find()->ownerId($entry->id)->fieldId($field->id)->one()->addressLine3)->toBe('Building C');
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

it('saves a single’s own entry when its entry type is shared with another section', function () {
    $fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Homepage',
        sectionHandle: 'homepage',
        entryTypeName: 'Page',
        entryTypeHandle: 'page',
        sectionType: SectionType::Single,
    );
    $channel = Section::factory()->withEntryTypes($fixture['entryType'])->create(['handle' => 'pages']);
    Sections::refreshSections();

    $singleEntry = createGraphqlMutationEntry($fixture['section'], $fixture['entryType'], 'Homepage', 'homepage');
    $channelEntry = createGraphqlMutationEntry($channel, $fixture['entryType'], 'Other Page', 'other-page');

    gqlActivateFullAccessSchema();

    graphQL(<<<'GRAPHQL'
mutation {
  save_homepage_page_Entry(title: "Homepage Title") { id sectionHandle }
}
GRAPHQL)
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'save_homepage_page_Entry' => [
                    'id' => (string) $singleEntry->id,
                    'sectionHandle' => 'homepage',
                ],
            ],
        ]);

    expect(Entry::find()->id($channelEntry->id)->one()->title)->toBe('Other Page');
});

it('orders and limits structure relations independently in a mutation', function () {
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
    $child = saveEntryWithSlug($section, $fixture['entryType'], 'alpha', $siteIds, $target->id);
    saveEntryWithSlug($section, $fixture['entryType'], 'beta', $siteIds, $target->id);
    gqlActivateFullAccessSchema();

    graphQL(<<<GRAPHQL
        mutation {
          saved: save_pages_page_Entry(id: {$target->id}, title: "Updated") {
            children(orderBy: "title desc") { title }
            first: descendants(orderBy: "title asc", limit: 1) { title }
            last: descendants(orderBy: "title desc", limit: 1) { title }
          }
          child: save_pages_page_Entry(id: {$child->id}, title: "Child") {
            actual: parent { id children(limit: 1) { id } }
            both: parent { children(limit: 2) { id } }
            missing: parent(id: -1) { id }
          }
        }
        GRAPHQL)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.saved', [
            'children' => [['title' => 'beta'], ['title' => 'alpha']],
            'first' => [['title' => 'alpha']],
            'last' => [['title' => 'beta']],
        ])
        ->assertJsonPath('data.child.actual.id', (string) $target->id)
        ->assertJsonCount(1, 'data.child.actual.children')
        ->assertJsonCount(2, 'data.child.both.children')
        ->assertJsonPath('data.child.missing', null);

    $target->enabled = false;
    expect(Elements::saveElement($target))->toBeTrue();
    graphQL(<<<GRAPHQL
        mutation {
          child: save_pages_page_Entry(id: {$child->id}, title: "Child") {
            parent { id }
            live: parent(status: "live") { id }
          }
        }
        GRAPHQL)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.child', [
            'parent' => ['id' => (string) $target->id],
            'live' => null,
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

it('orders Matrix entries by the requested IDs before limiting mutation results', function () {
    $block = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $owner = EntryModel::factory()
        ->forSection($this->channelFixture['section'])
        ->forEntryType($this->channelFixture['entryType'])
        ->withField('blocks', Matrix::class, ['entryTypes' => [$block->id]])
        ->createElementWithFields()->element;
    $owner->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'First'],
        'new2' => ['type' => 'block', 'title' => 'Second'],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    gqlActivateFullAccessSchema();
    [$first, $second] = Entry::find()->ownerId($owner->id)->ids();

    graphQL(<<<GRAPHQL
        mutation {
          saved: save_articles_article_Entry(id: {$owner->id}, title: "Updated") {
            blocks(id: [$second, $first], fixedOrder: true, limit: 1) { ... on EntryInterface { title } }
          }
        }
        GRAPHQL)
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.saved.blocks', [['title' => 'Second']]);
});

function createGraphqlBlocksField(): Field
{
    $blockType = EntryType::factory()->create(['handle' => 'block']);

    return Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
}

it('rejects nested entries without a valid owner', function (string $mutation, string $message) {
    $blocks = createGraphqlBlocksField();
    Fields::refreshFields();
    EntryTypes::refreshEntryTypes();
    gqlActivateFullAccessSchema();

    $response = graphQL("mutation { save_blocksField_block_$mutation { id } }");
    expect(EntryModel::where('fieldId', $blocks->id)->count())->toBe(0);
    $response->assertJsonPath('errors.0.message', $message);
})->with([
    'unpublished draft' => ['Draft(title: "Block", asUnpublishedDraft: true)', 'Nested entries require an owner.'],
    'missing owner' => ['Entry(ownerId: 999999, title: "Block")', 'No such owner exists'],
]);

it('keeps the owner when updating a nested entry by ID', function () {
    $blocks = createGraphqlBlocksField();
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

    $id = $response->json('data.save_blocksField_block_Entry.id');
    graphQL(<<<GRAPHQL
mutation {
  save_blocksField_block_Entry(id: $id, title: "Updated") { title ownerId }
}
GRAPHQL)->assertJsonMissingPath('errors')
        ->assertJsonPath('data.save_blocksField_block_Entry.title', 'Updated')
        ->assertJsonPath('data.save_blocksField_block_Entry.ownerId', $owner->id);

    graphQL("mutation { save_blocksField_block_Entry(id: $id, ownerId: 999999) { id } }")
        ->assertJsonPath('errors.0.message', 'No such owner exists');

    $draft = graphQL(<<<GRAPHQL
mutation {
  save_blocksField_block_Draft(ownerId: {$owner->id}, title: "Draft", asUnpublishedDraft: true) { id }
}
GRAPHQL)->assertJsonMissingPath('errors');

    expect(Entry::find()->ownerId($owner->id)->fieldId($blocks->id)->drafts()->status(null)->ids())
        ->toBe([(int) $draft->json('data.save_blocksField_block_Draft.id')]);
});
