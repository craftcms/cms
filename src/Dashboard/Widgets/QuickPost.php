<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Widgets;

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Override;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class QuickPost extends Widget
{
    #[Override]
    public static function displayName(): string
    {
        return t('Quick Post');
    }

    #[Override]
    public static function icon(): string
    {
        return 'file-circle-plus';
    }

    #[Override]
    public static function isSelectable(): bool
    {
        return parent::isSelectable() && self::availableSections() !== [];
    }

    /**
     * @var int|null The site ID that the widget should create entries for.
     */
    public ?int $siteId = null;

    /**
     * @var int The ID of the section that the widget should create entries for.
     */
    public int $section;

    /**
     * @var int|null The ID of the entry type that the widget should create entries with.
     */
    public ?int $entryType = null;

    /**
     * @var string|null The custom widget title.
     */
    public ?string $customTitle = null;

    /**
     * @see Section()
     */
    private Section|false $_section;

    /**
     * @see EntryType()
     */
    private EntryType|false $_entryType;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        // If we're saving the widget settings, all of the section-specific
        // attributes will be tucked away in a 'sections' array
        if (isset($config['sections'], $config['section'])) {
            $sectionId = $config['section'];

            if (isset($config['sections'][$sectionId])) {
                $config = array_merge($config, $config['sections'][$sectionId]);
            }

            unset($config['sections']);
        }

        if (isset($config['customTitle']) && $config['customTitle'] === '') {
            unset($config['customTitle']);
        }

        unset($config['fields']);

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'section' => ['required', 'integer'],
            'entryType' => ['nullable', 'integer'],
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        $sections = self::availableSections();

        if ($sections === []) {
            return null;
        }

        $ui = Ui::make();
        $editableSites = Sites::getEditableSites();

        if (Sites::isMultiSite() && $editableSites->count() > 1) {
            $ui->add(Field::make(t('Site'))
                ->control(Choice::make('siteId')->value($this->siteId)->options($editableSites
                    ->map(fn ($site): array => [
                        'label' => t($site->getName(), category: 'site'),
                        'value' => $site->id,
                    ])
                    ->values()
                    ->all())));
        }

        $section = $this->section() ?? $sections[0];
        $entryTypes = $section->getEntryTypes();

        return $ui->add(
            Field::make(t('Section'))
                ->instructions(t('Which section do you want to save entries to?'))
                ->control(Choice::make('section')->value($section->id)->options(array_map(
                    fn (Section $section): array => [
                        'label' => t($section->name, category: 'site'),
                        'value' => $section->id,
                    ],
                    $sections,
                ))->reactive()),
            Group::make('quick-post-section-settings', [
                Field::make(t('Entry Type'))
                    ->instructions(count($entryTypes) > 1 ? t('Which type of entries do you want to create?') : null)
                    ->control(Choice::make('entryType')->value($this->entryType()?->id)->options(array_map(
                        fn (EntryType $entryType): array => [
                            'label' => t($entryType->name, category: 'site'),
                            'value' => $entryType->id,
                        ],
                        $entryTypes,
                    ))),
                Field::make(t('Widget Title'))
                    ->control(Text::make('customTitle')
                        ->value($this->customTitle)
                        ->placeholder(t('New {section} Entry', ['section' => $section->getUiLabel()]))),
            ])->dependsOn('section'),
        );
    }

    #[Override]
    public function getTitle(): string
    {
        if (isset($this->customTitle)) {
            return t($this->customTitle, category: 'site');
        }

        $entryType = $this->entryType();
        if (! $entryType) {
            return self::displayName();
        }

        return t('New {section} Entry', [
            'section' => t($this->section()?->name, category: 'site'),
        ]);
    }

    public function component(): ?string
    {
        return 'craft:widget-quick-post';
    }

    /** @return array{message?: string, params?: array{siteId: int, section: string, type: string, authorId: mixed}, entryType?: array{icon: ?string, color: ?string}} */
    public function props(): array
    {
        if (! $section = $this->section()) {
            return ['message' => t('No section has been selected yet.')];
        }

        if (! $entryType = $this->entryType()) {
            return ['message' => t('No entry types exist for this section.')];
        }

        if (! $siteId = $this->siteId()) {
            return ['message' => t('You’re not permitted to edit any of this section’s sites.')];
        }

        return [
            'params' => ['siteId' => $siteId, 'section' => $section->handle, 'type' => $entryType->handle, 'authorId' => craftAuth()->id()],
            // The tile takes its icon and color
            'entryType' => [
                'icon' => $entryType->icon,
                'color' => $entryType->color?->value,
            ],
        ];
    }

    private function siteId(): ?int
    {
        $editableSiteIds = Sites::getEditableSiteIds();

        if ($this->siteId && $editableSiteIds->contains($this->siteId)) {
            return $this->siteId;
        }

        return $editableSiteIds->intersect($this->section()->getSiteIds())->first();
    }

    private function section(): ?Section
    {
        if (! isset($this->_section)) {
            if (isset($this->section)) {
                $section = Sections::getEditableSections()->first(
                    fn (Section $section): bool => $section->id === $this->section,
                );
            } else {
                $section = null;
            }
            $this->_section = $section ?? false;
        }

        return $this->_section ?: null;
    }

    private function entryType(): ?EntryType
    {
        if (! isset($this->_entryType)) {
            $section = $this->section();
            if ($section && isset($this->entryType)) {
                $entryType = Arr::first(
                    $section->getEntryTypes(),
                    fn (EntryType $entryType): bool => $entryType->id === $this->entryType,
                );
            } else {
                $entryType = null;
            }
            $this->_entryType = $entryType ?? $section?->getEntryTypes()[0] ?? false;
        }

        return $this->_entryType ?: null;
    }

    /** @return list<Section> */
    private static function availableSections(): array
    {
        return Sections::getAllSections()
            ->filter(fn (Section $section): bool => $section->type !== SectionType::Single
                && (currentUser()?->can('createEntries:'.$section->uid) ?? false))
            ->values()
            ->all();
    }
}
