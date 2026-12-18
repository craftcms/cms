<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Enums;

/**
 * How an export run was started.
 *
 * @since 6.0.0
 */
enum ExportRunTrigger: string
{
    case ControlPanel = 'cp';

    case Console = 'cli';

    /** An element index export too big to download straight away. */
    case ElementIndex = 'index';
}
