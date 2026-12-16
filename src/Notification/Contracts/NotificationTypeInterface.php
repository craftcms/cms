<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Contracts;

use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationType;

/**
 * A kind of notification that Craft or a plugin sends, which administrators route to channels.
 *
 * Extend {@see NotificationType} rather than implementing this directly. Types whose recipients
 * administrators can choose implement {@see SiteWideNotificationTypeInterface} instead.
 *
 * @since 6.0.0
 */
interface NotificationTypeInterface
{
    /**
     * Returns the type’s globally unique handle, such as `craft:mention` or `commerce:orderPlaced`.
     *
     * Prefix it with your plugin handle. It may only contain letters, numbers,
     * underscores, hyphens, and colons, and must start with a letter.
     */
    public static function handle(): string;

    /**
     * Returns the type’s label, shown to administrators.
     */
    public static function label(): string;

    /**
     * Returns a description of the type, shown to administrators.
     */
    public static function description(): ?string;

    /**
     * Returns who receives notifications of this type, shown to administrators, such as “The mentioned user”.
     */
    public static function recipientsLabel(): string;

    /**
     * Returns the channels notifications of this type go to until an administrator chooses others.
     *
     * @return list<RecipientChannel>
     */
    public static function defaultChannels(): array;

    /**
     * Returns the key of the system message its emails use, which administrators can edit from the type’s settings,
     * or `null` if it doesn’t have one to edit.
     *
     * Notifications without their own `toMail()` method use the shared `cp_notification` message.
     */
    public static function systemMessage(): ?string;
}
