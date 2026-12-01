<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserGroups;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Routes notifications to the channels and recipients admins chose for their types.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class Notifications
{
    public function __construct(
        private UserGroups $userGroups,
    ) {}

    /**
     * Sends a notification through the channels admins chose for its type.
     *
     * Notifications of site-wide types go to the recipients admins chose, and to the type’s destination channels, so
     * they take no notifiables. Other notifications go to the given notifiables:
     *
     * ```php
     * Notifications::send(new ReleaseFailed($release, $error));
     * Notifications::send(new OrderAssigned($order), $user);
     * ```
     *
     * @param  mixed  $notifiables  A notifiable or a list of them, such as users. Required unless the notification’s
     *                              type is site-wide.
     *                              A site-wide notification goes to each recipient through each channel, and to each destination, separately, so
     *                              one that fails, such as an email server that’s down, doesn’t stop the rest. Each failure is reported.
     * @return bool Whether the notification was sent to anyone. For site-wide types, whether it reached anyone through
     *              at least one channel.
     */
    public function send(CraftNotification $notification, mixed $notifiables = null): bool
    {
        $type = $notification->getNotificationType();
        $isSiteWide = $type !== null && is_subclass_of($type, SiteWideNotificationTypeInterface::class);

        if ($isSiteWide && $notifiables !== null) {
            throw new InvalidArgumentException(sprintf('Notifications of site-wide types go to the recipients admins chose, so %s::send() doesn’t take notifiables for them.', self::class));
        }

        if (! $isSiteWide && $notifiables === null) {
            throw new InvalidArgumentException(sprintf('%s::send() needs notifiables for notifications of types that aren’t site-wide.', self::class));
        }

        if ($type !== null && ! $this->settings()->isEnabled($type)) {
            return false;
        }

        if (! $isSiteWide) {
            // Like Laravel, only arrays and collections are lists. Elements are iterable over their attributes.
            $notifiables = is_array($notifiables) || $notifiables instanceof Collection ? collect($notifiables) : collect([$notifiables]);

            if ($notifiables->isNotEmpty()) {
                Notification::send($notifiables, $notification);
            }

            return $notifiables->isNotEmpty();
        }

        $recipients = $this->recipients($type);

        $delivered = false;
        // $send returns false when it had nothing to send to
        $deliver = function (callable $send) use (&$delivered): void {
            try {
                if ($send() !== false) {
                    $delivered = true;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        };

        if ($recipients->isNotEmpty() && $this->channels($type) !== []) {
            if ($notification instanceof ShouldQueue) {
                // Queued deliveries fail later, in their own jobs
                $deliver(fn () => Notification::send($recipients, $notification));
            } else {
                foreach ($recipients as $recipient) {
                    // The notification can choose each recipient’s channels, as Laravel lets it when it sends to all of them
                    foreach ($notification->via($recipient) as $channel) {
                        $deliver(fn () => Notification::sendNow($recipient, $notification, [$channel]));
                    }
                }
            }
        }

        $message = null;

        foreach ($this->settings()->destinations($type) as $handle) {
            $deliver(function () use ($notification, $type, $handle, &$message): bool {
                // A destination whose channel type isn’t registered, such as one from an uninstalled plugin, can’t be
                // sent to, and one whose type can’t be made from its settings fails without keeping the others from it
                if ($this->destination($handle) === null) {
                    return false;
                }

                $message ??= $notification->toNotificationMessage();
                Notification::send(new DestinationNotifiable, new DestinationNotification($message, $handle, notificationType: $type));

                return true;
            });
        }

        return $delivered;
    }

    /**
     * Sends a test notification through a channel right away, so admins can check its settings before saving them.
     */
    public function sendTest(ChannelTypeInterface $channel): void
    {
        Notification::sendNow(new DestinationNotifiable, new DestinationNotification(
            new NotificationMessage(
                title: t('Test notification'),
                message: t('This channel can send notifications from {site}.', ['site' => Cms::systemName()]),
                url: Url::cpUrl('settings/notifications'),
            ),
            unsavedChannel: $channel,
        ));
    }

    /**
     * Returns a destination channel configured with its saved settings, or `null` when it doesn’t exist or its
     * type isn’t registered.
     */
    public function destination(string $handle): ?ChannelTypeInterface
    {
        $channel = $this->settings()->channels[$handle] ?? null;

        if ($channel === null) {
            return null;
        }

        return app(ChannelTypes::class)->make((string) ($channel['type'] ?? ''), $channel['settings'] ?? []);
    }

    /**
     * Returns the Laravel channels a notification of the type goes through, or none when the type is disabled.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     * @return list<class-string>
     */
    public function channels(string $type): array
    {
        $settings = $this->settings();

        if (! $settings->isEnabled($type)) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (RecipientChannel $channel): string => $channel->laravelChannel(),
            $settings->channels($type),
        )));
    }

    /**
     * Returns the active users a site-wide type goes to: those in the user groups an admin chose, or the type’s
     * default recipients when an admin hasn’t chosen any, or every group they chose was deleted.
     *
     * @param  class-string<SiteWideNotificationTypeInterface>  $type
     * @return Collection<int, User>
     */
    public function recipients(string $type): Collection
    {
        $selected = $this->settings()->recipients($type);
        $includeAdmins = in_array(Settings::ADMINS, $selected ?? [], true);
        $groupIds = collect($selected ?? [])
            ->reject(fn (string $uid): bool => $uid === Settings::ADMINS)
            ->map(fn (string $uid): ?int => $this->userGroups->getGroupByUid($uid)?->id)
            ->filter()
            ->values()
            ->all();

        if (! $includeAdmins && $groupIds === []) {
            return $type::defaultRecipients()->values();
        }

        $users = new Collection;

        if ($includeAdmins) {
            $users = $users->merge(User::find()->admin()->status(User::STATUS_ACTIVE)->collect());
        }

        if ($groupIds !== []) {
            $users = $users->merge(User::find()->groupId($groupIds)->status(User::STATUS_ACTIVE)->collect());
        }

        return $users
            ->whereInstanceOf(User::class)
            ->unique(fn (User $user): ?int => $user->id)
            ->values();
    }

    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
