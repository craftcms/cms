<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Cms::config()->gql->enableCaching = false;

    $entryType = EntryType::factory()->create(['handle' => 'article']);
    $this->section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    EntryTypes::refreshEntryTypes();

    $this->permissions = [
        "viewEntries:{$this->section->uid}",
        "viewPeerEntries:{$this->section->uid}",
        "saveEntries:{$this->section->uid}",
        "savePeerEntries:{$this->section->uid}",
    ];
    $this->user = UserModel::factory()->withPermissions($this->permissions)->createElement(['admin' => false]);
    $this->peer = UserModel::factory()->createElement(['admin' => false]);

    $this->entry = EntryModel::factory()->forSection($this->section)->forEntryType($entryType)->createElement(['title' => 'Peer entry']);
    $this->entry->setAuthorIds([$this->peer->id]);
    Elements::saveElement($this->entry);

    actingAs(UserModel::findOrFail($this->user->id));
});

/** @return array<string, mixed> */
function executeAsAuthor(User $user, string $query): array
{
    $gql = app(Gql::class);
    $gql->flushCaches();

    return $gql->executeQuery($gql->getSchemaForUser($user), $query);
}

function authorIdsOf(Entry $entry): array
{
    return entryQuery()->id($entry->id)->status(null)->one()->getAuthorIds();
}

it('only lets authenticated users change a peer entry’s authors with permission', function (string $arguments): void {
    $mutation = "mutation { save_news_article_Entry(id: {$this->entry->id}, $arguments) { id } }";

    expect(executeAsAuthor($this->user, $mutation)['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(authorIdsOf($this->entry))->toBe([$this->peer->id]);

    app(UserPermissions::class)->saveUserPermissions($this->user->id, [
        ...$this->permissions,
        "changeAuthorForPeerEntries:{$this->section->uid}",
    ]);

    expect(executeAsAuthor($this->user, $mutation))->not->toHaveKey('errors')
        ->and(authorIdsOf($this->entry))->not->toBe([$this->peer->id]);
})->with([
    'authorId' => fn () => "authorId: {$this->user->id}",
    'authorIds' => fn () => "authorIds: [{$this->peer->id}, {$this->user->id}]",
]);

it('still lets authenticated users save a peer entry without changing its authors', function (): void {
    $mutation = "mutation { save_news_article_Entry(id: {$this->entry->id}, title: \"Renamed\", authorId: {$this->peer->id}) { title } }";

    expect(executeAsAuthor($this->user, $mutation)['data']['save_news_article_Entry']['title'])->toBe('Renamed')
        ->and(authorIdsOf($this->entry))->toBe([$this->peer->id]);
});

it('lets authenticated users change the authors of their own entries', function (): void {
    $this->entry->setAuthorIds([$this->user->id, $this->peer->id]);
    Elements::saveElement($this->entry);

    $mutation = "mutation { save_news_article_Entry(id: {$this->entry->id}, authorIds: [{$this->peer->id}]) { id } }";

    expect(executeAsAuthor($this->user, $mutation))->not->toHaveKey('errors')
        ->and(authorIdsOf($this->entry))->toBe([$this->peer->id]);
});
