<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Contracts;

use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Collection;

/**
 * A notification type about the whole site, such as a failed release, whose recipients administrators can choose.
 *
 * {@see Notifications::send()} sends notifications of these types to the recipients administrators chose, without notifiables.
 *
 * @since 6.0.0
 */
interface SiteWideNotificationTypeInterface extends NotificationTypeInterface
{
    /**
     * Returns the active users who receive notifications of this type when an administrator hasn’t chosen any.
     *
     * @return Collection<int, User>
     */
    public static function defaultRecipients(): Collection;
}
