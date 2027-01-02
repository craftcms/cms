<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\GarbageCollection\Actions\HardDeleteStructures;
use CraftCms\Cms\Structure\Models\Structure;
use Illuminate\Support\Facades\DB;

it('hard deletes soft deleted structures', function (): void {
    $element = Element::factory()->create();

    // Active
    $s1 = Structure::factory()->create(['dateDeleted' => null]);
    createStructureElement($element->id, $s1->id);

    // Recently deleted
    $s2 = Structure::factory()->create(['dateDeleted' => now()]);
    createStructureElement($element->id, $s2->id);

    // Old deleted
    $s3 = Structure::factory()->create(['dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1)]);
    createStructureElement($element->id, $s3->id);

    $currentCount = DB::table(Table::STRUCTURES)->count();

    app(HardDeleteStructures::class)();

    expect(DB::table(Table::STRUCTURES)->count())->toBe($currentCount - 1);
});

it('only hard deletes trashed structures without revisioned elements, including empty ones', function (): void {
    $revisedElementId = Element::factory()->create()->id;
    $unrevisedElementId = Element::factory()->create()->id;
    Element::factory()->create([
        'canonicalId' => $revisedElementId,
        'revisionId' => DB::table(Table::REVISIONS)->insertGetId([
            'canonicalId' => $revisedElementId,
            'num' => 1,
        ]),
    ]);

    $createStructure = function (int ...$elementIds): int {
        $structure = Structure::factory()->create([
            'dateDeleted' => now()->subSeconds(Cms::config()->garbageCollection->softDeleteDuration + 1),
        ]);

        foreach ($elementIds as $elementId) {
            createStructureElement($elementId, $structure->id);
        }

        return $structure->id;
    };

    $empty = $createStructure();
    $unrevised = $createStructure($unrevisedElementId);
    $mixed = $createStructure($revisedElementId, $unrevisedElementId);
    $revised = $createStructure($revisedElementId);

    app(HardDeleteStructures::class)();

    expect(DB::table(Table::STRUCTURES)->whereIn('id', [$empty, $unrevised, $mixed, $revised])->pluck('id')->all())
        ->toEqualCanonicalizing([$mixed, $revised]);
});

function createStructureElement(int $elementId, int $structureId): void
{
    DB::table(Table::STRUCTUREELEMENTS)->insert([
        'elementId' => $elementId,
        'structureId' => $structureId,
        'lft' => 0,
        'rgt' => 0,
        'level' => 0,
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);
}
