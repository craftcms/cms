<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Enums;

/**
 * How much room a table's cells get. Mirrors `TableSpacing` in
 * `resources/js/common/types`.
 *
 * @since 6.0.0
 */
enum TableSpacing: string
{
    case Compact = 'compact';

    case Spacious = 'spacious';
}
