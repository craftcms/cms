<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

/**
 * Settings for Craft’s scheduled tasks.
 *
 * @since 6.0.0
 */
class SchedulerConfig extends BaseConfig
{
    /**
     * Whether site requests should run Craft’s due scheduled tasks, such as publishing scheduled releases, when
     * Laravel’s scheduler isn’t running.
     *
     * Craft runs its scheduled tasks every minute from Laravel’s scheduler:
     *
     * ```cron
     * * * * * * cd /path/to/project && php artisan schedule:run
     * ```
     *
     * When the scheduler hasn’t run in the last three minutes, site requests check for due tasks at most once a minute,
     * and run them after the response is sent. Disable this if web requests have short time limits or can’t write to
     * the database, and make sure the scheduler runs instead.
     */
    public bool $runAutomatically = true;

    public function runAutomatically(bool $value = true): self
    {
        $this->runAutomatically = $value;

        return $this;
    }
}
