<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Data;

use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Component\Contracts\Iconic;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementSources as ElementSourcesService;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\SectionTypeConditionRule;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Enums\DefaultPlacement;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Validation\SectionRules;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use Illuminate\Support\Facades\DB;
use Stringable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Ruleset(SectionRules::class)]
class Section extends Component implements Chippable, CpEditable, Iconic, Stringable
{
    /**
     * @see getPage()
     */
    private string|false $page;

    public ?int $id = null;

    public ?int $structureId = null;

    public ?int $workflowId = null;

    public ?string $name = null;

    public ?string $handle = null;

    public ?SectionType $type = null;

    public int $minAuthors = 1;

    public ?int $maxAuthors = 1;

    public ?int $maxLevels = null;

    public bool $enableVersioning = true;

    public PropagationMethod $propagationMethod = PropagationMethod::All;

    public DefaultPlacement $defaultPlacement = DefaultPlacement::End;

    /** @var array<int, array{label: string, urlFormat: string}>|null */
    public ?array $previewTargets = null;

    public ?string $uid = null;

    /** @var SectionSiteSettings[] */
    public array $siteSettings {
        get => $this->getSiteSettings();
        set {
            $this->setSiteSettings($value);
        }
    }

    /** @var SectionSiteSettings[] */
    private ?array $_siteSettings = null;

    /** @var EntryType[] */
    public array $entryTypes {
        get => $this->getEntryTypes();
        set {
            $this->setEntryTypes($value);
        }
    }

    /** @var EntryType[]|null */
    private ?array $_entryTypes = null;

    /** @var array{int, Workflow|null}|null The workflow ID it was loaded for, and the workflow */
    private ?array $_workflow = null;

    public function __construct(
        array|object $config = [],
    ) {
        parent::__construct($config);

        $this->previewTargets ??= [
            [
                'label' => t('Primary {type} page', [
                    'type' => Entry::lowerDisplayName(),
                ]),
                'urlFormat' => '{url}',
            ],
        ];
    }

    public static function get(int|string $id): ?self
    {
        return Sections::getSectionById($id);
    }

    public function getUiLabel(): string
    {
        return t($this->name, category: 'site');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Use the translated section name as the string representation.
     */
    public function __toString(): string
    {
        return t($this->name, category: 'site') ?: self::class;
    }

    /**
     * Returns the section's site-specific settings, indexed by site ID.
     *
     * @return SectionSiteSettings[]
     */
    public function getSiteSettings(): array
    {
        if (isset($this->_siteSettings)) {
            return $this->_siteSettings;
        }

        if (! $this->id) {
            return [];
        }

        // Set them with setSiteSettings() so they get indexed by site ID and setSection() gets called on them
        $this->setSiteSettings(Sections::getSectionSiteSettings($this->id));

        return $this->_siteSettings;
    }

    /**
     * Sets the section's site-specific settings.
     *
     * @param  SectionSiteSettings[]  $siteSettings  Array of SectionSiteSettings objects.
     */
    public function setSiteSettings(array $siteSettings): void
    {
        $this->_siteSettings = Arr::keyBy($siteSettings, 'siteId');

        foreach ($this->_siteSettings as $settings) {
            $settings->setSection($this);
        }
    }

    /**
     * Returns the site IDs that are enabled for the section.
     *
     * @return int[]
     */
    public function getSiteIds(): array
    {
        return array_keys($this->getSiteSettings());
    }

    /**
     * Returns the section's entry types.
     *
     * @return EntryType[]
     */
    public function getEntryTypes(): array
    {
        if (isset($this->_entryTypes)) {
            return $this->_entryTypes;
        }

        if (! $this->id) {
            return [];
        }

        return $this->_entryTypes = EntryTypes::getEntryTypesBySectionId($this->id)->all();
    }

    /**
     * Sets the section's entry types.
     *
     * @param  EntryType[]  $entryTypes
     */
    public function setEntryTypes(array $entryTypes): void
    {
        $this->_entryTypes = array_values(array_filter(array_map(
            fn ($entryType) => EntryTypes::getEntryType($entryType),
            $entryTypes,
        )));
    }

    /**
     * Returns whether entries in this section support multiple sites.
     */
    /**
     * Returns the section's workflow, if it has one.
     */
    public function getWorkflow(): ?Workflow
    {
        if ($this->workflowId === null) {
            return null;
        }

        if ($this->_workflow === null || $this->_workflow[0] !== $this->workflowId) {
            $this->_workflow = [$this->workflowId, Workflow::find($this->workflowId)];
        }

        return $this->_workflow[1];
    }

    public function getHasMultiSiteEntries(): bool
    {
        return
            Sites::isMultiSite() &&
            count($this->getSiteSettings()) > 1 &&
            $this->propagationMethod !== PropagationMethod::None;
    }

    public function getCpEditUrl(): ?string
    {
        if (! $this->id || ! currentUser()?->isAdmin()) {
            return null;
        }

        return Url::cpUrl("settings/sections/$this->id");
    }

    /**
     * Returns the section’s control panel index page URI.
     */
    public function getCpIndexUri(): string
    {
        $page = $this->getPage();

        return sprintf(
            'content/%s/%s',
            $page ? ElementSourcesService::pageSlug($page) : 'entries',
            $this->handle,
        );
    }

    /**
     * Returns the page name this section belongs to.
     *
     * That's its source's page, or, when its source isn't enabled, the page of
     * the first custom source that lists it by its section or section type,
     * such as the custom “Singles” source that replaced the shared one.
     */
    public function getPage(): ?string
    {
        if (! isset($this->page)) {
            $source = ElementSources::findSource(Entry::class, "section:$this->uid");
            $this->page = $source['page'] ?? $this->customSourcePage() ?? false;
        }

        return $this->page ?: null;
    }

    private function customSourcePage(): ?string
    {
        $entry = null;

        foreach (ElementSources::getSources(Entry::class) as $source) {
            if ($source['type'] !== ElementSourcesService::TYPE_CUSTOM || ! isset($source['page'], $source['condition'])) {
                continue;
            }

            $rules = Conditions::createCondition($source['condition'])->getConditionRules();

            if ($rules->operator !== GroupOperator::And) {
                continue;
            }

            $sectionRules = array_filter(
                $rules->getRules(),
                fn ($rule): bool => $rule instanceof SectionConditionRule || $rule instanceof SectionTypeConditionRule,
            );

            if ($sectionRules === []) {
                continue;
            }

            $entry ??= new Entry(['sectionId' => $this->id]);
            if (array_all($sectionRules, fn ($rule) => $rule->matchElement($entry))) {
                return $source['page'];
            }
        }

        return null;
    }

    public function getIcon(): string
    {
        return 'newspaper';
    }

    /** @return array<string, scalar|array<array-key, scalar|array<string, scalar|null>|null>|null> */
    public function getConfig(): array
    {
        $config = [
            'name' => $this->name,
            'handle' => $this->handle,
            'type' => $this->type->value,
            'entryTypes' => array_map(fn (EntryType $entryType): array => $entryType->getUsageConfig(), $this->getEntryTypes()),
            'workflow' => Workflow::find($this->workflowId)?->uid,
            'enableVersioning' => $this->enableVersioning,
            'minAuthors' => $this->minAuthors,
            'maxAuthors' => $this->maxAuthors,
            'propagationMethod' => $this->propagationMethod->value,
            'siteSettings' => [],
            'defaultPlacement' => $this->defaultPlacement->value,
        ];

        if (! empty($this->previewTargets)) {
            $config['previewTargets'] = array_values($this->previewTargets);
        }

        if ($this->type === SectionType::Structure) {
            $config['structure'] = [
                'uid' => $this->structureId ? DB::table(Table::STRUCTURES)->uidById($this->structureId) : Str::uuid()->toString(),
                'maxLevels' => (int) $this->maxLevels ?: null,
            ];
        }

        /**
         * @var SectionSiteSettings $siteSettings
         */
        foreach ($this->getSiteSettings() as $siteId => $siteSettings) {
            $siteUid = DB::table(Table::SITES)->uidById($siteId);
            $config['siteSettings'][$siteUid] = [
                'enabledByDefault' => $siteSettings->enabledByDefault,
                'hasUrls' => $siteSettings->hasUrls,
                'uriFormat' => $siteSettings->uriFormat ?: null,
                'template' => $siteSettings->template ?: null,
                'route' => $siteSettings->route ?: null,
            ];
        }

        return $config;
    }
}
