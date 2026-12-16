<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Contracts;

use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\User\Conditions\PermissionConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;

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
     * Returns the condition that chooses who receives notifications of this type, from the active users, until an
     * administrator changes it. Administrators start from it when they edit the type’s recipients.
     *
     * Use rules that are selectable in every Craft edition, such as {@see PermissionConditionRule}, since a condition
     * can’t be built with rules that aren’t.
     *
     * ```php
     * return new UserCondition(User::class, [
     *     'conditionRules' => [
     *         ['class' => PermissionConditionRule::class, 'value' => 'commerce-manageOrders'],
     *     ],
     * ]);
     * ```
     */
    public static function defaultRecipientCondition(): UserCondition;
}
