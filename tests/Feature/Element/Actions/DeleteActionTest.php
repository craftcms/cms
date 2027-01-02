<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

it('soft deletes entries via the Laravel perform-action route', function (): void {
    $entry = EntryModel::factory()->createElement();

    postJson(action(PerformElementActionController::class), [
        'context' => 'index',
        'source' => '*',
        'viewState' => [
            'mode' => 'table',
            'static' => false,
        ],
        'elementType' => Entry::class,
        'elementAction' => Delete::class,
        'elementIds' => [$entry->id],
    ])->assertOk();

    expect(DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('dateDeleted'))
        ->not()->toBeNull();
});

it('deletes unpublished drafts via the Laravel perform-action route', function (): void {
    $draft = EntryModel::factory()->createElement();
    app(Drafts::class)->saveElementAsDraft($draft, User::findOne()->id);

    postJson(action(PerformElementActionController::class), [
        'context' => 'index',
        'source' => '*',
        'elementType' => Entry::class,
        'elementAction' => Delete::class,
        'elementIds' => [$draft->id],
    ])->assertOk();

    expect(DB::table(Table::ELEMENTS)->where('id', $draft->id)->whereNull('dateDeleted')->exists())
        ->toBeFalse();
});

it('reports a type-aware message when only part of a page selection can be deleted', function (int $failureCount, string $message): void {
    $deletedEntry = EntryModel::factory()->createElement();
    $failedEntries = collect(range(1, $failureCount))
        ->map(fn (): Entry => EntryModel::factory()->createElement());

    Event::listen(ElementDeleting::class, function (ElementDeleting $event) use ($failedEntries): void {
        if ($failedEntries->contains('id', $event->element->id)) {
            $event->isValid = false;
        }
    });

    postJson(action(PerformElementActionController::class), [
        'context' => 'index',
        'source' => '*',
        'viewState' => [
            'mode' => 'table',
            'static' => false,
        ],
        'elementType' => Entry::class,
        'elementAction' => Delete::class,
        'elementIds' => [$deletedEntry->id, ...$failedEntries->pluck('id')->all()],
    ])->assertBadRequest()
        ->assertJsonPath('message', $message);

    expect(DB::table(Table::ELEMENTS)->where('id', $deletedEntry->id)->value('dateDeleted'))
        ->not()->toBeNull();

    foreach ($failedEntries as $entry) {
        expect(DB::table(Table::ELEMENTS)->where('id', $entry->id)->value('dateDeleted'))
            ->toBeNull();
    }
})->with([
    'one failure' => [1, 'Could not delete 1 entry.'],
    'two failures' => [2, 'Could not delete 2 entries.'],
]);

it('keeps the structure when restoring entries deleted with their descendants', function (): void {
    $siteId = Sites::getPrimarySite()->id;
    $entryType = EntryType::factory()->create();
    $section = createSectionWithUriFormats(SectionType::Structure, $entryType, [$siteId => '{slug}']);
    $parent = saveEntryWithSlug($section, $entryType, 'parent', [$siteId]);
    $child = saveEntryWithSlug($section, $entryType, 'child', [$siteId], $parent->id);
    $grandchild = saveEntryWithSlug($section, $entryType, 'grandchild', [$siteId], $child->id);

    $action = new Delete(['elementType' => Entry::class, 'withDescendants' => true]);
    expect($action->performAction(Entry::find()->id($parent->id)->sectionId($section->id)->status(null)))->toBeTrue();

    foreach ([$parent, $child, $grandchild] as $entry) {
        $trashed = Entry::find()->id($entry->id)->status(null)->trashed()->one();
        expect(Elements::restoreElement($trashed))->toBeTrue();
    }

    $levels = Entry::find()
        ->id([$parent->id, $child->id, $grandchild->id])
        ->status(null)
        ->pluck('structureelements.level', 'elements.id');

    expect($levels->all())->toEqual([
        $parent->id => 1,
        $child->id => 2,
        $grandchild->id => 3,
    ]);
});
