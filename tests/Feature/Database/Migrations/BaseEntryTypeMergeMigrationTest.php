<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migrations\BaseEntryTypeMergeMigration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;

/** @param array<string, mixed> $content */
function createSingleWithContent(EntryType $entryType, array $content): Entry
{
    $entry = Entry::factory()
        ->forSection(Section::factory()->create(['type' => SectionType::Single]))
        ->forEntryType($entryType)
        ->create();

    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $entry->id)
        ->update(['content' => Json::encode($content)]);

    return $entry;
}

/** @return array<string, mixed> */
function singleContent(Entry $entry): array
{
    return Json::decode(DB::table(Table::ELEMENTS_SITES)->where('elementId', $entry->id)->value('content'));
}

it('only remaps the content of the persisting entry type’s singles', function () {
    $persistingEntryType = EntryType::factory()->create();
    $outgoingEntryType = EntryType::factory()->create();
    $otherEntryType = EntryType::factory()->create();
    $outgoingUid = Str::uuid()->toString();
    $persistingUid = Str::uuid()->toString();

    $persistingSingle = createSingleWithContent($persistingEntryType, [$outgoingUid => 'moved']);
    $otherSingle = createSingleWithContent($otherEntryType, [$outgoingUid => 'unrelated']);

    $migration = new class extends BaseEntryTypeMergeMigration {};
    $migration->persistingEntryTypeUid = $persistingEntryType->uid;
    $migration->outgoingEntryTypeUid = $outgoingEntryType->uid;
    $migration->layoutElementUidMap = [$outgoingUid => $persistingUid];
    $migration->silent();
    $migration->up();

    expect(singleContent($persistingSingle))->toBe([$persistingUid => 'moved'])
        ->and(singleContent($otherSingle))->toBe([$outgoingUid => 'unrelated']);
});
