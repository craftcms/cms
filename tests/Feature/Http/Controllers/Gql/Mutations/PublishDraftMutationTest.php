<?php

declare(strict_types=1);

require_once __DIR__.'/GraphqlMutationTestHelpers.php';

use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

beforeEach(function (): void {
    actingAs(User::findOne());
    gqlDisablePublicToken();

    $this->fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Articles',
        sectionHandle: 'articles',
        entryTypeName: 'Article',
        entryTypeHandle: 'article',
    );

    gqlActivateFullAccessSchema();
});

it('publishes a draft with the publish draft mutation', function (): void {
    $entry = createGraphqlMutationEntry(
        section: $this->fixture['section'],
        entryType: $this->fixture['entryType'],
        title: 'Canonical Entry',
        slug: 'canonical-entry',
    );

    /** @var EntryElement $draft */
    $draft = app(Drafts::class)->createDraft(
        canonical: $entry,
        creatorId: User::findOne()->id,
        name: 'Publishable Draft',
        notes: 'Published via GraphQL',
    );

    $draft->title = 'Published Title';
    expect(Elements::saveElement($draft))->toBeTrue();

    graphQL(<<<GRAPHQL
mutation {
  publishDraft(id: {$draft->draftId})
}
GRAPHQL)
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json')
        ->assertJsonPath('data.publishDraft', (string) $entry->id);

    /** @var EntryElement $updatedEntry */
    $updatedEntry = EntryElement::find()->id($entry->id)->status(null)->one();

    expect($updatedEntry->title)->toBe('Published Title')
        ->and(EntryElement::find()->status(null)->draftId($draft->draftId)->one())->toBeNull();
});

it('keeps Matrix entries in order when publishing a nested entry draft', function (): void {
    $block = EntryType::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
    $owner = Entry::factory()
        ->forSection($this->fixture['section'])
        ->forEntryType($this->fixture['entryType'])
        ->withField('blocks', Matrix::class, ['entryTypes' => [$block->id]])
        ->createElementWithFields()->element;
    $owner->setFieldValue('blocks', [
        'new1' => ['type' => 'block', 'title' => 'First'],
        'new2' => ['type' => 'block', 'title' => 'Second'],
    ]);
    expect(Elements::saveElement($owner))->toBeTrue();
    gqlActivateFullAccessSchema();

    $ids = EntryElement::find()->ownerId($owner->id)->ids();
    expect($ids)->toHaveCount(2);
    travel(1)->minute();

    $draftId = graphQL("mutation { createDraft(id: {$ids[0]}) }")->assertOk()->json('data.createDraft');
    graphQL("mutation { publishDraft(id: $draftId) }")->assertJsonPath('data.publishDraft', (string) $ids[0]);

    expect(EntryElement::find()->ownerId($owner->id)->ids())->toBe($ids);
});
