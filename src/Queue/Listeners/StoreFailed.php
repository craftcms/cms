<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Listeners;

use Illuminate\Queue\Events\JobFailed;

/**
 * @since 6.0.0
 */
readonly class StoreFailed extends ProgressListener
{
    public function handle(JobFailed $event): void
    {
        $uuid = $this->trackedJobUuid($event);
        if ($uuid === null) {
            return;
        }

        $this->progress->failed(
            uid: $uuid,
            error: $event->exception->getMessage(),
        );
    }
}
