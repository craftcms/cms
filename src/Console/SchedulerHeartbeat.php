<?php

declare(strict_types=1);

namespace CraftCms\Cms\Console;

use Carbon\CarbonInterface;
use CraftCms\Cms\Shared\Models\Info;
use Illuminate\Support\Facades\Date;

/**
 * Tracks whether Laravel’s scheduler is running.
 *
 * The last run is stored in the `info` table, so every server that shares the database sees it.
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
        Info::withoutTimestamps(fn () => Info::fetch()->update(['schedulerLastRanAt' => Date::now()]));
    }

    /**
     * Returns when something last ran `schedule:run`, or `null` if nothing ever has.
     */
    public function lastRanAt(): ?CarbonInterface
    {
        return Info::fetch()->schedulerLastRanAt;
    }

    /**
     * Returns whether something has run `schedule:run` in the last three minutes.
     *
     * It stays `true` while the scheduler is paused or the system is offline. The scheduler doesn’t
     * record its runs while a Craft update is pending, so it returns `false` from three minutes into a
     * pending update until the scheduler’s first run after it. On `false`, either do the work another
     * way, as garbage collection does, or hide work that only the scheduler can finish, as release
     * scheduling does.
     */
    public function isRunning(): bool
    {
        $lastRanAt = $this->lastRanAt();

        return $lastRanAt !== null && $lastRanAt->getTimestamp() > Date::now()->getTimestamp() - self::TIMEOUT;
    }
}
