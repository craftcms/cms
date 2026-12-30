<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Listeners;

use Illuminate\Queue\Events\JobProcessed;

/**
 * @since 6.0.0
 */
readonly class StoreCompleted extends ProgressListener
{
    public function handle(JobProcessed $event): void
    {
        $uuid = $this->trackedJobUuid($event);
        if ($uuid === null) {
            return;
        }

        $this->progress->completed($uuid);
    }
}
