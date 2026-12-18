<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Sanitize\Contracts;

use CraftCms\Cms\Database\Sanitize\SanitizeContext;
use CraftCms\Cms\Database\Sanitize\Sanitizers;

/**
 * Removes or replaces personal or sensitive data that a part of the system stores in the database.
 *
 * Register sanitizers with {@see Sanitizers}. `craft:db:sanitize` lists each
 * sanitizer's operations before it runs them.
 *
 * Sanitizers must read and write through `$context->connection`, not the `DB` facade, and must be
 * safe to run again after a failed run.
 *
 * @since 6.0.0
 */
interface SanitizerInterface
{
    /**
     * Returns the sanitizer's name, shown as a heading in the list of planned operations.
     */
    public static function displayName(): string;

    /**
     * Returns a description of each change the sanitizer will make, such as “Empty the sessions table”.
     *
     * @return list<string>
     */
    public function operations(SanitizeContext $context): array;

    public function sanitize(SanitizeContext $context): void;
}
