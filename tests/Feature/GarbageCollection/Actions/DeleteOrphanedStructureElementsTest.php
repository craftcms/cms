<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\GarbageCollection\Actions\DeleteOrphanedStructureElements;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;

it('deletes orphaned data', function (): void {
    $element = Element::factory()->create();

    $structureId = DB::table(Table::STRUCTURES)->insertGetId([
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => Str::uuid()->toString(),
    ]);

    DB::table(Table::STRUCTUREELEMENTS)->insert([
        'elementId' => $element->id,
        'structureId' => $structureId,
        'lft' => 0,
        'rgt' => 0,
        'level' => 0,
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    DB::table(Table::STRUCTUREELEMENTS)->insert([
        'elementId' => $element->id + 1,
        'structureId' => $structureId,
        'lft' => 0,
        'rgt' => 0,
        'level' => 0,
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    $currentCount = DB::table(Table::STRUCTUREELEMENTS)->count();

    app(DeleteOrphanedStructureElements::class)();

    expect(DB::table(Table::STRUCTUREELEMENTS)->count())->toBe($currentCount - 1);
});
