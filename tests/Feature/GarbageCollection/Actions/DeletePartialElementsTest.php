<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\GarbageCollection\Actions\DeletePartialElements;
use Illuminate\Support\Facades\DB;

it('deletes elements that are missing data in the element extension table', function (): void {
    $element = Element::factory([
        'type' => Entry::class,
    ])->create();

    expect(DB::table(Table::ELEMENTS)->find($element->id))->not()->toBeNull();

    app(DeletePartialElements::class, [
        'elementType' => Entry::class,
        'table' => Table::ENTRIES,
    ])();

    expect(DB::table(Table::ELEMENTS)->find($element->id))->toBeNull();
});
