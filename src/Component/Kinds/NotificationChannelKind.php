<?php

declare(strict_types=1);

namespace CraftCms\Cms\Component\Kinds;

use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Ui\SettingsSchema;

/**
 * Notification channel types.
 *
 * @since 6.0.0
 */
readonly class NotificationChannelKind implements ComponentKind
{
    public function __construct(
        private ChannelTypes $channelTypes,
        private SettingsSchema $settingsSchema,
    ) {}

    public static function handle(): string
    {
        return 'notification-channel';
    }

    public function description(): string
    {
        return 'Notification channel types, which send site-wide notifications to one destination each.';
    }

    public function usage(): string
    {
        return 'configuration_* with type: notification-channels takes the type’s handle as a channel’s type and its settings as the channel’s settings.';
    }

    public function scope(): ?string
    {
        return null;
    }

    public function types(?string $scope): array
    {
        return collect($this->channelTypes->all())
            ->map(static fn (ChannelTypeInterface $type, string $handle): array => ['type' => $handle, 'name' => $type->label()])
            ->sortBy('name')
            ->values()
            ->all();
    }

    public function describe(string $type, ?string $scope): array
    {
        $channelType = $this->channelTypes->make($type);
        assert($channelType !== null);

        return ['settingsSchema' => $this->settingsSchema->fromUi($channelType->settingsUi(), $channelType->getSettings())];
    }
}
