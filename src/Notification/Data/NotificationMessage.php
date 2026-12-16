<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification\Data;

use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;

use function CraftCms\Cms\t;

/**
 * The content of a notification, which channel types turn into their own messages.
 *
 * @see ChannelTypeInterface::message()
 * @since 6.0.0
 */
readonly class NotificationMessage
{
    /**
     * @param  string  $title  The notification’s title, such as “Release publication failed”
     * @param  string  $message  The notification’s message, as Markdown
     * @param  string|null  $url  An absolute URL to act on the notification
     * @param  string  $typeLabel  The label of the notification’s type
     * @param  list<NotificationButtonData>  $buttons  Actions on the notification, with absolute URLs
     */
    public function __construct(
        public string $title,
        public string $message,
        public ?string $url = null,
        public string $typeLabel = '',
        public array $buttons = [],
    ) {}

    /**
     * Returns the notification’s actions: its buttons, or a “View” action for its URL when it has no buttons.
     *
     * @return list<NotificationButtonData>
     */
    public function actions(): array
    {
        if ($this->buttons !== [] || $this->url === null) {
            return $this->buttons;
        }

        return [new NotificationButtonData(t('View'), $this->url)];
    }
}
