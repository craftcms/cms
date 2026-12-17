<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health;

use Carbon\CarbonInterface;
use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Works out when a health check is next due to run.
 *
 * @internal
 *
 * @since 6.0.0
 */
final class HealthCheckSchedule
{
    /**
     * Returns when the scheduler next runs a check, going by its schedule alone. A check whose schedule has other
     * conditions, such as `between()` or `when()`, can be skipped then.
     *
     * @param  class-string<HealthCheckInterface>  $type
     */
    public static function nextRun(string $type): CarbonInterface
    {
        // A schedule of its own, so the app’s scheduled tasks aren’t loaded to look at one check. It’s in the
        // scheduler’s time zone, as the app’s schedule is.
        $schedule = new Schedule(config('app.schedule_timezone', config('app.timezone')));
        $event = $type::schedule($schedule->call(fn () => null)->name($type::handle()));

        if (! $event->isRepeatable()) {
            return $event->nextRunDate(now());
        }

        // Within each minute its cron expression is due, a repeating event runs every few seconds
        $minute = $event->nextRunDate(now(), allowCurrentDate: true);

        return $minute->isFuture() ? $minute : now($event->timezone)->addSeconds($event->repeatSeconds)->startOfSecond();
    }
}
