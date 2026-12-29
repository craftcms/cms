<?php

declare(strict_types=1);

namespace CraftCms\Cms\ProjectConfig;

/**
 * Overrides `scandir()` for `ConfigStorage`, so tests can simulate file systems that don’t list `.` and `..` by
 * setting `$GLOBALS['hideScandirDotEntries']`.
 *
 * @return list<string>|false
 */
function scandir(string $directory): array|false
{
    $entries = \scandir($directory);

    if ($entries !== false && ($GLOBALS['hideScandirDotEntries'] ?? false)) {
        return array_values(array_diff($entries, ['.', '..']));
    }

    return $entries;
}
