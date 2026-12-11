<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Database\Table;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

/**
 * @since 6.0.0
 */
class HardDeleteStructures extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        // get IDs of structures that can be deleted;
        // those are the ones for which none of the elements have any revisions
        $structuresTable = Table::STRUCTURES;
        $structureElementsTable = Table::STRUCTUREELEMENTS;
        $elementsTable = Table::ELEMENTS;
        $revisionsTable = Table::REVISIONS;

        $structureIds = $this->hardDeleteQuery(DB::table($structuresTable, 's'), 's')
            ->whereNotExists(fn (Builder $query) => $query
                ->from($structureElementsTable, 'se')
                ->join($elementsTable.' as e', 'e.id', 'se.elementId')
                ->join($revisionsTable.' as r', 'r.canonicalId', '=', new Coalesce(['e.canonicalId', 'e.id']))
                ->whereColumn('se.structureId', 's.id'))
            ->pluck('s.id');

        if ($structureIds->isEmpty()) {
            return;
        }

        // and now perform the actual deletion based on those IDs
        $this->hardDeleteQuery(DB::table($structuresTable, 's'), 's')
            ->whereIn('s.id', $structureIds)
            ->delete();
    }
}
