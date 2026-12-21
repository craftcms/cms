<?php

declare(strict_types=1);

namespace CraftCms\Cms\Activity\EventTypes;

use CraftCms\Cms\Activity\Models\ActivityEvent;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class ExportPlanRan extends ExportPlanEvent
{
    protected const string LABEL = 'Ran an export plan';

    protected const string ICON = 'play';

    public static function format(ActivityEvent $event): string
    {
        return t('Ran the {name} export plan', ['name' => self::planName($event)]);
    }
}
