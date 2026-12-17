<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Commands;

use CraftCms\Cms\Entry\Import\EntryImporter;
use CraftCms\Cms\Import\Commands\ImportCommand;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\Sections;
use Override;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\select;

/**
 * @since 6.0.0
 */
class ImportEntriesCommand extends ImportCommand
{
    #[Override]
    protected $name = 'craft:import:entries';

    #[Override]
    protected $description = 'Imports entries.';

    #[Override]
    protected $aliases = ['import/entries'];

    #[Override]
    protected function configure(): void
    {
        parent::configure();

        $this->addOption('section', null, InputOption::VALUE_OPTIONAL, 'The section to import into.')
            ->addOption('entry-type', null, InputOption::VALUE_OPTIONAL, 'The entry type to import into.');
    }

    #[Override]
    public static function importerClass(): string
    {
        return EntryImporter::class;
    }

    #[Override]
    protected function getAdditionalOptions(): array
    {
        return array_merge(parent::getAdditionalOptions(), [
            'section' => [
                'prompt' => fn (): int|string => select(
                    label: 'Which section do you want to import into?',
                    options: Sections::getAllSections()->mapWithKeys(fn (Section $section): array => [$section->uid => $section->name])->all(),
                ),
            ],
            'entryType' => [
                'prompt' => fn ($responses): int|string => select(
                    label: 'Which entry type do you want to import into?',
                    options: $this->entryTypeOptions($this->option('section') ?? $responses['section']),
                ),
            ],
        ]);
    }

    /**
     * Returns an array of entry type options for the given section.
     * Key is the UID, value is the name.
     *
     * @return array<string, string>
     */
    private function entryTypeOptions(?string $section): array
    {
        if ($section === null) {
            return [];
        }

        $section = Sections::getSectionByUid($section) ?? Sections::getSectionByHandle($section);

        return collect($section?->getEntryTypes())
            ->mapWithKeys(fn ($entryType): array => [$entryType->uid => $entryType->name])
            ->all();
    }
}
