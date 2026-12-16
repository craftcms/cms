<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Contracts;

use CraftCms\Cms\Notification\ChannelType;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Contracts\Validatable;

/**
 * A kind of channel that sends notifications to one fixed destination, such as a Slack channel, through a Laravel
 * notification channel.
 *
 * Each channel an administrator creates is an instance of its type, holding that channel’s settings. Extend
 * {@see ChannelType}, or define a type without a class with {@see ChannelTypes::extend()}.
 *
 * @since 6.0.0
 */
interface ChannelTypeInterface extends Validatable
{
    /**
     * Returns the type’s unique handle, such as `slack`.
     */
    public function handle(): string;

    /**
     * Returns the type’s label, shown to administrators.
     */
    public function label(): string;

    /**
     * Returns the type’s icon, as a Craft icon name such as `slack`.
     */
    public function icon(): string;

    /**
     * Returns the Laravel notification channel that sends the messages.
     */
    public function laravelChannel(): string;

    /**
     * Returns the fields for the channel’s settings.
     */
    public function settingsUi(UiContext $context = new UiContext): Ui;

    /**
     * Returns the channel’s settings, for storage in project config.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array;

    /**
     * Returns the names of the settings that hold credentials, such as a webhook URL or an API token. MCP clients
     * get them redacted.
     *
     * @return list<string>
     */
    public function sensitiveSettings(): array;

    /**
     * Returns where the Laravel channel sends to, such as a webhook URL or a phone number.
     */
    public function route(): mixed;

    /**
     * Returns the message the Laravel channel sends, such as a `SlackMessage`.
     */
    public function message(NotificationMessage $message): mixed;
}
