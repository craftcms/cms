<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use BadMethodCallException;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

/**
 * Sends a notification’s content to one destination channel, such as a Slack channel.
 *
 * Laravel channels call a `toX()` method for their message, such as `toSlack()`. This class answers each of them
 * with the channel type’s {@see ChannelTypeInterface::message()}.
 *
 * @internal
 *
 * @since 6.0.0
 */
class DestinationNotification extends Notification implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  string|null  $channelHandle  The channel to send to, resolved from the notification settings when sent
     * @param  ChannelTypeInterface|null  $unsavedChannel  A channel to send to right away instead, such as for a test
     * @param  class-string<NotificationTypeInterface>|null  $notificationType  The type the notification was sent for
     */
    public function __construct(
        public readonly NotificationMessage $message,
        public readonly ?string $channelHandle = null,
        private readonly ?ChannelTypeInterface $unsavedChannel = null,
        public readonly ?string $notificationType = null,
    ) {
        $this->queue = Cms::config()->queue->name;
    }

    public function channel(): ?ChannelTypeInterface
    {
        if ($this->unsavedChannel !== null) {
            return $this->unsavedChannel;
        }

        return $this->channelHandle !== null
            ? app(Notifications::class)->destination($this->channelHandle)
            : null;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channel = $this->channel();

        return $channel !== null ? [$channel->laravelChannel()] : [];
    }

    /**
     * Skips a queued delivery when, after it was queued, its channel was deleted or changed to a type that sends
     * through another Laravel channel, or its notification type was turned off or taken off the channel.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($this->channel()?->laravelChannel() !== $channel) {
            return false;
        }

        if ($this->unsavedChannel !== null || $this->notificationType === null) {
            return true;
        }

        $settings = app(Settings::class);

        return $settings->isEnabled($this->notificationType)
            && in_array($this->channelHandle, $settings->destinations($this->notificationType), true);
    }

    /** @param array<array-key, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        if (str_starts_with($method, 'to') && ($channel = $this->channel()) !== null) {
            return $channel->message($this->message);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $method));
    }
}
