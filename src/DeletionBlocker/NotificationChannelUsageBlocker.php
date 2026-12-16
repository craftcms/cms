<?php

declare(strict_types=1);

namespace CraftCms\Cms\DeletionBlocker;

use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Notification\Settings;

use function CraftCms\Cms\t;

/**
 * Reports the notifications that go to a destination channel, which stop going to it once it’s deleted.
 *
 * @since 6.0.0
 */
class NotificationChannelUsageBlocker extends BaseResolvableDeletionBlocker
{
    /** @param array<string, mixed> $config */
    public function __construct(
        protected readonly string $channelHandle,
        protected readonly Settings $settings,
        protected readonly NotificationTypes $types,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    public function getKey(): string
    {
        return 'notifications';
    }

    public function getSummary(): string
    {
        return t('{num, number} {num, plural, =1{notification goes} other{notifications go}} to the channel.', [
            'num' => count($this->getItems()),
        ]);
    }

    public function getResolutionLabel(): string
    {
        return t('Remove it from the notifications');
    }

    protected function getResolvedMessage(): string
    {
        return t('The notifications will stop going to the channel once it’s deleted.');
    }

    protected function defineItems(): array
    {
        $items = [];

        foreach ($this->settings->types as $handle => $type) {
            $channels = $type['channels'] ?? [];

            if (! in_array($this->channelHandle, $channels, true)) {
                continue;
            }

            // Channels that were deleted already don’t count
            $otherChannels = array_filter(
                $channels,
                fn (string $channel): bool => $channel !== $this->channelHandle
                    && (RecipientChannel::tryFrom($channel) !== null || isset($this->settings->channels[$channel])),
            );

            $typeClass = $this->types->getTypeByHandle((string) $handle);

            $items[] = [
                'label' => $typeClass !== null ? $typeClass::label() : (string) $handle,
                'count' => null,
                'description' => $otherChannels !== []
                    ? t('It will still go to its other channels.')
                    : t('It won’t go to any channels.'),
            ];
        }

        return $items;
    }
}
