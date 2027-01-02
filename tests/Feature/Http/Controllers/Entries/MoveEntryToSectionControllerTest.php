<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Entries;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Http\Controllers\Entries\MoveEntryToSectionController;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

it('rejects an incompatible bulk move before moving any entries', function (): void {
    actingAs(User::findOne());

    $entryTypeA = EntryType::factory()->create();
    $entryTypeB = EntryType::factory()->create();
    $sourceSection = Section::factory()->withEntryTypes($entryTypeA, $entryTypeB)->create();
    $targetSection = Section::factory()->withEntryTypes($entryTypeA)->create();
    Section::factory()->withEntryTypes($entryTypeB)->create();
    $entryA = Entry::factory()->forSection($sourceSection)->forEntryType($entryTypeA)->create();
    $entryB = Entry::factory()->forSection($sourceSection)->forEntryType($entryTypeB)->create();

    postJson(action([MoveEntryToSectionController::class, 'move']), [
        'entryIds' => [$entryA->id, $entryB->id],
        'sectionId' => $targetSection->id,
    ])
        ->assertBadRequest()
        ->assertJsonPath('message', 'Not all entries have a type supported by the target section.');

    $entries = app(Entries::class);

    expect($entries->getEntryById($entryA->id)->sectionId)->toBe($sourceSection->id)
        ->and($entries->getEntryById($entryB->id)->sectionId)->toBe($sourceSection->id);
});

it('moves entries to the section the control panel posts as a string', function (): void {
    actingAs(User::findOne());

    $entryType = EntryType::factory()->create();
    $sourceSection = Section::factory()->withEntryTypes($entryType)->create();
    $targetSection = Section::factory()->withEntryTypes($entryType)->create();
    $entry = Entry::factory()->forSection($sourceSection)->forEntryType($entryType)->create();

    postJson(action([MoveEntryToSectionController::class, 'move']), [
        'entryIds' => [(string) $entry->id],
        'sectionId' => (string) $targetSection->id,
    ])->assertOk();

    expect(app(Entries::class)->getEntryById($entry->id)->sectionId)->toBe($targetSection->id);
});

it('moves a multisite entry to a section that only supports one of its other sites', function (): void {
    actingAs(User::findOne());

    $primarySiteId = Sites::getPrimarySite()->id;
    $otherSiteId = Site::factory()->create()->id;
    Sites::refreshSites();
    $entryType = EntryType::factory()->create();
    $sourceSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $primarySiteId => 'source-a/{slug}',
        $otherSiteId => 'source-b/{slug}',
    ]);
    $targetSection = createSectionWithUriFormats(SectionType::Channel, $entryType, [
        $otherSiteId => 'target-b/{slug}',
    ]);
    $entry = saveEntryWithSlug($sourceSection, $entryType, 'moving', [$primarySiteId, $otherSiteId]);

    postJson(action([MoveEntryToSectionController::class, 'move']), [
        'entryIds' => [$entry->id],
        'sectionId' => $targetSection->id,
    ])->assertOk();

    expect(DB::table(Table::ENTRIES)->where('id', $entry->id)->value('sectionId'))->toBe($targetSection->id)
        ->and(elementUri($entry->id, $otherSiteId))->toBe('target-b/moving');
});

it('returns the IDs of a section’s entries for moving them all', function (): void {
    actingAs(User::findOne());

    $entryType = EntryType::factory()->create();
    $section = Section::factory()->withEntryTypes($entryType)->create();
    $otherSection = Section::factory()->withEntryTypes($entryType)->create();
    $entries = Entry::factory()->forSection($section)->forEntryType($entryType)->count(2)->create();
    Entry::factory()->forSection($otherSection)->forEntryType($entryType)->create();

    $entryIds = postJson(action([MoveEntryToSectionController::class, 'sectionEntryIds']), [
        'sectionId' => $section->id,
    ])->assertOk()->json('entryIds');

    expect($entryIds)->toEqualCanonicalizing($entries->pluck('id')->all());
});

it('lists the sections every selected entry could move to', function (): void {
    actingAs(User::findOne());

    $entryType = EntryType::factory()->create();
    $otherType = EntryType::factory()->create();
    $sourceSection = Section::factory()->withEntryTypes($entryType)->create();
    $targetSection = Section::factory()->withEntryTypes($entryType)->create(['name' => 'Target']);
    Section::factory()->withEntryTypes($otherType)->create();
    $entry = Entry::factory()->forSection($sourceSection)->forEntryType($entryType)->create();

    postJson(action([MoveEntryToSectionController::class, 'showModal']), [
        'entryIds' => [$entry->id],
        'siteId' => Sites::getPrimarySite()->id,
        'currentSectionUid' => $sourceSection->uid,
    ])
        ->assertOk()
        ->assertExactJson([
            'sections' => [
                ['id' => $targetSection->id, 'label' => 'Target'],
            ],
        ]);
});
