<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Enums;

use function CraftCms\Cms\t;

/**
 * Status of a health check result.
 *
 * @since 6.0.0
 */
enum HealthCheckStatus: string
{
    case Passed = 'passed';

    case Failed = 'failed';

    /** The check could not determine the status, such as when a required API could not be reached. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Passed => t('Passed'),
            self::Failed => t('Failed'),
            self::Unknown => t('Couldn’t check'),
        };
    }
}
