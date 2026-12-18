<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Models\ExportRun;

/**
 * @event ExportFinished The event that is triggered when an export run finishes, whether it wrote its file or failed.
 *
 * @since 6.0.0
 */
readonly class ExportFinished
{
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
        public ExportRun $run,
    ) {}
}
