<?php

declare(strict_types=1);

namespace CraftCms\Cms\Notification;

use CraftCms\Cms\Component\TypeRegistry;
use CraftCms\Cms\Notification\Contracts\NotificationTypeInterface;
use CraftCms\Cms\Release\Notifications\ReleaseFailedNotificationType;
use CraftCms\Cms\User\Notifications\MentionNotificationType;
use CraftCms\Cms\Workflow\UserReview\UserReviewNotificationType;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Registers notification types, keyed by their handles.
 *
 * ```php
 * public function boot(NotificationTypes $types): void
 * {
 *     $types->register(OrderPlaced::class);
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
    protected const string CONTRACT = NotificationTypeInterface::class;

    protected const array DEFAULT_TYPES = [
        MentionNotificationType::class,
        UserReviewNotificationType::class,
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

        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9_\-:]*$/', $handle)) {
            throw new InvalidArgumentException("The notification type handle [{$handle}] may only contain letters, numbers, underscores, hyphens, and colons, and must start with a letter.");
        }

        return $handle;
    }
}
