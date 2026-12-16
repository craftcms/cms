<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;

/**
 * The base class of the notification types a {@see UserReviewNotification} can have, one for each workflow event.
 *
 * It implements the interface rather than extending {@see NotificationType}, so that each
 * type must name the system message its event’s email uses.
 *
 * @since 6.0.0
 */
abstract class UserReviewNotificationType implements NotificationTypeInterface
{
    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel, RecipientChannel::Email];
    }

    abstract public static function systemMessage(): string;
}
