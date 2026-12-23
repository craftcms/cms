<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Commands;

use CraftCms\Cms\Entry\Export\EntryExportSource;
use CraftCms\Cms\Export\Commands\ExportCommand;
use Override;
use Symfony\Component\Console\Input\InputOption;

/**
 * @since 6.0.0
 */
class ExportEntriesCommand extends ExportCommand
{
    #[Override]
    protected $name = 'craft:export:entries';

    #[Override]
    protected $description = 'Exports entries.';

    #[Override]
    protected $aliases = ['export/entries'];

    #[Override]
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('section', null, InputOption::VALUE_REQUIRED, 'The handle of the section to export entries from.')
            ->addOption('entry-type', null, InputOption::VALUE_REQUIRED, 'The handle of the entry type to export entries of.');
    }

    #[Override]
    public static function sourceClass(): string
    {
        return EntryExportSource::class;
    }
}
