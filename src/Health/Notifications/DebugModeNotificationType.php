<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Notifications;

use CraftCms\Cms\Health\Checks\DebugModeCheck;

use function CraftCms\Cms\t;

/**
 * Sent when {@see DebugModeCheck} finds debug mode on in production.
 *
 * @since 6.0.0
 */
class DebugModeNotificationType extends HealthCheckNotificationType
{
    public static function handle(): string
    {
        return 'craft:debugMode';
    }

    public static function label(): string
    {
        return t('Debug mode on in production');
    }

    public static function description(): ?string
    {
        return t('Sent when debug mode is on in production, where it shows error details to visitors. Craft checks once a day.');
    }
}
