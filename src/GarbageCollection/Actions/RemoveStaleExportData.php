<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Jobs\FinishExport;
use CraftCms\Cms\Export\Models\ExportRun;
use CraftCms\Cms\Support\Query;

/**
 * Deletes export runs' files once they're 7 days old, and the runs of element index exports along with them, which
 * have no plan to be listed under.
 *
 * @since 6.0.0
 */
class RemoveStaleExportData extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        $this->components->task('removing stale export data', function (): void {
            $disk = ExportRuns::disk();
            $cutoff = now()->subDays(ExportRuns::FILE_LIFETIME_DAYS);

            foreach ($disk->directories(FinishExport::SPOOL_ROOT) as $directory) {
                $lastModified = collect($disk->allFiles($directory))
                    ->map(fn (string $file) => $disk->lastModified($file))
                    ->max();

                if ($lastModified === null || $lastModified < $cutoff->getTimestamp()) {
                    $disk->deleteDirectory($directory);
                }
            }

            $dbCutoff = Query::prepareDateForDb($cutoff);

            ExportRun::query()
                ->whereNotNull('path')
                ->where('dateCreated', '<', $dbCutoff)
                ->update(['path' => null]);

            ExportRun::query()
                ->whereNull('planHandle')
                ->where('dateCreated', '<', $dbCutoff)
                ->delete();
        });
    }
}
