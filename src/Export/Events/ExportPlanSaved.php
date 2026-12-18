<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Events;

use CraftCms\Cms\Export\Data\ExportPlan;

/**
 * @event ExportPlanSaved The event that is triggered after an export plan is saved.
 *
 * @since 6.0.0
 */
readonly class ExportPlanSaved
{
    public function __construct(
        public ExportPlan $exportPlan,
        public bool $isNew,
    ) {}
}
