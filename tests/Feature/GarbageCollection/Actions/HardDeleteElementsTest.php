<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteElements;
use Illuminate\Support\Facades\DB;

it('hard deletes soft deleted elements', function (): void {
    // Active
    Element::factory()->create(['dateDeleted' => null]);
    // Recently deleted
    Element::factory()->create(['dateDeleted' => now()]);
    // Old deleted
    Element::factory()->create(['dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1)]);

    $currentCount = DB::table(Table::ELEMENTS)->count();

    app(HardDeleteElements::class)();

    expect(DB::table(Table::ELEMENTS)->count())->toBe($currentCount - 1);
});

it('hard deletes trashed section entries that have revisions, but not nested entries that have revisions', function (): void {
    $owner = EntryModel::factory()->create();
    $sectionEntry = EntryModel::factory()->create();
    $nestedEntry = EntryModel::factory()->create();

    DB::table(Table::ENTRIES)->where('id', $nestedEntry->id)->update([
        'sectionId' => null,
        'fieldId' => Field::factory()->create()->id,
        'primaryOwnerId' => $owner->id,
    ]);
    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $nestedEntry->id,
        'ownerId' => $owner->id,
        'sortOrder' => 1,
    ]);

    $revisionElementIds = collect([$sectionEntry->id, $nestedEntry->id])
        ->mapWithKeys(fn (int $canonicalId) => [
            $canonicalId => Element::factory()->create([
                'type' => Entry::class,
                'canonicalId' => $canonicalId,
                'revisionId' => DB::table(Table::REVISIONS)->insertGetId([
                    'canonicalId' => $canonicalId,
                    'num' => 1,
                ]),
            ])->id,
        ]);

    DB::table(Table::ELEMENTS)
        ->whereIn('id', [$sectionEntry->id, $nestedEntry->id])
        ->update(['dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1)]);

    app(HardDeleteElements::class)();

    expect(DB::table(Table::ELEMENTS)->where('id', $sectionEntry->id)->exists())->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->where('id', $revisionElementIds[$sectionEntry->id])->exists())->toBeFalse()
        ->and(DB::table(Table::ELEMENTS)->where('id', $nestedEntry->id)->exists())->toBeTrue()
        ->and(DB::table(Table::ELEMENTS)->where('id', $revisionElementIds[$nestedEntry->id])->exists())->toBeTrue();
});
