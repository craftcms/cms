<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;

/**
 * @event ExportDispatched The event that is triggered after an export run is queued.
 *
 * @since 6.0.0
 */
readonly class ExportDispatched
{
    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
    ) {}
}
