<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;

/**
 * @event ExportChunkStarted The event that is triggered before a queued job exports one chunk of a run's items.
 *
 * @since 6.0.0
 */
readonly class ExportChunkStarted
{
    /**
     * @param  int  $chunk  The chunk's number, from 0.
     */
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
        public int $chunk,
    ) {}
}
