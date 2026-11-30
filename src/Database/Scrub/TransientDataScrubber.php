<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Empties queues, caches, logs, and other tables Craft can rebuild or do without.
 *
 * @since 6.0.0
 */
class TransientDataScrubber implements ScrubberInterface
{
    private const array TABLES = [
        Table::QUEUE,
        'jobs',
        'job_batches',
        'failed_jobs',
        Table::JOBPROGRESS,
        Table::CACHE,
        'cache_locks',
        'notifications',
        Table::DEPRECATIONERRORS,
        Table::RESOURCEPATHS,
        Table::IMAGETRANSFORMINDEX,
        Table::ASSETINDEXDATA,
        Table::ASSETINDEXINGSESSIONS,
        Table::UPLOADSESSIONS,
        Table::BULKOPEVENTS,
        Table::ELEMENTACTIVITY,
    ];

    #[Override]
    public static function displayName(): string
    {
        return 'Queues, caches, and logs';
    }

    #[Override]
    public function operations(ScrubContext $context): array
    {
        $tables = $context->existingTables(...self::TABLES);

        return $tables ? ['Empty '.implode(', ', $tables)] : [];
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        $context->emptyTables(...self::TABLES);
    }
}
