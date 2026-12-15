<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Notifications;

use CraftCms\Cms\Health\Checks\CriticalUpdatesCheck;

use function CraftCms\Cms\t;

/**
 * Sent when {@see CriticalUpdatesCheck} finds critical updates.
 *
 * @since 6.0.0
 */
class CriticalUpdatesNotificationType extends HealthCheckNotificationType
{
    public static function handle(): string
    {
        return 'craft:criticalUpdates';
    }

    public static function label(): string
    {
        return t('Critical updates available');
    }

    public static function description(): ?string
    {
        return t('Sent when Craft or a plugin releases a critical update, such as a security fix. Craft checks once a day.');
    }
}
