<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Notifications\CpNotification;
use CraftCms\Cms\Notification\Contracts\ChannelTypeInterface;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Contracts\SiteWideNotificationTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Notification\Enums\RecipientChannel;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserGroups;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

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
     * Sends a notification of a site-wide type to the type’s recipients.
     *
     * Notifications of other types are sent the usual Laravel way, such as with `$user->notify()`.
     *
     * @return bool Whether the notification was sent to anyone
     */
    public function send(CpNotification $notification): bool
    {
        $type = $notification->getNotificationType();

        if ($type === null || ! is_subclass_of($type, SiteWideNotificationTypeInterface::class)) {
            throw new InvalidArgumentException(sprintf('Only notifications of site-wide types can be sent with %s::send().', self::class));
        }

        if (! $this->settings()->isEnabled($type)) {
            return false;
        }

        $recipients = $this->recipients($type);
        $destinations = $this->settings()->destinations($type);

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }

        if ($destinations !== []) {
            $message = $notification->toNotificationMessage();

            foreach ($destinations as $handle) {
                Notification::send(new DestinationNotifiable, new DestinationNotification($message, $handle));
            }
        }

        return $recipients->isNotEmpty() || $destinations !== [];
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
