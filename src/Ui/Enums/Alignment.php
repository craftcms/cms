<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Enums;

/**
 * How items line up across a layout: along a row’s height, or a column’s width.
 *
 * @since 6.0.0
 */
enum Alignment: string
{
    case Start = 'start';
    case Center = 'center';
    case End = 'end';
    /** Rows only: lines the items’ first lines of text up. */
    case Baseline = 'baseline';
    case Stretch = 'stretch';
}
