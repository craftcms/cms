<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Notifications;

use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;

use function CraftCms\Cms\t;

/**
 * The notification type of {@see ActivityMentionNotification}.
 *
 * @since 6.0.0
 */
class MentionNotificationType extends NotificationType
{
    public static function handle(): string
    {
        return 'craft:mention';
    }

    public static function label(): string
    {
        return t('Mentioned in a comment');
    }

    public static function description(): ?string
    {
        return t('Sent when someone mentions a user in a comment.');
    }

    public static function recipientsLabel(): string
    {
        return t('The mentioned user');
    }

    #[\Override]
    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel, RecipientChannel::Email];
    }

    #[\Override]
    public static function systemMessages(): array
    {
        return ['comment_mention'];
    }
}
