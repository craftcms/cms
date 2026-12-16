<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use RuntimeException;

use function CraftCms\Cms\t;

/**
 * Routes notifications to the channels and recipients administrators chose for their types.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class Notifications
{
    /**
     * Sends a notification through the channels administrators chose for its type.
     *
     * Notifications of site-wide types go to the recipients administrators chose, and to the type’s destination channels, so
     * they take no notifiables. Other notifications go to the given notifiables:
     *
     * ```php
     * Notifications::send(new ReleaseFailed($release, $error));
     * Notifications::send(new OrderAssigned($order), $user);
     * ```
     *
     * @param  mixed  $notifiables  A notifiable or a list of them, such as users. Required unless the notification’s
     *                              type is site-wide.
     * @return bool Whether the notification was sent to anyone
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
        $destinations = $this->settings()->destinations($type);

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        if ($destinations !== []) {
            $message = $notification->toNotificationMessage();

            foreach ($destinations as $handle) {
                Notification::send(new DestinationNotifiable, new DestinationNotification($message, $handle, notificationType: $type));
            }
        }

        return $recipients->isNotEmpty() || $destinations !== [];
    }

    /**
     * Sends a test notification through a channel right away, so administrators can check its settings before saving them.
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
     * Returns the active users a site-wide type goes to: those who match the recipient condition an administrator
     * chose, or the type’s default recipient condition when they haven’t chosen any rules.
     *
     * A condition that can’t be loaded, such as one with a rule from an uninstalled plugin, matches no one, so a
     * notification meant for a few users doesn’t go to all of them.
     *
     * @param  class-string<SiteWideNotificationTypeInterface>  $type
     * @return Collection<int, User>
     */
    public function recipients(string $type): Collection
    {
        $config = $this->settings()->recipientCondition($type);

        try {
            $condition = $config !== null ? app(Conditions::class)->createCondition($config) : $type::defaultRecipientCondition();
        } catch (InvalidArgumentException) {
            return new Collection;
        }

        if (! $condition instanceof UserCondition) {
            return new Collection;
        }

        $query = User::find()->status(User::STATUS_ACTIVE);
        $condition->modifyQuery($query);

        // The query skips rules that are misconfigured, so check each user against every rule. A misconfigured rule
        // matches no one.
        return $query->collect()
            ->filter(function (mixed $user) use ($condition): bool {
                try {
                    return $user instanceof User && $condition->matchElement($user);
                } catch (RuntimeException) {
                    return false;
                }
            })
            ->values();
    }

    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
