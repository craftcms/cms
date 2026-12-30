<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Console\View\TaskResult;
use Illuminate\Validation\Rule;
use RuntimeException;

use function CraftCms\Cms\t;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\form;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * @since 6.0.0
 */
class CreateCommand extends Command
{
    use ConfirmableTrait;
    use CraftCommand;

    #[\Override]
    protected $signature = 'craft:sections:create
        {--name= : The section name.}
        {--handle= : The section handle.}
        {--type= : The section type (single, channel, or structure).}
        {--noVersioning : Whether to disable versioning for the section.}
        {--entryTypes=* : Comma-separated list of entry type handles to assign to the section.}
        {--uriFormat= : The entry URI format to set for each site.}
        {--template= : The template to load when an entry’s URL is requested.}
        {--route= : The named route or controller action to call when an entry’s URL is requested, instead of a template.}
        {--force : Force the operation to run when project config changes aren’t allowed.}
    ';

    #[\Override]
    protected $description = 'Create a new section';

    #[\Override]
    protected $aliases = ['sections/create'];

    public function handle(ProjectConfig $projectConfig, EntryTypes $entryTypesService): int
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
            return $this->createSection($entryTypesService);
        } finally {
            $projectConfig->readOnly = $readOnly;
        }
    }

    private function createSection(EntryTypes $entryTypesService): int
    {
        $rules = new Section()->ruleset->getValidator()->getRules();

        $entryTypes = [];

        foreach (collect($this->option('entryTypes'))->flatMap(fn (string $entryType): array => explode(',', $entryType)) as $entryTypeHandle) {
            $entryType = $entryTypesService->getEntryTypeByHandle($entryTypeHandle);

            if (! $entryType) {
                $this->components->error("Invalid entry type handle: $entryTypeHandle");

                return self::FAILURE;
            }

            $entryTypes[] = $entryType;
        }

        $allEntryTypes = $entryTypesService->getAllEntryTypes()->keyBy('handle');

        $responses = form()
            ->text(
                label: 'Section name',
                default: $this->option('name') ?? '',
                required: true,
                validate: ['name' => $rules['name']],
                name: 'name'
            )
            ->add(fn ($responses): string => text(
                label: 'Section handle',
                default: $this->option('handle') ?? Str::toHandle($responses['name']),
                required: true,
                validate: ['handle' => $rules['handle']],
            ), 'handle')
            ->select(
                label: 'Section type',
                options: collect(SectionType::cases())
                    ->mapWithKeys(fn (SectionType $type): array => [$type->value => $type->descriptiveLabel()])
                    ->all(),
                default: $this->option('type'),
                name: 'type',
            )
            ->confirm(
                label: 'Enable entry versioning for the section?',
                default: ! $this->option('noVersioning'),
                name: 'enableVersioning',
            )
            ->addIf($entryTypes === [] && $allEntryTypes->isNotEmpty(), fn (): bool => confirm(
                label: 'Have you already created an entry type for this section?'
            ), 'createdEntryType')
            ->addIf(
                condition: fn ($responses): bool => isset($responses['createdEntryType']) && $responses['createdEntryType'],
                step: fn (): int|string => select(
                    label: 'Which entry type should be used?',
                    options: $allEntryTypes->map(
                        fn (EntryType $entryType): ?string => $entryType->name,
                    )->all(),
                ),
                name: 'chosenEntryTypeHandle'
            )
            ->addIf(
                condition: fn ($responses): bool => $entryTypes === [] && ! isset($responses['chosenEntryTypeHandle']),
                step: fn ($responses): string => text(
                    label: 'Entry type name',
                    default: Str::singular($responses['name']),
                    required: true,
                    validate: ['name' => ['string', 'max:255']],
                ),
                name: 'entryTypeName'
            )
            ->addIf(
                condition: fn ($responses): bool => $entryTypes === [] && ! isset($responses['chosenEntryTypeHandle']),
                step: fn ($responses): string => text(
                    label: 'Entry type handle',
                    default: Str::toHandle($responses['entryTypeName']),
                    required: true,
                    validate: ['handle' => [
                        'string',
                        'max:255',
                        new HandleRule(['id', 'dateCreated', 'dateUpdated', 'uid', 'title']),
                        Rule::unique(Table::ENTRYTYPES, 'handle')->withoutTrashed('dateDeleted'),
                    ]],
                ),
                name: 'entryTypeHandle'
            )
            ->submit();

        $section = new Section([
            'name' => $responses['name'],
            'handle' => $responses['handle'],
            'type' => SectionType::from($responses['type']),
            'enableVersioning' => $responses['enableVersioning'],
        ]);

        $section->setSiteSettings(Sites::getAllSites(true)->map(
            fn (Site $site): SectionSiteSettings => new SectionSiteSettings([
                'siteId' => $site->id,
                'hasUrls' => $this->option('uriFormat') !== null,
                'uriFormat' => $this->option('uriFormat'),
                'template' => $this->option('template'),
                'route' => $this->option('route'),
            ])
        )->all());

        $hasUrls = collect($section->getSiteSettings())->contains(
            fn (SectionSiteSettings $siteSettings): bool => $siteSettings->hasUrls,
        );

        if ($hasUrls) {
            $section->previewTargets = [
                [
                    'label' => t('Primary {type} page', [
                        'type' => Entry::lowerDisplayName(),
                    ]),
                    'urlFormat' => '{url}',
                ],
            ];
        }

        if ($entryTypes === []) {
            if (isset($responses['chosenEntryTypeHandle'])) {
                $entryTypes[] = $allEntryTypes[$responses['chosenEntryTypeHandle']];
            } else {
                $entryType = new EntryType;
                $entryType->name = $responses['entryTypeName'];
                $entryType->handle = $responses['entryTypeHandle'];

                $this->components->task(
                    description: 'Saving the entry type',
                    task: function () use ($entryTypesService, $entryType): void {
                        if (! $entryTypesService->saveEntryType($entryType)) {
                            throw new RuntimeException("Unable to save entry type: {$entryType->handle}");
                        }
                    }
                );

                $entryTypes[] = $entryType;
            }
        }

        $section->setEntryTypes($entryTypes);

        $saved = false;

        $this->components->task(
            description: 'Saving the section',
            task: function () use ($section, &$saved): TaskResult {
                if (! $saved = Sections::saveSection($section)) {
                    return TaskResult::Failure;
                }

                return TaskResult::Success;
            }
        );

        return $saved ? self::SUCCESS : self::FAILURE;
    }
}
