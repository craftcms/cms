<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Shared\Concerns\ValidatableEvent;

/**
 * @event ExportPlanSaving The event that is triggered before an export plan is saved. Listeners can cancel the save.
 *
 * @since 6.0.0
 */
class ExportPlanSaving
{
    use ValidatableEvent;

    public function __construct(
        public ExportPlan $exportPlan,
        public bool $isNew,
    ) {}
}
