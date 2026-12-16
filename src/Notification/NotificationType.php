<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Enums\RecipientChannel;

/**
 * Base class for notification types.
 *
 * ```php
 * class OrderPlacedNotificationType extends NotificationType implements SiteWideNotificationTypeInterface
 * {
 *     public static function handle(): string
 *     {
 *         return 'commerce:orderPlaced';
 *     }
 *
 *     public static function label(): string
 *     {
 *         return t('Order placed', category: 'commerce');
 *     }
 *
 *     public static function recipientsLabel(): string
 *     {
 *         return t('Users who can manage orders', category: 'commerce');
 *     }
 *
 *     public static function defaultRecipientCondition(): UserCondition
 *     {
 *         return new UserCondition(User::class, [
 *             'conditionRules' => [
 *                 ['class' => PermissionConditionRule::class, 'value' => 'commerce-manageOrders'],
 *             ],
 *         ]);
 *     }
 * }
 * ```
 *
 * Notifications name their type with {@see CraftNotification::notificationType()}.
 *
 * @since 6.0.0
 */
abstract class NotificationType implements NotificationTypeInterface
{
    public static function description(): ?string
    {
        return null;
    }

    public static function defaultChannels(): array
    {
        return [RecipientChannel::ControlPanel];
    }

    public static function systemMessage(): ?string
    {
        return 'cp_notification';
    }
}
