<?php

declare(strict_types=1);

namespace CraftCms\Cms\Structure\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Sections;
use Illuminate\Contracts\Console\PromptsForMissingInput;

use function Laravel\Prompts\select;

/**
 * @since 6.0.0
 */
class RepairSectionStructureCommand extends RepairCommand implements PromptsForMissingInput
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:utils:repair:section-structure {handle} {--dry-run}';

    #[\Override]
    protected $description = 'Repairs structure data for a section.';

    #[\Override]
    protected $aliases = ['utils/repair/section-structure', 'repair:section-structure', 'repair/section-structure'];

    public function handle(Sections $sections): int
    {
        $section = $sections->getSectionByHandle($handle = $this->argument('handle'));

        if (! $section) {
            $this->components->error("Invalid section handle: $handle");

            return self::FAILURE;
        }

        if ($section->type !== SectionType::Structure) {
            $this->components->error("$section->name is not a Structure section");

            return self::FAILURE;
        }

        return $this->repairStructure($section->structureId, Entry::find()->section($section));
    }

    /** @return array<string, \Closure(): mixed> */
    #[\Override]
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'handle' => fn (): int|string => select(
                label: 'Select a section',
                options: app(Sections::class)->getAllSections()
                    ->filter(fn (Section $section): bool => $section->type === SectionType::Structure)
                    ->mapWithKeys(fn (Section $section): array => [$section->handle => $section->name])
                    ->all(),
            ),
        ];
    }
}
