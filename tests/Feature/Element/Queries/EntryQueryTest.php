<?php

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;

test('editable/savable returns 0 when having no access', function (string $method): void {
    Edition::set(Edition::Pro);

    actingAs(User::find()->one());

    EntryModel::factory()->create();

    Sections::refreshSections();

    expect(entryQuery()->{$method}()->count())->toBe(1);

    actingAs(CraftCms\Cms\User\Models\User::factory()->createElement());

    // Access to nothing
    expect(entryQuery()->{$method}()->count())->toBe(0);
})->with([
    'editable',
    'savable',
]);

test('editable/savable returns the sections a user has full access to', function (string $method, array $permissions): void {
    Edition::set(Edition::Pro);

    $entry = EntryModel::factory()->create();
    EntryModel::factory()->create();

    Sections::refreshSections();

    actingAs(CraftCms\Cms\User\Models\User::factory()
        ->withPermissions(array_map(fn (string $permission) => "$permission:{$entry->section->uid}", $permissions))
        ->createElement());

    expect(entryQuery()->{$method}()->ids())->toBe([$entry->id]);
})->with([
    ['editable', ['viewEntries', 'viewPeerEntries']],
    ['savable', ['viewEntries', 'viewPeerEntries', 'saveEntries', 'savePeerEntries']],
]);

test('editable/savable match the user’s own drafts of a peer’s entry', function (string $method, string $ability, array $permissions): void {
    Edition::set(Edition::Pro);

    $entry = EntryModel::factory()->create();

    Sections::refreshSections();

    $user = CraftCms\Cms\User\Models\User::factory()
        ->withPermissions(array_map(fn (string $permission) => "$permission:{$entry->section->uid}", $permissions))
        ->createElement();
    $peer = CraftCms\Cms\User\Models\User::factory()->createElement();

    $canonical = entryQuery()->id($entry->id)->one();
    $ownDraft = app(Drafts::class)->createDraft($canonical, $user->id);
    $peerDraft = app(Drafts::class)->createDraft($canonical, $peer->id);

    // Deleting a draft’s creator sets its creatorId to null
    $orphanDraft = app(Drafts::class)->createDraft($canonical, $peer->id);
    DB::table(Table::DRAFTS)->where('id', $orphanDraft->draftId)->update(['creatorId' => null]);

    actingAs($user);

    expect(Gate::check($ability, $ownDraft))->toBeTrue()
        ->and(Gate::check($ability, $peerDraft))->toBeFalse()
        ->and(Gate::check($ability, $canonical))->toBeFalse()
        ->and(entryQuery()->drafts(null)->{$method}()->ids())->toBe([$ownDraft->id])
        ->and(entryQuery()->drafts(null)->{$method}(false)->ids())->toEqualCanonicalizing([$entry->id, $peerDraft->id, $orphanDraft->id])
        ->and(entryQuery()->where(fn (EntryQuery $query) => $query->{$method}())->ids())->toBe([]);
})->with([
    ['editable', 'view', ['viewEntries']],
    ['savable', 'save', ['viewEntries', 'createEntries']],
]);

test('status', function (): void {
    EntryModel::factory()->create();
    EntryModel::factory()->pending()->create();
    EntryModel::factory()->expired()->create();

    expect(entryQuery()->count())->toBe(1);
    expect(entryQuery()->status(Entry::STATUS_PENDING)->count())->toBe(1);
    expect(entryQuery()->status(Entry::STATUS_EXPIRED)->count())->toBe(1);
});

test('it adds the entry type as a cache tag', function (): void {
    startCacheCollection();

    $entry = EntryModel::factory()->create();

    entryQuery()->typeId($entry->typeId)->all();

    /** @var TagDependency $dependency */
    $dependency = stopCacheCollection()[0];

    expect($dependency->tags)->toContain('element::'.Entry::class.'::entryType:'.$entry->typeId);
});

test('it adds the section id as a cache tag', function (): void {
    startCacheCollection();

    $entry = EntryModel::factory()->create();

    entryQuery()->sectionId($entry->sectionId)->all();

    /** @var TagDependency $dependency */
    $dependency = stopCacheCollection()[0];

    expect($dependency->tags)->toContain('element::'.Entry::class.'::section:'.$entry->sectionId);
});

test('it only adds the entry type id as a cache tag whyen both section and type are added', function (): void {
    startCacheCollection();

    $entry = EntryModel::factory()->create();

    entryQuery()->typeId($entry->typeId)->sectionId($entry->sectionId)->all();

    /** @var TagDependency $dependency */
    $dependency = stopCacheCollection()[0];

    expect($dependency->tags)->not()->toContain('element::'.Entry::class.'::section:'.$entry->sectionId);
    expect($dependency->tags)->toContain('element::'.Entry::class.'::entryType:'.$entry->typeId);
});
