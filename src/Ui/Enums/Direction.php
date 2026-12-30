<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Enums;

/**
 * Whether a layout runs its items down a column or along a row.
 *
 * @since 6.0.0
 */
enum Direction: string
{
    case Vertical = 'vertical';
    case Horizontal = 'horizontal';
}
