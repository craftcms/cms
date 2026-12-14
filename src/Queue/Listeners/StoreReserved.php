<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue\Listeners;

use Illuminate\Queue\Events\JobProcessing;

/**
 * @since 6.0.0
 */
readonly class StoreReserved extends ProgressListener
{
    public function handle(JobProcessing $event): void
    {
        $uuid = $this->trackedJobUuid($event);
        if ($uuid === null) {
            return;
        }

        $this->progress->processing($uuid);
    }
}
