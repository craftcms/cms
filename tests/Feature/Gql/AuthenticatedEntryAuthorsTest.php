<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Cms::config()->gql->enableCaching = false;

    $blockType = EntryType::factory()->create(['handle' => 'block']);
    $blocks = Field::factory()->create([
        'handle' => 'blocks',
        'type' => Matrix::class,
        'settings' => ['entryTypes' => [$blockType->id]],
    ]);
    $entryType = EntryType::factory()
        ->withFieldLayout(FieldLayout::factory()->withContentTab([new CustomField(config: ['fieldUid' => $blocks->uid])]))
        ->create(['handle' => 'article']);
    $this->section = Section::factory()->withEntryTypes($entryType)->create(['handle' => 'news']);
    Fields::refreshFields();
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
    'authorId' => fn (): string => "authorId: {$this->user->id}",
    'authorIds' => fn (): string => "authorIds: [{$this->peer->id}, {$this->user->id}]",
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

it('refuses author changes on drafts before saving anything, and publishing keeps the entry’s authors', function (): void {
    // A nested block that belongs to the entry, which a draft edit would copy into a nested draft
    expect(executeAsAuthor($this->user, "mutation { save_news_article_Entry(id: {$this->entry->id}, blocks: { sortOrder: [\"new:1\"], entries: [{ block: { id: \"new:1\", title: \"Block\" } }] }) { id } }"))
        ->not->toHaveKey('errors');
    $blockId = entryQuery()->ownerId($this->entry->id)->status(null)->one()->id;

    $draftId = (int) executeAsAuthor($this->user, "mutation { createDraft(id: {$this->entry->id}) }")['data']['createDraft'];
    $elementCount = DB::table(Table::ELEMENTS)->count();

    $mutation = "mutation { save_news_article_Draft(draftId: $draftId, authorId: {$this->user->id}, blocks: { sortOrder: [\"$blockId\"], entries: [{ block: { id: \"$blockId\", title: \"Changed\" } }] }) { id } }";

    expect(executeAsAuthor($this->user, $mutation)['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(DB::table(Table::ELEMENTS)->count())->toBe($elementCount)
        ->and(entryQuery()->draftId($draftId)->status(null)->one()->getAuthorIds())->toBe([$this->peer->id]);

    expect(executeAsAuthor($this->user, "mutation { publishDraft(id: $draftId) }"))->not->toHaveKey('errors')
        ->and(authorIdsOf($this->entry))->toBe([$this->peer->id]);
});

it('refuses reordering a peer entry’s authors without permission', function (): void {
    $otherPeer = UserModel::factory()->createElement(['admin' => false]);
    $this->entry->setAuthorIds([$this->peer->id, $otherPeer->id]);
    Elements::saveElement($this->entry);

    // Reordering changes the primary author
    $mutation = "mutation { save_news_article_Entry(id: {$this->entry->id}, authorIds: [{$otherPeer->id}, {$this->peer->id}]) { id } }";

    expect(executeAsAuthor($this->user, $mutation)['errors'][0]['message'])->toBe('Unable to perform the action.')
        ->and(authorIdsOf($this->entry))->toBe([$this->peer->id, $otherPeer->id]);
});

it('lets authenticated users query archived entries they can view', function (): void {
    app(UserPermissions::class)->saveUserPermissions($this->user->id, ['accessCp', ...$this->permissions]);
    DB::table(Table::ELEMENTS)->where('id', $this->entry->id)->update(['archived' => true]);
    $user = UserModel::findOrFail($this->user->id);
    actingAs($user);

    $result = executeAsAuthor($user->asElement(), "{ entries(id: {$this->entry->id}, archived: true) { title } }");

    expect($result['data']['entries'])->toBe([['title' => 'Peer entry']]);
});
