<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Commands;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Support\Facades\Export;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Override;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Runs a saved or registered export plan, writing its file to a path or standard output, or queueing a run whose
 * file can be downloaded in the control panel.
 *
 * @since 6.0.0
 */
class RunExportPlanCommand extends Command implements PromptsForMissingInput
{
    use CraftCommand;

    #[Override]
    protected $name = 'craft:export:run';

    #[Override]
    protected $description = 'Runs an export plan.';

    #[Override]
    protected $aliases = ['export/run'];

    #[Override]
    protected function configure(): void
    {
        $this->addArgument('plan', InputArgument::REQUIRED, 'The handle or UID of the export plan to run.')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'The aliased or @root-relative path of the file to write. Standard output if omitted.')
            ->addOption('queue', null, InputOption::VALUE_NONE, 'Queue a run instead, whose file can be downloaded in the control panel.');
    }

    public function handle(ExportPlans $exportPlans): int
    {
        $plan = $exportPlans->getPlanByHandleOrUid((string) $this->argument('plan'));

        if ($plan === null) {
            $this->components->error("No export plan exists with the handle or UID “{$this->argument('plan')}”.");

            return self::FAILURE;
        }

        if ($plan->step === null) {
            $this->components->error("The export plan can’t be run: {$plan->stepError}");

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            $run = Export::dispatchExport($plan, ExportRunTrigger::Console);

            if ($run === null) {
                $this->components->error('The export was canceled.');

                return self::FAILURE;
            }

            $this->components->info("Export queued (run {$run->uid}).");

            return self::SUCCESS;
        }

        $path = $this->outputPath();
        $stream = $path === null ? fopen('php://stdout', 'wb') : @fopen($path, 'wb');

        if ($stream === false) {
            $this->components->error("Couldn’t open “{$path}” for writing.");

            return self::FAILURE;
        }

        try {
            Export::writePlan($plan, $stream);
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            fclose($stream);
        }

        if ($path !== null) {
            $this->components->info("Exported “{$plan->name}” to $path.");
        }

        return self::SUCCESS;
    }

    private function outputPath(): ?string
    {
        $output = $this->option('output');

        if (! is_string($output) || $output === '') {
            return null;
        }

        if (str_starts_with($output, '@')) {
            return Aliases::get($output);
        }

        return new Filesystem()->isAbsolutePath($output) ? $output : Aliases::get('@root/'.$output);
    }
}
