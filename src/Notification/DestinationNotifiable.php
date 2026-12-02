<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;

/**
 * The on-demand recipient of a {@see DestinationNotification}, which routes it to its channel’s destination
 * whatever name the Laravel channel asks for, such as `slack` or `telegram`.
 *
 * @internal
 *
 * @since 6.0.0
 */
class DestinationNotifiable extends AnonymousNotifiable
{
    #[\Override]
    public function routeNotificationFor($driver, ?Notification $notification = null): mixed
    {
        return $notification instanceof DestinationNotification
            ? $notification->channel()?->route()
            : null;
    }
}
