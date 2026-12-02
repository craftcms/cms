<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use Closure;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\SystemMessage\Mailables\SystemMessageMailable;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;
use UnexpectedValueException;

use function CraftCms\Cms\t;

/**
 * A notification sent through the channels administrators choose for its type, such as the control panel’s notification
 * center, email, or Slack.
 *
 * Notifications that name a {@see notificationType()} go to the channels administrators chose for that type.
 * Those that don’t only appear in the control panel.
 *
 * @since 6.0.0
 */
class CraftNotification extends Notification
{
    /** The `type` of its rows in the `notifications` table, which the control panel’s notification center shows */
    public const string TYPE = 'craft-cp';

    protected string $kind;

    /** @var class-string<NotificationTypeInterface>|null */
    protected ?string $notificationType = null;

    protected string|SerializableClosure|null $title = null;

    protected string|SerializableClosure|null $byline = null;

    protected string|SerializableClosure|null $icon = null;

    protected string|SerializableClosure|null $image = null;

    protected string|SerializableClosure|null $imageAlt = null;

    protected string|SerializableClosure|null $url = null;

    /** @var list<NotificationButtonData>|SerializableClosure */
    protected array|SerializableClosure $buttons = [];

    protected string|SerializableClosure $message;

    /** @param string|Closure(CraftUser): string $message */
    public function __construct(string|Closure $message)
    {
        $this->kind = static::class;
        $this->message = $this->serializable($message);
    }

    /** @return list<class-string> */
    public function via(CraftUser $notifiable): array
    {
        if ($this->notificationType === null) {
            return [DatabaseChannel::class];
        }

        return app(Notifications::class)->channels($this->notificationType);
    }

    /**
     * Rechecks the type’s settings when a queued notification is delivered, so a type disabled or removed from a
     * channel after being queued is not delivered there.
     */
    public function shouldSend(CraftUser $notifiable, string $channel): bool
    {
        return $this->notificationType === null
            || in_array($channel, app(Notifications::class)->channels($this->notificationType), true);
    }

    /**
     * Returns the email sent to recipients through the Email channel, from the `cp_notification` system message, with its
     * first button, or a “View” button for its URL.
     */
    public function toMail(CraftUser $notifiable): SystemMessageMailable
    {
        $url = $this->resolve($this->url, $notifiable);
        $link = $url !== null ? Url::url($url) : null;
        // The first button, as the notification’s main action, or a “View” button for its URL
        $button = $this->resolveButtons($notifiable)[0] ?? null;

        return app(SystemMessages::class)->mailable(
            key: 'cp_notification',
            user: $notifiable->asElement(),
            variables: [
                // Titles and messages can be translation keys, which the control panel translates when it shows them
                'title' => t($this->resolve($this->title, $notifiable) ?? ($this->notificationType !== null ? $this->notificationType::label() : '')),
                'message' => t($this->resolve($this->message, $notifiable)),
                'link' => $link !== null ? Template::raw($link) : null,
                // The mail templates show it after the message, so it isn’t part of the editable body
                'button' => match (true) {
                    $button instanceof NotificationButtonData => ['label' => t($button->label), 'url' => Url::url($button->url)],
                    $link !== null => ['label' => t('View'), 'url' => $link],
                    default => null,
                },
            ],
        );
    }

    /** @return array<string, mixed> */
    public function toDatabase(CraftUser $notifiable): array
    {
        return Arr::whereNotNull([
            'kind' => $this->kind,
            'title' => $this->resolve($this->title, $notifiable),
            'message' => $this->resolve($this->message, $notifiable),
            'byline' => $this->resolve($this->byline, $notifiable),
            'icon' => $this->resolve($this->icon, $notifiable),
            'image' => $this->resolve($this->image, $notifiable),
            'imageAlt' => $this->resolve($this->imageAlt, $notifiable),
            'url' => $this->resolve($this->url, $notifiable),
            'buttons' => collect($this->resolveButtons($notifiable))->toArray(),
        ]);
    }

    public function databaseType(CraftUser $notifiable): string
    {
        return self::TYPE;
    }

    /**
     * Returns the notification’s content for destination channels, such as Slack, which don’t send to a user.
     *
     * Its title, message, URL, and buttons must be plain values rather than closures, since there is no user to resolve them for.
     */
    public function toNotificationMessage(): NotificationMessage
    {
        foreach (['title' => $this->title, 'message' => $this->message, 'url' => $this->url, 'buttons' => $this->buttons] as $name => $value) {
            if ($value instanceof SerializableClosure) {
                throw new LogicException("Notifications sent to destination channels cannot use a closure for {$name}.");
            }
        }

        $type = $this->notificationType;

        return new NotificationMessage(
            title: $this->title ?? ($type !== null ? $type::label() : ''),
            message: $this->message,
            url: $this->url !== null ? Url::url($this->url) : null,
            typeLabel: $type !== null ? $type::label() : '',
            buttons: array_map(static fn (NotificationButtonData $button): NotificationButtonData => new NotificationButtonData(
                label: $button->label,
                url: Url::url($button->url),
                target: $button->target,
                icon: $button->icon,
                variant: $button->variant,
            ), array_values($this->buttons)),
        );
    }

    /** @return class-string<NotificationTypeInterface>|null */
    public function getNotificationType(): ?string
    {
        return $this->notificationType;
    }

    /**
     * Sets the notification’s type, which decides the channels it goes to.
     *
     * @param  class-string<NotificationTypeInterface>  $type
     */
    public function notificationType(string $type): static
    {
        if (! is_subclass_of($type, NotificationTypeInterface::class)) {
            throw new InvalidArgumentException(sprintf('Notification types must implement %s.', NotificationTypeInterface::class));
        }

        $this->notificationType = $type;

        return $this;
    }

    public function kind(string $kind): static
    {
        $this->kind = $kind;

        return $this;
    }

    /** @param string|Closure(CraftUser): string|null $title */
    public function title(string|Closure|null $title): static
    {
        $this->title = $this->serializable($title);

        return $this;
    }

    /** @param string|Closure(CraftUser): string|null $byline */
    public function byline(string|Closure|null $byline): static
    {
        $this->byline = $this->serializable($byline);

        return $this;
    }

    /** @param string|Closure(CraftUser): string|null $icon */
    public function icon(string|Closure|null $icon): static
    {
        $this->icon = $this->serializable($icon);

        return $this;
    }

    /**
     * @param  string|Closure(CraftUser): string  $url
     * @param  string|Closure(CraftUser): string  $alt
     */
    public function image(string|Closure $url, string|Closure $alt): static
    {
        $this->image = $this->serializable($url);
        $this->imageAlt = $this->serializable($alt);

        return $this;
    }

    /** @param string|Closure(CraftUser): string|null $url */
    public function url(string|Closure|null $url): static
    {
        $this->url = $this->serializable($url);

        return $this;
    }

    /** @param list<NotificationButtonData>|Closure(CraftUser): list<NotificationButtonData> $buttons */
    public function buttons(array|Closure $buttons): static
    {
        $this->buttons = $buttons instanceof Closure ? new SerializableClosure($buttons) : $buttons;

        return $this;
    }

    private function serializable(string|Closure|null $value): string|SerializableClosure|null
    {
        return $value instanceof Closure ? new SerializableClosure($value) : $value;
    }

    private function resolve(string|SerializableClosure|null $value, CraftUser $notifiable): mixed
    {
        return $value instanceof SerializableClosure ? $value($notifiable) : $value;
    }

    /** @return array<array-key, mixed> */
    private function resolveButtons(CraftUser $notifiable): array
    {
        if (is_array($this->buttons)) {
            return $this->buttons;
        }

        $buttons = ($this->buttons)($notifiable);

        if (! is_array($buttons)) {
            throw new UnexpectedValueException('CP notification button callbacks must return an array.');
        }

        return $buttons;
    }
}
