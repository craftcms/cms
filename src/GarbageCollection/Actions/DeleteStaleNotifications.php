<?php

declare(strict_types=1);

namespace CraftCms\Cms\GarbageCollection\Actions;

use CraftCms\Cms\Notification\CraftNotification;
use Illuminate\Notifications\DatabaseNotification;

/**
 * @since 6.0.0
 */
class DeleteStaleNotifications extends GarbageCollectionAction
{
    public function __invoke(): void
    {
        $this->components->task(
            'deleting stale notifications',
            fn () => DatabaseNotification::query()
                ->where('type', CraftNotification::TYPE)
                // Laravel writes notifications, in the system time zone
                ->where('read_at', '<', now()->subDays(7)->toDateTimeString())
                ->delete(),
        );
    }
}
