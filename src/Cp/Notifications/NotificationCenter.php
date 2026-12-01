<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Notifications;

use Carbon\CarbonInterface;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Cp\Data\NotificationData;
use CraftCms\Cms\Cp\Enums\ButtonVariant;
use CraftCms\Cms\Notification\CraftNotification;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
readonly class NotificationCenter
{
    /** @return list<NotificationData> */
    public function get(): array
    {
        $user = currentUser();

        if ($user === null) {
            return [];
        }

        $notifications = $this->notifications($user);

        if ($notifications === null) {
            return [];
        }

        return $notifications
            ->where('type', CraftNotification::TYPE)
            ->where(fn (Builder $query) => $query
                ->whereNull('read_at')
                // Laravel writes notifications, in the system time zone
                ->orWhere('read_at', '>', now()->subDays(7)->toDateTimeString()))
            ->get()
            ->map(fn (DatabaseNotification $notification): NotificationData => $this->prepare($notification))
            ->all();
    }

    /** @param list<string> $ids */
    public function markAsRead(array $ids): void
    {
        if ($ids === [] || ! ($user = currentUser())) {
            return;
        }

        $notifications = $this->notifications($user);

        if ($notifications === null) {
            return;
        }

        $notifications
            ->reorder()
            ->where('type', CraftNotification::TYPE)
            ->whereIn('id', $ids)
            ->update(['read_at' => now()->toDateTimeString()]);
    }

    /** @return MorphMany<DatabaseNotification, Model>|null */
    private function notifications(CraftUser $user): ?MorphMany
    {
        if (! method_exists($user, 'notifications')) {
            return null;
        }

        return $user->notifications();
    }

    /**
     * Renders a notification’s message as Markdown, which can have lists and other blocks, such as the releases a
     * critical updates notification names, without leaving the last word of a paragraph or list item on its own line.
     */
    private static function messageHtml(string $message): string
    {
        return (string) preg_replace_callback(
            '/<(p|li)>(.*?)<\/\1>/s',
            // A block with markup, such as a link, is left as it is, since its last space can be inside a tag
            fn (array $match): string => str_contains($match[2], '<') ? $match[0] : "<{$match[1]}>".Html::widont($match[2])."</{$match[1]}>",
            Markdown::parse(Html::encode($message)),
        );
    }

    private function prepare(DatabaseNotification $notification): NotificationData
    {
        /** @var array<string, mixed> $data */
        $data = $notification->getAttribute('data');
        /** @var CarbonInterface $createdAt */
        $createdAt = $notification->getAttribute('created_at');

        return new NotificationData(
            id: $notification->id,
            kind: $data['kind'],
            title: isset($data['title']) ? t($data['title']) : null,
            messageHtml: self::messageHtml(t($data['message'])),
            byline: isset($data['byline']) ? t($data['byline']) : null,
            icon: $data['icon'] ?? 'bell',
            image: $data['image'] ?? null,
            imageAlt: isset($data['imageAlt']) ? t($data['imageAlt']) : null,
            url: $data['url'] ?? null,
            buttons: array_map(fn (array $button): NotificationButtonData => new NotificationButtonData(
                label: t($button['label']),
                url: $button['url'],
                target: $button['target'] ?? null,
                icon: $button['icon'] ?? null,
                variant: ButtonVariant::from($button['variant'] ?? ButtonVariant::Solid->value),
            ), $data['buttons']),
            createdAt: $createdAt->toIso8601String(),
            createdAtLabel: I18N::getFormatter()->asRelativeTime($createdAt),
            unread: $notification->getAttribute('read_at') === null,
        );
    }
}
