<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub\Contracts;

use CraftCms\Cms\Database\Scrub\Scrubbers;
use CraftCms\Cms\Database\Scrub\ScrubContext;

/**
 * Removes or replaces personal or sensitive data that a part of the system stores in the database.
 *
 * Register scrubbers with {@see Scrubbers}. `craft:db:scrub` lists each
 * scrubber's operations before it runs them.
 *
 * Scrubbers must read and write through `$context->connection`, not the `DB` facade, and must be
 * safe to run again after a failed run.
 *
 * @since 6.0.0
 */
interface ScrubberInterface
{
    /**
     * Returns the scrubber's name, shown as a heading in the list of planned operations.
     */
    public static function displayName(): string;

    /**
     * Returns a description of each change the scrubber will make, such as “Empty the sessions table”.
     *
     * @return list<string>
     */
    public function operations(ScrubContext $context): array;

    public function scrub(ScrubContext $context): void;
}
