<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Empties queues, caches, logs, and other tables Craft can rebuild or do without.
 *
 * @since 6.0.0
 */
class TransientDataSanitizer implements SanitizerInterface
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
    public function operations(SanitizeContext $context): array
    {
        $tables = $context->existingTables(...self::TABLES);

        return $tables ? ['Empty '.implode(', ', $tables)] : [];
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $context->emptyTables(...self::TABLES);
    }
}
