<?php

declare(strict_types=1);

namespace CraftCms\Cms\SystemMessage\Commands;

use CraftCms\Cms\Export\Commands\ExportCommand;
use CraftCms\Cms\SystemMessage\Export\SystemMessageExportSource;
use Override;

/**
 * @since 6.0.0
 */
class ExportSystemMessagesCommand extends ExportCommand
{
    #[Override]
    protected $name = 'craft:export:system-messages';

    #[Override]
    protected $description = 'Exports customized system messages.';

    #[Override]
    protected $aliases = ['export/system-messages'];

    #[Override]
    public static function sourceClass(): string
    {
        return SystemMessageExportSource::class;
    }
}
