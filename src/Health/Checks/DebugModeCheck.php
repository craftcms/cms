<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Checks;

use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\HealthCheck;
use CraftCms\Cms\Health\Notifications\DebugModeNotificationType;

use function CraftCms\Cms\t;

/**
 * Fails when debug mode is on in production, where it shows error details to visitors.
 *
 * @since 6.0.0
 */
class DebugModeCheck extends HealthCheck
{
    public static function handle(): string
    {
        return 'craft:debugMode';
    }

    public static function label(): string
    {
        return t('Debug mode in production');
    }

    public static function description(): ?string
    {
        return t('Checks that debug mode is off in production.');
    }

    public static function notificationType(): ?string
    {
        return DebugModeNotificationType::class;
    }

    public function run(): HealthCheckResult
    {
        if (! config('app.debug') || ! app()->isProduction()) {
            return HealthCheckResult::passed(t('Debug mode is off, or this isn’t production.'));
        }

        return HealthCheckResult::failed(t('Visitors can see error details, including stack traces and environment information. Set `APP_DEBUG=false` in production.'));
    }
}
