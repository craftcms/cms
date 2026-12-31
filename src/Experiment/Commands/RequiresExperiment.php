<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment\Commands;

use CraftCms\Cms\Experiment\Experiments;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fails a command, before it prompts for anything, unless its experiment is installed.
 *
 * @mixin Command
 *
 * @internal
 *
 * @since 6.0.0
 */
trait RequiresExperiment
{
    /**
     * Returns the handle of the experiment the command belongs to.
     */
    abstract protected function experiment(): string;

    public function run(InputInterface $input, OutputInterface $output): int
    {
        $experiments = app(Experiments::class);
        $handle = $this->experiment();

        if (! $experiments->isInstalled($handle)) {
            $name = $experiments->get($handle)->name ?? $handle;
            $output->writeln("<error>Install the “{$name}” experiment first, with `php artisan craft:experiment:install {$handle}`.</error>");

            return self::FAILURE;
        }

        return parent::run($input, $output);
    }
}
