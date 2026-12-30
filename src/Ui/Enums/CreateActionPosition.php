<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Enums;

use CraftCms\Cms\Ui\Nodes\Table;

/**
 * Where a {@see Table} puts its create button.
 *
 * @since 6.0.0
 */
enum CreateActionPosition: string
{
    /** In the table’s toolbar and empty state. */
    case Toolbar = 'toolbar';

    /** In the page header and the table’s empty state. */
    case Header = 'header';

    /** Below the table, for a table that lists things added one at a time, like the rows of a settings list. */
    case End = 'end';
}
