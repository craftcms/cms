<?php

declare(strict_types=1);

namespace CraftCms\Cms\Shared\Concerns;

use Carbon\CarbonInterface;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\Date;

/**
 * Stores an Eloquent model’s dates in UTC, including the automatic timestamps
 * and soft-delete dates, as Laravel would otherwise format them in PHP’s
 * default time zone, which Craft sets to the system time zone.
 *
 * @since 6.0.0
 */
trait StoresDatesInUtc
{
    #[\Override]
    public function fromDateTime($value): mixed
    {
        return empty($value) ? $value : Query::prepareDateForDb($value);
    }

    /**
     * Reads stored dates as UTC, returning them in the system time zone.
     */
    #[\Override]
    protected function asDateTime($value): CarbonInterface
    {
        if (is_string($value) && ! is_numeric($value)) {
            $date = DateTimeHelper::toDateTime($value);

            if ($date !== false) {
                return Date::instance($date);
            }
        }

        return parent::asDateTime($value);
    }
}
