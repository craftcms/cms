<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\TestClasses\TestPlugin\src\Notifications;

use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\NotificationType;
use CraftCms\Cms\User\Conditions\PermissionConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;

/**
 * A notification type that a plugin registers, which the workbench shows on the Notifications page.
 */
class ImportFinishedNotificationType extends NotificationType implements SiteWideNotificationTypeInterface
{
    public static function handle(): string
    {
        return 'test-plugin:importFinished';
    }

    public static function label(): string
    {
        return 'Import finished';
    }

    public static function description(): ?string
    {
        return 'Sent when a product import finishes or fails.';
    }

    public static function recipientsLabel(): string
    {
        return 'Users who can view the system report';
    }

    public static function defaultRecipientCondition(): UserCondition
    {
        return new UserCondition(User::class, [
            'conditionRules' => [['class' => PermissionConditionRule::class, 'value' => 'utility:system-report']],
        ]);
    }
}
