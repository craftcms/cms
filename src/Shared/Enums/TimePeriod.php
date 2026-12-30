<?php

declare(strict_types=1);

namespace CraftCms\Cms\Shared\Enums;

use function CraftCms\Cms\t;

/**
 * PeriodType defines time period units.
 */
enum TimePeriod: string
{
    case Seconds = 'seconds';
    case Minutes = 'minutes';
    case Hours = 'hours';
    case Days = 'days';
    case Weeks = 'weeks';
    case Months = 'months';
    case Years = 'years';

    public function label(): string
    {
        return match ($this) {
            self::Seconds => t('Seconds'),
            self::Minutes => t('Minutes'),
            self::Hours => t('Hours'),
            self::Days => t('Days'),
            self::Weeks => t('Weeks'),
            self::Months => t('Months'),
            self::Years => t('Years'),
        };
    }
}
