<?php

declare(strict_types=1);

require_once __DIR__.'/GraphqlMutationTestHelpers.php';

use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Data\GqlToken;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;

beforeEach(function (): void {
    gqlDisablePublicToken();

    $this->fixture = createGraphqlMutationSectionFixture(
        sectionName: 'Articles',
        sectionHandle: 'articles',
        entryTypeName: 'Article',
        entryTypeHandle: 'article',
    );

    $schema = new GqlSchema(['name' => 'Front end', 'scope' => GqlHelper::createFullAccessSchema()->scope]);
    Gql::saveSchema($schema);
    Gql::saveToken(new GqlToken(['name' => 'Front end', 'schemaId' => $schema->id, 'accessToken' => 'front-end', 'enabled' => true]));
});

it('creates a draft with the create draft mutation', function (): void {
    $entry = createGraphqlMutationEntry(
        section: $this->fixture['section'],
        entryType: $this->fixture['entryType'],
        title: 'Canonical Entry',
        slug: 'canonical-entry',
    );
    $author = UserModel::factory()->createElement();
    $entry->setAuthor($author);
    expect(Elements::saveElement($entry))->toBeTrue();
    $creatorId = User::find()->admin()->one()->id;
    $this->assertGuest();

    $response = graphQL(<<<GRAPHQL
mutation {
  createDraft(id: {$entry->id}, creatorId: $creatorId, name: "API Draft", notes: "Mutation notes")
}
GRAPHQL, ['Authorization' => 'Bearer front-end'])
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json');

    $draftId = (int) $response->json('data.createDraft');

    /** @var EntryElement $draft */
    $draft = EntryElement::find()
        ->status(null)
        ->draftId($draftId)
        ->one();

    expect($draft)->not->toBeNull()
        ->and($draft->draftCreatorId)->toBe($creatorId)
        ->and($draft->getAuthorIds())->toBe([$author->id])
        ->and($draft->draftName)->toBe('API Draft')
        ->and($draft->draftNotes)->toBe('Mutation notes');
});
