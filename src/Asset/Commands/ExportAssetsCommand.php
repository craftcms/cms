<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Commands;

use CraftCms\Cms\Asset\Export\AssetExportSource;
use CraftCms\Cms\Export\Commands\ExportCommand;
use Override;
use Symfony\Component\Console\Input\InputOption;

/**
 * @since 6.0.0
 */
class ExportAssetsCommand extends ExportCommand
{
    #[Override]
    protected $name = 'craft:export:assets';

    #[Override]
    protected $description = 'Exports assets.';

    #[Override]
    protected $aliases = ['export/assets'];

    #[Override]
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('volume', null, InputOption::VALUE_REQUIRED, 'The handle of the volume to export assets from.');
    }

    #[Override]
    public static function sourceClass(): string
    {
        return AssetExportSource::class;
    }
}
