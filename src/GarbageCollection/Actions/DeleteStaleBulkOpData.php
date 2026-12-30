<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\DB;

/**
 * @since 6.0.0
 */
class DeleteStaleBulkOpData extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        $this->components->task(
            'deleting stale bulk operation data',
            function (): void {
                foreach ([Table::BULKOPEVENTS, Table::ELEMENTS_BULKOPS, Table::ELEMENTS_RESAVES] as $table) {
                    DB::table($table)
                        ->where('timestamp', '<', Query::prepareDateForDb(now()->subWeeks(2)))
                        ->delete();
                }
            },
        );
    }
}
