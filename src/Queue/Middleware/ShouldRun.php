<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Middleware;

use Closure;
use CraftCms\Cms\Queue\Job;

/**
 * Laravel queue middleware that checks if a job should still run.
 *
 * If the job's progress entry is missing or cancelled, the job
 * will be deleted from the queue without executing, and its `cancelled()`
 * method will be called.
 *
 * @since 6.0.0
 */
class ShouldRun
{
    public function handle(object $job, Closure $next): void
    {
        if (! $job instanceof Job) {
            $next($job);

            return;
        }

        if (! $job->shouldStillRun()) {
            $job->job?->delete();
            $job->cancelled();

            return;
        }

        $next($job);
    }
}
