<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Enums;

use function CraftCms\Cms\t;

/**
 * How a health check went.
 *
 * @since 6.0.0
 */
enum HealthCheckStatus: string
{
    case Passed = 'passed';

    case Failed = 'failed';

    /** The check couldn’t tell, such as when an API it needs couldn’t be reached */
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
