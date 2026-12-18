<?php

declare(strict_types=1);

namespace CraftCms\Cms\Config;

/**
 * Settings for Craft’s queue jobs.
 *
 * @since 6.0.0
 */
class QueueConfig extends BaseConfig
{
    /**
     * Whether Craft should run pending queue jobs from the browser while no queue worker is running.
     *
     * Craft stops running jobs from the browser while `queue:work` workers on the default queue connection have polled
     * both the `name` and `lowPriorityName` queues in the last three minutes, as long as the workers and the web server
     * share a cache store. Run a worker such as `php artisan queue:work` kept running by Supervisor or systemd, or run
     * `queue:work --stop-when-empty` every minute. Craft can’t detect a worker run with `--once`, and keeps running jobs
     * from the browser alongside it. Include `name` and `lowPriorityName` in the worker’s `--queue` option when they’re
     * customized. Disable it on servers where PHP’s `flush()` doesn’t work, such as Win32 or Apache with mod_deflate or
     * mod_gzip.
     */
    public bool $runAutomatically = true;

    /** The name of the queue Craft jobs are sent to. */
    public string $name = 'default';

    /** The name of the queue lower-priority Craft jobs are sent to. */
    public string $lowPriorityName = 'default';

    /** @var list<string> The names of the queues whose jobs have their progress tracked. */
    public array $trackedNames = ['default'];

    public function tracks(string $queue): bool
    {
        return in_array($queue, $this->trackedNames, true);
    }

    public function runAutomatically(bool $value = true): self
    {
        $this->runAutomatically = $value;

        return $this;
    }

    public function name(string $value): self
    {
        $this->name = $value;

        return $this;
    }

    public function lowPriorityName(string $value): self
    {
        $this->lowPriorityName = $value;

        return $this;
    }

    /** @param list<string> $value */
    public function trackedNames(array $value): self
    {
        $this->trackedNames = array_values($value);

        return $this;
    }
}
