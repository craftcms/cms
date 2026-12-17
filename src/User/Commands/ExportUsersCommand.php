<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Commands;

use CraftCms\Cms\Export\Commands\ExportCommand;
use CraftCms\Cms\User\Export\UserExportSource;
use Override;
use Symfony\Component\Console\Input\InputOption;

/**
 * @since 6.0.0
 */
class ExportUsersCommand extends ExportCommand
{
    #[Override]
    protected $name = 'craft:export:users';

    #[Override]
    protected $description = 'Exports users.';

    #[Override]
    protected $aliases = ['export/users'];

    #[Override]
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('group', null, InputOption::VALUE_REQUIRED, 'The handle of the user group to export users from.');
    }

    #[Override]
    public static function sourceClass(): string
    {
        return UserExportSource::class;
    }
}
