<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

/**
 * Which columns an export plan exports, or which fields of nested elements a column exports.
 *
 * @since 6.0.0
 */
enum ExportColumnMode: string
{
    /** Every column the source offers, including columns it gains later, in the plan's order. */
    case All = 'all';

    /** The columns the plan lists, in its order. */
    case Chosen = 'chosen';
}
