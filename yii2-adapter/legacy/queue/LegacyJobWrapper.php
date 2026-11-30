<?php

/**
 * @link https://craftcms.com/
 *
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue;

use Craft;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Contracts\DescribableJob;
use CraftCms\Cms\Queue\JobProgress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Wraps legacy Craft queue jobs (implementing JobInterface) as Laravel ShouldQueue jobs.
 *
 * This allows existing plugins and legacy code using the Yii2-style jobs to continue
 * working with Laravel's queue system.
 *
 * @internal
 * @deprecated 6.0.0
 */
class LegacyJobWrapper implements DescribableJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The number of seconds the job can run before timing out.
     */
    public int $timeout = 300;

    public function __construct(
        private readonly JobInterface $legacyJob,
    ) {
        $this->queue = Cms::config()->queue->name;

        if (method_exists($this->legacyJob, 'getTtr')) {
            $this->timeout = $this->legacyJob->getTtr();
        }
    }

    public function handle(): void
    {
        $uuid = $this->trackedUuid();

        // Skip jobs that were cancelled from the Queue Manager before they ran
        if ($uuid !== null && !app(JobProgress::class)->exists($uuid)) {
            $this->job?->delete();

            // A first batch that's cancelled before its first attempt hasn't started the run
            if ($this->legacyJob instanceof BaseBatchedJob && ($this->legacyJob->batchIndex > 0 || $this->attempts() > 1)) {
                $this->legacyJob->handleStop();
            }

            return;
        }

        $queue = Craft::$app->getQueue();

        if (!$queue instanceof QueueComponent) {
            $this->legacyJob->execute($queue);
            return;
        }

        // Let the job check whether it's been cancelled, via `$queue->getJobId()` and `isReserved()`
        $previousJobId = $queue->getJobId();
        $queue->setJobId($uuid);

        try {
            $this->legacyJob->execute($queue);
        } finally {
            $queue->setJobId($previousJobId);
        }
    }

    /**
     * Returns the job's UUID if it has a progress entry that can be cancelled from the Queue Manager.
     */
    private function trackedUuid(): ?string
    {
        if ($this->job === null || $this->job->getConnectionName() === 'sync') {
            return null;
        }

        return $this->job->uuid();
    }

    /**
     * Called by Laravel when the job fails, on a copy of the job rebuilt from its queued payload.
     */
    public function failed(?Throwable $e): void
    {
        // A timed-out job is failed from the worker's timeout handler, and one whose worker died
        // is failed by the next worker, where cleanup would run without a time limit
        if ($e instanceof MaxAttemptsExceededException) {
            return;
        }

        if ($this->legacyJob instanceof BaseBatchedJob) {
            $this->legacyJob->handleStop();
        }
    }

    public function getDescription(): string
    {
        return $this->legacyJob->getDescription() ?? $this->legacyJob::class;
    }

    /**
     * Returns the legacy job instance.
     */
    public function getLegacyJob(): JobInterface
    {
        return $this->legacyJob;
    }

    /**
     * Updates the progress for this job.
     *
     * Called by LegacyQueueAdapter when the legacy job calls setProgress().
     */
    public function updateProgress(int $progress, ?string $label = null): void
    {
        $uuid = $this->job?->uuid();

        if ($uuid === null) {
            return;
        }

        app(JobProgress::class)->setProgress(
            uid: $uuid,
            description: $this->getDescription(),
            progress: $progress,
            label: $label,
        );
    }
}
