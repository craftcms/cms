<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

/**
 * @since 6.0.0
 */
class InstallCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;
    use ManagesExperiments;

    #[\Override]
    protected $signature = 'craft:experiment:install
        {handle? : The experiment’s handle.}
        {--force : Install the experiment even when allowAdminChanges is disabled.}
    ';

    #[\Override]
    protected $description = 'Installs an experiment.';

    public function handle(Experiments $experiments): int
    {
        if (! $this->confirmAdminChanges()) {
            return self::FAILURE;
        }

        $experiment = $this->getExperiment(
            $experiments,
            array_diff_key($experiments->all(), $experiments->installed()),
            'Which experiment should be installed?',
            'There aren’t any uninstalled experiments.',
        );

        if (! $experiment instanceof Experiment) {
            return $experiment;
        }

        if ($experiments->isInstalled($experiment->handle)) {
            $this->components->info("“{$experiment->name}” is already installed.");

            return self::SUCCESS;
        }

        return $this->runTask(
            "Installing “{$experiment->name}”",
            fn () => $experiments->install($experiment->handle),
        );
    }
}
