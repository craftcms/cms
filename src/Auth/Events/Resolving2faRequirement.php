<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\Events;

use CraftCms\Cms\User\Elements\User;

/**
 * Dispatched when deciding whether a user must use two-step verification.
 *
 * Set `$required` to `true` to require two-step verification for reasons of your own.
 *
 * @since 6.0.0
 */
class Resolving2faRequirement
{
    public function __construct(
        public readonly User $user,
        /** @var bool Starts as the result of the `users.require2fa` project config setting. */
        public bool $required,
    ) {}
}
