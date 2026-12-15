<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Support\Facades\Sections as SectionsFacade;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Console\View\TaskResult;
use Illuminate\Contracts\Console\PromptsForMissingInput;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

/**
 * @since 6.0.0
 */
class DeleteCommand extends Command implements PromptsForMissingInput
{
    use ConfirmableTrait;
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:sections:delete
        {sectionHandle : The section handle}
        {--force : Force the operation to run when project config changes aren’t allowed.}
    ';

    #[\Override]
    protected $description = 'Delete a section';

    #[\Override]
    protected $aliases = ['sections/delete'];

    public function handle(ProjectConfig $projectConfig, Sections $sections): int
    {
        if (! $this->confirmToProceed(
            warning: 'Project config changes aren’t allowed on this environment.',
            callback: fn (): bool => $projectConfig->readOnly,
        )) {
            return self::FAILURE;
        }

        $readOnly = $projectConfig->readOnly;
        $projectConfig->readOnly = false;

        try {
            return $this->deleteSection($sections);
        } finally {
            $projectConfig->readOnly = $readOnly;
        }
    }

    private function deleteSection(Sections $sections): int
    {
        $section = $sections->getSectionByHandle($handle = $this->argument('sectionHandle'));

        if (! $section) {
            $this->components->error("Invalid section handle: $handle");

            return self::FAILURE;
        }

        if ($this->input->isInteractive() && ! confirm("Are you sure you want to delete the section “{$section->name}”?")) {
            $this->components->info('Aborted.');

            return self::SUCCESS;
        }

        $deleted = false;

        $this->components->task(
            description: 'Deleting the section',
            task: function () use ($sections, $section, &$deleted): TaskResult {
                if (! $deleted = $sections->deleteSection($section)) {
                    return TaskResult::Failure;
                }

                return TaskResult::Success;
            },
        );

        return $deleted ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, \Closure(): mixed> */
    #[\Override]
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'sectionHandle' => fn (): int|string => select(
                label: 'Which section should be deleted?',
                options: SectionsFacade::getAllSections()
                    ->mapWithKeys(fn (Section $section): array => [$section->handle => $section->name])
                    ->all(),
            ),
        ];
    }
}
