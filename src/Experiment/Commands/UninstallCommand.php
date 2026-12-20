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
class UninstallCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;
    use ManagesExperiments;

    #[\Override]
    protected $signature = 'craft:experiment:uninstall
        {handle? : The experiment’s handle.}
        {--all : Uninstall every installed experiment.}
        {--force : Uninstall even when allowAdminChanges is disabled.}
    ';

    #[\Override]
    protected $description = 'Uninstalls an experiment, rolling back its database changes and deleting any data it stored.';

    public function handle(Experiments $experiments): int
    {
        if (! $this->confirmAdminChanges()) {
            return self::FAILURE;
        }

        if ($this->option('all')) {
            return $this->uninstallAll($experiments);
        }

        $experiment = $this->getExperiment(
            $experiments,
            $experiments->installed(),
            'Which experiment should be uninstalled?',
            'There aren’t any installed experiments.',
        );

        if (! $experiment instanceof Experiment) {
            return $experiment;
        }

        if (! $experiments->isInstalled($experiment->handle)) {
            $this->components->info("“{$experiment->name}” isn’t installed.");

            return self::SUCCESS;
        }

        return $this->uninstall($experiments, $experiment);
    }

    private function uninstallAll(Experiments $experiments): int
    {
        $unregistered = array_diff($experiments->installedHandles(), array_keys($experiments->all()));

        // Their changes can only be rolled back with their migrations, which only whatever registers them can provide
        if ($unregistered !== []) {
            $this->components->error('These installed experiments aren’t registered, so they can’t be uninstalled: '.implode(', ', $unregistered).'. Enable or restore whatever registers them, such as a plugin, then try again.');

            return self::FAILURE;
        }

        $installed = $experiments->installed();

        if ($installed === []) {
            $this->components->info('There aren’t any installed experiments.');

            return self::SUCCESS;
        }

        foreach ($installed as $experiment) {
            if ($this->uninstall($experiments, $experiment) === self::FAILURE) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function uninstall(Experiments $experiments, Experiment $experiment): int
    {
        return $this->runTask(
            "Uninstalling “{$experiment->name}”",
            fn () => $experiments->uninstall($experiment->handle),
        );
    }
}
