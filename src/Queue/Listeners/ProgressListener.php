<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Listeners;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Queue\Contracts\DescribableJob;
use CraftCms\Cms\Queue\JobProgress;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Queue;

/**
 * @since 6.0.0
 */
abstract readonly class ProgressListener
{
    public function __construct(
        protected GeneralConfig $generalConfig,
        protected JobProgress $progress,
    ) {}

    protected function shouldTrackQueue(?string $queueName): bool
    {
        return $this->generalConfig->queue->tracks($queueName ?? Queue::getConfig()['queue'] ?? $this->generalConfig->queue->name);
    }

    protected function trackedJobUuid(JobProcessing|JobProcessed|JobFailed $event): ?string
    {
        $job = $event->job;
        if (! $job instanceof SyncJob) {
            return $this->shouldTrackQueue($job->getQueue()) ? $this->jobUuid($job->payload()) : null;
        }

        // Sync jobs have no JobQueued event. Only setProgress() starts tracking them.
        if ($event instanceof JobProcessing) {
            return null;
        }

        $uuid = $this->jobUuid($job->payload());

        return $uuid !== null && $this->progress->exists($uuid) ? $uuid : null;
    }

    /**
     * @param  array{uuid?: string, id?: string}  $payload
     */
    protected function jobUuid(array $payload): ?string
    {
        return $payload['uuid'] ?? $payload['id'] ?? null;
    }

    protected function jobDescription(mixed $job): string
    {
        if ($job instanceof DescribableJob) {
            return $job->getDescription();
        }

        if (is_object($job)) {
            return $job::class;
        }

        return 'Unknown job';
    }
}
