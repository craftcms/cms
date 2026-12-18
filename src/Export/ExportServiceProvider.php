<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use CraftCms\Cms\Export\Commands\RunExportPlanCommand;
use CraftCms\Cms\SystemMessage\Commands\ExportSystemMessagesCommand;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class ExportServiceProvider extends ServiceProvider
{
    /**
     * Registers the run export plan and system messages export commands; the other export commands are registered by their domains.
     */
    public function boot(): void
    {
        $this->commands([
            RunExportPlanCommand::class,
            ExportSystemMessagesCommand::class,
        ]);
    }
}
