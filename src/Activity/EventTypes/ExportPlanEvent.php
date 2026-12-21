<?php

declare(strict_types=1);

namespace CraftCms\Cms\Activity\EventTypes;

use CraftCms\Cms\Activity\ActivityEventType;
use CraftCms\Cms\Activity\Data\ActivitySubject;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\User\Contracts\CraftUser;

/**
 * Something that happened to an export plan, which is the event’s subject.
 *
 * @since 6.0.0
 */
abstract class ExportPlanEvent extends ActivityEventType
{
    public function __construct(ExportPlan $plan, ?CraftUser $actor = null)
    {
        parent::__construct(
            subject: new ActivitySubject(
                type: ExportPlan::class,
                // plans registered in code may not have a UID, so they’re known by their handle
                id: (string) ($plan->uid ?? $plan->handle),
                label: (string) $plan->name,
            ),
            actor: $actor,
        );
    }

    /**
     * The export plan’s name when the event happened.
     */
    protected static function planName(ActivityEvent $event): string
    {
        return (string) ($event->snapshots['subject']['label'] ?? '');
    }
}
