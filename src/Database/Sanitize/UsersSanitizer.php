<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize;

use CraftCms\Cms\Database\Sanitize\Contracts\SanitizerInterface;
use CraftCms\Cms\Database\Table;
use Override;

/**
 * Replaces users’ names, email addresses, and passwords.
 *
 * Users who have a password get one that nobody knows, and users without one keep none.
 *
 * @since 6.0.0
 */
class UsersSanitizer implements SanitizerInterface
{
    #[Override]
    public static function displayName(): string
    {
        return 'Users';
    }

    #[Override]
    public function operations(SanitizeContext $context): array
    {
        if (! $context->hasTable(Table::USERS)) {
            return [];
        }

        return [
            'Replace email addresses with user{id}@example.test, usernames with user{id}, and names with “User {id}”',
            'Replace existing passwords with a random password',
            'Clear unverified email addresses, verification codes, “remember me” tokens, and last sign-in IP addresses',
        ];
    }

    #[Override]
    public function sanitize(SanitizeContext $context): void
    {
        $context->replaceValues(Table::USERS, [
            'email' => $context->withId('user', '@example.test'),
            'username' => $context->withId('user'),
            'fullName' => $context->withId('User '),
            'firstName' => 'User',
            'lastName' => $context->withId(''),
            'password' => $context->unknownPasswordHash,
        ]);

        $context->clearColumns(Table::USERS, 'unverifiedEmail', 'verificationCode', 'rememberToken', 'lastLoginAttemptIp');
    }
}
