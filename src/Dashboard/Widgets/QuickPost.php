<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Widgets;

use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Support\LazyCollection;
use Override;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class QuickPost extends Widget implements ProjectConfigCompatible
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
        return parent::isSelectable() && self::availableSections()->isNotEmpty();
    }

    /**
     * @var string|null The UID of the site that the widget should create entries for.
     */
    public ?string $siteUid = null;

    /**
     * @var string|null The UID of the section that the widget should create entries for.
     */
    public ?string $sectionUid = null;

    /**
     * @var string|null The UID of the entry type that the widget should create entries with.
     */
    public ?string $entryTypeUid = null;

    /**
     * @var int|null The ID of the site that the widget should create entries for.
     *
     * @deprecated in 6.0.0. {@see $siteUid} should be used instead.
     */
    public ?int $siteId {
        get => $this->siteUid !== null ? Sites::getAllSites(true)->firstWhere('uid', $this->siteUid)?->id : null;
        set(?int $value) {
            $this->siteUid = $value !== null ? Sites::getSiteById($value, true)?->uid : null;
        }
    }

    /**
     * @var int|null The ID of the section that the widget should create entries for.
     *
     * @deprecated in 6.0.0. {@see $sectionUid} should be used instead.
     */
    public ?int $section {
        get => $this->sectionUid !== null ? Sections::getSectionByUid($this->sectionUid)?->id : null;
        set(?int $value) {
            $this->sectionUid = $value !== null ? Sections::getSectionById($value)?->uid : null;
        }
    }

    /**
     * @var int|null The ID of the entry type that the widget should create entries with.
     *
     * @deprecated in 6.0.0. {@see $entryTypeUid} should be used instead.
     */
    public ?int $entryType {
        get => $this->entryTypeUid !== null ? EntryTypes::getEntryTypeByUid($this->entryTypeUid)?->id : null;
        set(?int $value) {
            $this->entryTypeUid = $value !== null ? EntryTypes::getEntryTypeById($value)?->uid : null;
        }
    }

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

        foreach (['customTitle', 'siteUid', 'sectionUid', 'entryTypeUid'] as $name) {
            if (isset($config[$name]) && $config[$name] === '') {
                unset($config[$name]);
            }
        }

        unset($config['fields']);

        parent::__construct($config);
    }

    /** The deprecated ID properties are left out; their UID properties hold the same settings. */
    #[Override]
    public function settingsAttributes(): array
    {
        return array_values(array_diff(parent::settingsAttributes(), ['siteId', 'section', 'entryType']));
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'sectionUid' => ['required', 'string'],
            'entryTypeUid' => ['nullable', 'string'],
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        $sections = self::availableSections()->values()->all();

        if ($sections === []) {
            return null;
        }

        $ui = Ui::make();
        $editableSites = Sites::getEditableSites();

        if (Sites::isMultiSite() && $editableSites->count() > 1) {
            $ui->add(Field::make(t('Site'))
                ->control(Choice::make('siteUid')->value($this->siteUid)->options($editableSites
                    ->map(fn ($site): array => [
                        'label' => t($site->getName(), category: 'site'),
                        'value' => $site->uid,
                    ])
                    ->values()
                    ->all())));
        }

        $section = $this->section() ?? $sections[0];
        $entryTypes = $section->getEntryTypes();

        return $ui->add(
            Field::make(t('Section'))
                ->instructions(t('Which section do you want to save entries to?'))
                ->control(Choice::make('sectionUid')->value($section->uid)->options(array_map(
                    fn (Section $section): array => [
                        'label' => t($section->name, category: 'site'),
                        'value' => $section->uid,
                    ],
                    $sections,
                ))->reactive()),
            Group::make('quick-post-section-settings', [
                Field::make(t('Entry Type'))
                    ->instructions(count($entryTypes) > 1 ? t('Which type of entries do you want to create?') : null)
                    ->control(Choice::make('entryTypeUid')->value($this->entryType()?->uid)->options(array_map(
                        fn (EntryType $entryType): array => [
                            'label' => t($entryType->name, category: 'site'),
                            'value' => $entryType->uid,
                        ],
                        $entryTypes,
                    ))),
                Field::make(t('Widget Title'))
                    ->control(Text::make('customTitle')
                        ->value($this->customTitle)
                        ->placeholder(t('New {section} Entry', ['section' => $section->getUiLabel()]))),
            ])->dependsOn('sectionUid'),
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
        $siteId = $this->siteUid !== null ? Sites::getAllSites(true)->firstWhere('uid', $this->siteUid)?->id : null;

        if ($siteId && $editableSiteIds->contains($siteId)) {
            return $siteId;
        }

        return $editableSiteIds->intersect($this->section()->getSiteIds())->first();
    }

    private function section(): ?Section
    {
        if (! isset($this->_section)) {
            if (isset($this->sectionUid)) {
                $section = Sections::getEditableSections()->first(
                    fn (Section $section): bool => $section->uid === $this->sectionUid,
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
            if ($section && isset($this->entryTypeUid)) {
                $entryType = Arr::first(
                    $section->getEntryTypes(),
                    fn (EntryType $entryType): bool => $entryType->uid === $this->entryTypeUid,
                );
            } else {
                $entryType = null;
            }
            $this->_entryType = $entryType ?? $section?->getEntryTypes()[0] ?? false;
        }

        return $this->_entryType ?: null;
    }

    /** @return LazyCollection<int, Section> */
    private static function availableSections(): LazyCollection
    {
        $user = currentUser();

        return Sections::getAllSections()->lazy()->filter(
            fn (Section $section): bool => $section->type !== SectionType::Single && $user?->can('createEntries:'.$section->uid),
        );
    }
}
