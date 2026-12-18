<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Shared\Concerns\ValidatableEvent;

/**
 * @event ExportDispatching The event that is triggered before an export run is queued. Listeners can cancel it, or
 * change the plan the run exports.
 *
 * @since 6.0.0
 */
class ExportDispatching
{
    use ValidatableEvent;

    public function __construct(
        public ExportPlan $exportPlan,
        public string $runId,
    ) {}
}
