<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console;

use Carbon\CarbonInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Tracks whether Laravel’s scheduler is running.
 *
 * The last run is stored in the `info` table rather than the cache, so clearing the cache doesn’t reset it,
 * and every server that shares the database sees it.
 *
 * @internal
 *
 * @since 6.0.0
 */
class SchedulerHeartbeat
{
    /**
     * How long after its last run the scheduler is considered stopped, in seconds.
     */
    private const int TIMEOUT = 180;

    /**
     * Records that the scheduler ran just now.
     *
     * @internal Only Craft’s `craft:scheduler-heartbeat` scheduled task should call this.
     */
    public function record(): void
    {
        // A query rather than Info::save(), which would change the row’s dateUpdated
        DB::table(Table::INFO)->where('id', 1)->update(['schedulerLastRanAt' => Query::prepareDateForDb(Date::now())]);
    }

    /**
     * Returns when something last ran `schedule:run`, or `null` if nothing ever has.
     */
    public function lastRanAt(): ?CarbonInterface
    {
        $lastRanAt = DateTimeHelper::toDateTime(DB::table(Table::INFO)->where('id', 1)->value('schedulerLastRanAt'));

        return $lastRanAt === false ? null : Date::instance($lastRanAt);
    }

    /**
     * Returns whether something has run `schedule:run` in the last three minutes.
     *
     * It stays `true` while the scheduler is paused or the system is offline, and isn’t affected by
     * clearing the cache. The scheduler doesn’t record its runs while a Craft update is pending, so it
     * returns `false` from three minutes into a pending update until the scheduler’s first run after it.
     * On `false`, either do the work another way, as garbage collection does, or hide work that only
     * the scheduler can finish, as release scheduling does.
     */
    public function isRunning(): bool
    {
        $lastRanAt = $this->lastRanAt();

        return $lastRanAt !== null && $lastRanAt->getTimestamp() > Date::now()->getTimestamp() - self::TIMEOUT;
    }
}
