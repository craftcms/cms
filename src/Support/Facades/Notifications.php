<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static bool send(\CraftCms\Cms\Notification\CraftNotification $notification, mixed $notifiables = null)
 * @method static array channels(string $type)
 * @method static \Illuminate\Support\Collection recipients(string $type)
 *
 * @see \CraftCms\Cms\Notification\Notifications
 */
class Notifications extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Notification\Notifications::class;
    }
}
