<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health\Notifications;

use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Collection;

use function CraftCms\Cms\t;

/**
 * Base class for the notification types health checks send when they fail. By default, they are delivered to
 * administrators in the control panel and by email until an administrator configures them otherwise.
 *
 * @since 6.0.0
 */
abstract class HealthCheckNotificationType extends NotificationType implements SiteWideNotificationTypeInterface
{
    public static function recipientsLabel(): string
    {
        return t('Admins');
    }

    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel, RecipientChannel::Email];
    }

    public static function defaultRecipients(): Collection
    {
        return User::find()->admin()->status(User::STATUS_ACTIVE)->collect()->values();
    }
}
