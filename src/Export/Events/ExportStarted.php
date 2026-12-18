<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;

/**
 * @event ExportStarted The event that is triggered when an export run's first job starts, once it knows how many
 * items it exports.
 *
 * @since 6.0.0
 */
readonly class ExportStarted
{
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
        public int $total,
    ) {}
}
