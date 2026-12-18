<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

/**
 * Which columns an export plan exports.
 *
 * @since 6.0.0
 */
enum ExportColumnMode: string
{
    /** Every column the source offers. */
    case All = 'all';

    /** The table columns of the source's element index source. */
    case Index = 'index';

    /** The columns the plan lists, in its order and with its header labels. */
    case Chosen = 'chosen';
}
