<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;

/**
 * @event ExportChunkFinished The event that is triggered after a queued job exports one chunk of a run's items.
 *
 * @since 6.0.0
 */
readonly class ExportChunkFinished
{
    /**
     * @param  int  $chunk  The chunk's number, from 0.
     * @param  int  $count  How many rows the chunk wrote.
     */
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
        public int $chunk,
        public int $count,
    ) {}
}
