<?php

declare(strict_types=1);

namespace CraftCms\Cms\Auth\Enums;

/**
 * The ways users can sign in, for the `users.loginMethods` setting.
 *
 * @since 6.0.0
 */
enum LoginMethod: string
{
    case Password = 'password';
    case Passkey = 'passkey';
    case OAuth = 'oauth';
}
