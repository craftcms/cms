<?php

declare(strict_types=1);

namespace CraftCms\Cms\Release\Notifications;

use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\User\Conditions\PermissionConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;

use function CraftCms\Cms\t;

/**
 * The notification type of {@see ReleaseFailed}.
 *
 * @since 6.0.0
 */
class ReleaseFailedNotificationType extends NotificationType implements SiteWideNotificationTypeInterface
{
    public static function handle(): string
    {
        return 'craft:releaseFailed';
    }

    public static function label(): string
    {
        return t('Release publication failed');
    }

    public static function description(): ?string
    {
        return t('Sent when a scheduled release can’t be published.');
    }

    public static function recipientsLabel(): string
    {
        return t('Users who can manage releases');
    }

    public static function defaultRecipientCondition(): UserCondition
    {
        return new UserCondition(User::class, [
            'conditionRules' => [
                ['class' => PermissionConditionRule::class, 'value' => 'manageReleases'],
            ],
        ]);
    }
}
