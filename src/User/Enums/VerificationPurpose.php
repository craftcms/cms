<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Enums;

/**
 * What an emailed verification code lets its user do.
 *
 * @since 6.0.0
 */
enum VerificationPurpose: string
{
    /** Set a password, for a password reset or the activation of a user without one. */
    case SetPassword = 'setPassword';

    /** Verify an email address, for a new email or the activation of a user who has a password. */
    case VerifyEmail = 'verifyEmail';
}
