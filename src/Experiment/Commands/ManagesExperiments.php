<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment\Commands;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Throwable;

use function Laravel\Prompts\select;

/**
 * @mixin Command
 * @mixin ConfirmableTrait
 */
trait ManagesExperiments
{
    /**
     * Experiments are only meant for development environments, so like the control panel, the commands need
     * `allowAdminChanges`, unless `--force` is passed.
     */
    private function confirmAdminChanges(): bool
    {
        return $this->confirmToProceed(
            warning: 'Admin changes are disallowed for this environment. Only install experiments in development environments.',
            callback: fn (): bool => ! Cms::config()->allowAdminChanges,
        );
    }

    /**
     * Returns the experiment named by the `handle` argument, or asks which of the given experiments to use.
     *
     * @param  array<string, Experiment>  $options
     * @return Experiment|int The experiment, or the exit code when there isn’t one
     */
    private function getExperiment(Experiments $experiments, array $options, string $label, string $noneMessage): Experiment|int
    {
        $handle = $this->argument('handle');

        if ($handle) {
            if ($experiment = $experiments->get($handle)) {
                return $experiment;
            }

            $this->components->error("No experiment exists with the handle `$handle`.");

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->components->error('You must specify an experiment handle.');

            return self::FAILURE;
        }

        if ($options === []) {
            $this->components->info($noneMessage);

            return self::SUCCESS;
        }

        $handle = select(
            label: $label,
            options: array_map(fn (Experiment $experiment): string => $experiment->name, $options),
        );

        return $options[$handle];
    }

    private function runTask(string $description, Closure $task): int
    {
        try {
            $this->components->task($description, $task);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
