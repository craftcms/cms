<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Release\Notifications\ReleaseFailedNotificationType;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use CraftCms\Cms\Workflow\UserReview\ApprovedNotificationType;
use CraftCms\Cms\Workflow\UserReview\ChangesRequestedNotificationType;
use CraftCms\Cms\Workflow\UserReview\InvalidatedNotificationType;
use CraftCms\Cms\Workflow\UserReview\ReviewCommentedNotificationType;
use CraftCms\Cms\Workflow\UserReview\ReviewRequestedNotificationType;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Registers notification types, keyed by their handles.
 *
 * ```php
 * public function boot(NotificationTypes $types): void
 * {
 *     $types->register(OrderPlacedNotificationType::class);
 * }
 * ```
 *
 * @extends TypeRegistry<NotificationTypeInterface>
 *
 * @since 6.0.0
 */
#[Singleton]
class NotificationTypes extends TypeRegistry
{
    /**
     * The pattern notification type handles follow: a prefix, such as a plugin handle, then a colon and a name.
     * The control panel’s notification routes accept only these handles.
     */
    public const string HANDLE_PATTERN = '[a-zA-Z][a-zA-Z0-9_\-]*:[a-zA-Z0-9_\-:]+';

    protected const string CONTRACT = NotificationTypeInterface::class;

    protected const array DEFAULT_TYPES = [
        MentionNotificationType::class,
        ReviewRequestedNotificationType::class,
        ReviewCommentedNotificationType::class,
        ChangesRequestedNotificationType::class,
        ApprovedNotificationType::class,
        InvalidatedNotificationType::class,
        ReleaseFailedNotificationType::class,
    ];

    /**
     * @return Collection<string, class-string<NotificationTypeInterface>>
     */
    public function typesByHandle(): Collection
    {
        return $this->typesByIdentity();
    }

    /**
     * @return class-string<NotificationTypeInterface>|null
     */
    public function getTypeByHandle(string $handle): ?string
    {
        return $this->typeByIdentity($handle);
    }

    /** @param class-string<NotificationTypeInterface> $type */
    #[\Override]
    protected function identity(string $type): string
    {
        $handle = $type::handle();

        if (! preg_match('/^'.self::HANDLE_PATTERN.'$/', $handle)) {
            throw new InvalidArgumentException("The notification type handle [{$handle}] must be a prefix and a name separated by a colon, such as `commerce:orderPlaced`, with only letters, numbers, underscores, and hyphens, and must start with a letter.");
        }

        return $handle;
    }
}
