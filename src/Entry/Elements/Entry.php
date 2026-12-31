<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Elements;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Contracts\Colorable;
use CraftCms\Cms\Component\Contracts\Iconic;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Enums\Appearance;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\PreviewHtml;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Database\Expressions\FixedOrderExpression;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\DeleteForSite;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Concerns\NestedElement;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\ExpirableElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Contracts\SchedulableElementInterface;
use CraftCms\Cms\Element\CurrentElementIndex;
use CraftCms\Cms\Element\Data\EagerLoadPlan;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementSources as ElementSourcesService;
use CraftCms\Cms\Element\Enums\ElementActionContext;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Concerns\LegacyConstants;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\TypeConditionRule;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Events\EntryMetaFieldsResolving;
use CraftCms\Cms\Entry\Events\EntryParentSelectionCriteriaResolving;
use CraftCms\Cms\Entry\Events\EntryTypesResolving;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Validation\EntryRules;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Gql\Interfaces\Elements\Entry as EntryInterface;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\ViewModels\EntryEditViewModel;
use CraftCms\Cms\Mcp\Attributes\Mcp;
use CraftCms\Cms\Route\ElementRoute;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\DefaultPlacement;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Structure\Models\StructureElement as StructureElementModel;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Attributes\Importable;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\DeltaRegistry;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Entries;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\DateTime;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Slug;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Workflow\Contracts\WorkflowableInterface;
use CraftCms\Cms\Workflow\Models\Workflow;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTimeInterface;
use Deprecated;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Normalizer;
use Override;
use RuntimeException;
use Tpetry\QueryExpressions\Value\Value;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\renderObjectTemplate;
use function CraftCms\Cms\t;

/**
 * @property int $typeId the entry type’s ID
 * @property EntryType $type the entry type
 * @property Section|null $section the entry’s section
 * @property User|null $author the primary entry author
 * @property User[] $authors the entry authors
 * @property int|null $authorId The primary entry author’s ID
 * @property int[] $authorIds the entry authors’ IDs
 *
 * @since 6.0.0
 */
#[Ruleset(EntryRules::class)]
class Entry extends Element implements Colorable, ExpirableElementInterface, Iconic, NestedElementInterface, SchedulableElementInterface, WorkflowableInterface
{
    use LegacyConstants;
    use NestedElement {
        eagerLoadingMap as traitEagerLoadingMap;
        attributes as traitAttributes;
        extraFields as traitExtraFields;
        setEagerLoadedElements as traitSetEagerLoadedElements;
    }

    public const string STATUS_LIVE = 'live';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_EXPIRED = 'expired';

    /**
     * @var int|null Section ID
     *               ---
     *               ```php
     *               echo $entry->sectionId;
     *               ```
     *               ```twig
     *               {{ entry.sectionId }}
     *               ```
     */
    #[AllowedInSandbox]
    #[Importable('sectionId', 'Section ID', excludeFromUiMapping: true, canBeCleared: false)]
    #[ElementProperty(ElementPropertyType::Id, 'The ID of the section that contains the entry.', readable: true)]
    #[Gql(write: false)]
    #[Mcp(update: false)]
    public ?int $sectionId = null;

    /**
     * @var bool Collapsed
     */
    public bool $collapsed = false;

    /**
     * @var DateTimeInterface|null Post date
     *                             ---
     *                             ```php
     *                             echo \CraftCms\Cms\Support\Facades\I18N::getFormatter()->asDate($entry->postDate, 'short');
     *                             ```
     *                             ```twig
     *                             {{ entry.postDate|date('short') }}
     *                             ```
     */
    #[AllowedInSandbox]
    #[Importable('postDate', 'Post Date')]
    #[ElementProperty(ElementPropertyType::DateTime, 'The entry’s post date.', nullable: true, readable: true)]
    public ?DateTimeInterface $postDate = null;

    /**
     * @var DateTimeInterface|null Expiry date
     *                             ---
     *                             ```php
     *                             if ($entry->expiryDate) {
     *                             echo \CraftCms\Cms\Support\Facades\I18N::getFormatter()->asDate($entry->expiryDate, 'short');
     *                             }
     *                             ```
     *                             ```twig
     *                             {% if entry.expiryDate %}
     *                             {{ entry.expiryDate|date('short') }}
     *                             {% endif %}
     *                             ```
     */
    #[AllowedInSandbox]
    #[Importable('expiryDate', 'Expiry Date')]
    #[ElementProperty(ElementPropertyType::DateTime, 'The entry’s expiry date.', nullable: true, readable: true)]
    public ?DateTimeInterface $expiryDate = null;

    /**
     * @var self::STATUS_*|null The entry’s previous status, if it had one
     */
    public ?string $oldStatus = null;

    /**
     * @var self::STATUS_LIVE|self::STATUS_PENDING|self::STATUS_EXPIRED
     */
    private string $status;

    /**
     * @var array{replaced: string|null, written: string}|null
     *
     * @see getStoredStatusWrite()
     */
    private ?array $storedStatusWrite = null;

    /**
     * @var bool Whether the entry was deleted along with its entry type
     *
     * @see beforeDelete()
     *
     * @internal
     */
    public bool $deletedWithEntryType = false;

    /**
     * @var bool Whether the entry was deleted along with its section
     *
     * @see beforeDelete()
     *
     * @internal
     */
    public bool $deletedWithSection = false;

    /**
     * @var bool Whether to force-place the entry within its structure.
     */
    public bool $placeInStructure = false;

    /**
     * @var int[] Entry author IDs
     *
     * @see getAuthorIds()
     * @see setAuthorIds()
     */
    #[Importable('authorIds', 'Author IDs', isList: true)]
    private array $_authorIds;

    /**
     * @var int[] Original entry author IDs
     *
     * @see getOldAuthorIds()
     * @see setAuthorIds()
     */
    private ?array $_oldAuthorIds = null;

    /**
     * Whether an import gave the entry no authors, so it shouldn't get a default author if it can be saved without one.
     *
     * @see maybeSetDefaultAttributes()
     */
    private bool $_authorsErasedByImport = false;

    /**
     * @var User[]|null Entry authors
     *
     * @see getAuthors()
     * @see setAuthors()
     */
    private ?array $_authors = null;

    /**
     * @var int|null Type ID
     *
     * @see getType()
     */
    #[Importable('typeId', 'Type ID', true)]
    private ?int $_typeId = null;

    private ?int $_oldTypeId = null;

    /**
     * @var bool Whether the entry type was changed from the request, so fields shared with the old type keep their values
     *
     * @see handleChangedTypeId()
     */
    private bool $_carryOverFieldValues = false;

    /**
     * @var string[] Date attributes whose posted values couldn’t be parsed, and so were left unchanged
     *
     * @see setAttributesFromRequest()
     */
    private array $unparsableDateAttributes = [];

    /**
     * @var EntryType|null Entry Type
     *
     * @see getType()
     */
    private ?EntryType $_type = null;

    public function __construct($config = [])
    {
        parent::__construct($config);

        if (isset($this->id)) {
            $this->oldStatus = $this->getStatus();
        }

        $this->_oldTypeId = $this->_typeId;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Entry');
    }

    #[Override]
    public static function objectTemplateSuggestions(): array
    {
        return [
            ...parent::objectTemplateSuggestions(),
            'section.handle' => t('Section Handle'),
            'type.handle' => t('Entry Type Handle'),
            'author.username' => t('Author Username'),
            'postDate' => t('Post Date'),
            'expiryDate' => t('Expiry Date'),
        ];
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('entry');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Entries');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('entries');
    }

    public static function refHandle(): string
    {
        return 'entry';
    }

    #[Override]
    public static function hasDrafts(): true
    {
        return true;
    }

    #[Override]
    public static function editViewModelClass(): string
    {
        return EntryEditViewModel::class;
    }

    #[Override]
    public static function supportsRevisions(): bool
    {
        return true;
    }

    #[Override]
    public static function hasStructures(): bool
    {
        return true;
    }

    #[Override]
    public static function trackChanges(): bool
    {
        return true;
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasUris(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    #[Override]
    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => t('Live'),
            self::STATUS_PENDING => t('Pending'),
            self::STATUS_EXPIRED => t('Expired'),
            self::STATUS_DISABLED => t('Disabled'),
        ];
    }

    /** @return EntryQuery<self> */
    #[Override]
    public static function find(): EntryQuery
    {
        return new EntryQuery;
    }

    /**
     * @return EntryCondition
     */
    #[Override]
    public static function createCondition(): ElementConditionInterface
    {
        return new EntryCondition(self::class);
    }

    #[Override]
    public static function multiPageSources(): bool
    {
        return true;
    }

    /** @return array<int, array<array-key, scalar|array<array-key, scalar|array<array-key, scalar|null>|null>|null>> */
    /**
     * `content/{page}/{handle}`, the shape {@see Section::getCpIndexUri()}
     * produces and the rest of the CP links sections by.
     */
    #[Override]
    public static function sourceCpUri(array $source, ?string $page = null): ?string
    {
        $key = (string) ($source['key'] ?? '');

        // A custom source limited to one section carries its handle too (see
        // modifyCustomSource()), but the handle URL would select the section's
        // own source, not the custom one.
        $handle = str_starts_with($key, 'section:') ? ($source['data']['handle'] ?? null) : null;

        if (! is_string($handle) || $handle === '') {
            return null;
        }

        return sprintf(
            'content/%s/%s',
            is_string($page) && $page !== '' ? ElementSourcesService::pageSlug($page) : 'entries',
            $handle,
        );
    }

    #[Override]
    public static function supportsSourceBadgeCounts(): bool
    {
        return true;
    }

    #[Override]
    protected static function defineSources(string $context): array
    {
        if (in_array($context, [ElementSources::CONTEXT_INDEX, ElementSources::CONTEXT_RESTRICTED_MODAL, ElementSources::CONTEXT_NAVIGATION])) {
            $sections = Sections::getEditableSections();
            $editable = true;
        } else {
            $sections = Sections::getAllSections();
            $editable = null;
        }

        $sectionIds = [];
        $sectionsByType = [];

        foreach ($sections as $section) {
            $sectionIds[] = $section->id;
            $sectionsByType[$section->type->value][] = $section;
        }

        $sources = [
            [
                'key' => '*',
                'label' => t('All entries'),
                'criteria' => [
                    'sectionId' => $sectionIds,
                    'editable' => $editable,
                ],
                'defaultSort' => ['postDate', 'desc'],
            ],
        ];

        $sectionTypes = [
            SectionType::Single->value => t('Singles'),
            SectionType::Channel->value => t('Channels'),
            SectionType::Structure->value => t('Structures'),
        ];

        $user = currentUser();

        foreach ($sectionTypes as $type => $heading) {
            if (! empty($sectionsByType[$type])) {
                $sources[] = ['heading' => $heading, 'handle' => $type];

                foreach ($sectionsByType[$type] as $section) {
                    /** @var Section $section */
                    $source = [
                        'key' => 'section:'.$section->uid,
                        'label' => t($section->name, category: 'site'),
                        'sites' => $section->getSiteIds(),
                        'data' => [
                            'type' => $type,
                            'handle' => $section->handle,
                            'section-id' => $section->id,
                        ],
                        'criteria' => [
                            'sectionId' => $section->id,
                            'editable' => $editable,
                        ],
                    ];

                    if ($context === ElementSources::CONTEXT_NAVIGATION) {
                        $sources[] = $source;

                        continue;
                    }

                    $source['data']['entry-type-ids'] = array_map(fn (EntryType $entryType): ?int => $entryType->id, $section->getEntryTypes());

                    if ($type === SectionType::Structure->value) {
                        $source['defaultSort'] = ['structure', 'asc'];
                        $source['structureId'] = $section->structureId;
                        // What StructurePolicy::edit() checks, without looking the structure and its section up again
                        $source['structureEditable'] = $user && $section->structureId && $user->can("saveEntries:$section->uid");
                    } elseif ($type === SectionType::Single->value) {
                        $source['defaultSort'] = ['title', 'asc'];
                    } else {
                        $source['defaultSort'] = ['postDate', 'desc'];
                    }

                    $sources[] = $source;
                }
            }
        }

        return $sources;
    }

    /**
     * @param  array{condition?: array{conditionRules?: array<array-key, mixed>}, data?: array<string, string>}  $config
     * @return array{condition?: array{conditionRules?: array<array-key, mixed>}, data?: array<string, string>}
     */
    #[Override]
    public static function modifyCustomSource(array $config): array
    {
        $rules = self::sourceWideConditionRules($config['condition']['conditionRules'] ?? []);

        if ($rules === []) {
            return $config;
        }

        // see if it's limited to one section
        /** @var array{class: class-string, values?: string[]}|null $sectionRule */
        $sectionRule = Arr::first(
            $rules,
            fn (array $rule): bool => $rule['class'] === SectionConditionRule::class,
        );
        $sectionOptions = $sectionRule['values'] ?? null;

        if ($sectionOptions && count($sectionOptions) === 1) {
            if ($section = Sections::getSectionByUid(reset($sectionOptions))) {
                $config['data']['handle'] = $section->handle;
            }
        }

        // see if it specifies any entry types
        /** @var TypeConditionRule|null $entryTypeRule */
        $entryTypeRule = Arr::first(
            $rules,
            fn (array $rule): bool => $rule['class'] === TypeConditionRule::class,
        );
        $entryTypeOptions = $entryTypeRule['values'] ?? null;

        if ($entryTypeOptions) {
            $entryType = EntryTypes::getEntryTypeByUid(reset($entryTypeOptions));
            if ($entryType) {
                $config['data']['entry-type'] = $entryType->handle;
            }
        }

        return $config;
    }

    /**
     * The rules a custom source's condition holds every one of its entries to.
     *
     * Conditions saved since rule groups arrived store `{operator, rules}`;
     * older ones a flat list, implicitly all required. Only an “and” group's
     * own rules apply source-wide — under “or”, or nested a group down, a rule
     * limits some entries rather than all of them.
     *
     * @param  array<array-key, mixed>  $rules
     * @return list<array{class: class-string, values?: string[]}>
     */
    private static function sourceWideConditionRules(array $rules): array
    {
        if (isset($rules['operator']) || isset($rules['rules'])) {
            if (strtolower((string) ($rules['operator'] ?? 'and')) !== 'and') {
                return [];
            }

            $rules = is_array($rules['rules'] ?? null) ? $rules['rules'] : [];
        }

        return array_values(array_filter(
            $rules,
            fn (mixed $rule): bool => is_array($rule) && isset($rule['class']) && is_string($rule['class']),
        ));
    }

    #[Override]
    protected static function defineFieldLayouts(?string $source): array
    {
        if ($source === '*') {
            $sections = Sections::getAllSections()->all();
        } elseif ($source !== null && preg_match('/^section:(.+)$/', $source, $matches)) {
            $sections = array_filter([
                Sections::getSectionByUid($matches[1]),
            ]);
        }

        if (isset($sections)) {
            $entryTypes = array_values(array_unique(array_merge(
                ...array_map(fn (Section $section): array => $section->getEntryTypes(), $sections),
            )));
        } else {
            // get all entry types, including those which may only be used by Matrix fields
            $entryTypes = EntryTypes::getAllEntryTypes()->all();
        }

        return array_map(fn (EntryType $entryType): FieldLayout => $entryType->getFieldLayout(), $entryTypes);
    }

    /** @return array<int, class-string|array<string, scalar|null>|object> */
    #[Override]
    protected static function defineActions(string $source): array
    {
        // Get the selected site
        $elementQuery = app(CurrentElementIndex::class)->isActive()
            ? app(CurrentElementIndex::class)->query()
            : null;
        $site = $elementQuery && is_numeric($elementQuery->siteId)
            ? Sites::getSiteById((int) $elementQuery->siteId)
            : Sites::getCurrentSite();

        // Get the section we need to check permissions on
        if (preg_match('/^section:(\d+)$/', $source, $matches)) {
            $section = Sections::getSectionById((int) $matches[1]);
        } elseif (preg_match('/^section:(.+)$/', $source, $matches)) {
            $section = Sections::getSectionByUid($matches[1]);
        } else {
            $section = null;
        }

        // Now figure out what we can do with these
        $actions = [];

        if ($section) {
            $user = currentUser();

            if (
                $section->type === SectionType::Structure &&
                $user->can('createEntries:'.$section->uid)
            ) {
                $newEntryUrl = Url::cpUrl(
                    'entries/'.$section->handle.'/new',
                    Sites::isMultiSite() ? ['site' => $site->handle] : [],
                );
                $type = static::lowerDisplayName();

                $actions[] = new ClientAction(
                    key: 'new-sibling-before',
                    label: t('Create a new {type} before', ['type' => $type]),
                    event: 'craft:new-element',
                    detail: ['url' => $newEntryUrl, 'param' => 'before'],
                    bulk: false,
                );

                $actions[] = new ClientAction(
                    key: 'new-sibling-after',
                    label: t('Create a new {type} after', ['type' => $type]),
                    event: 'craft:new-element',
                    detail: ['url' => $newEntryUrl, 'param' => 'after'],
                    bulk: false,
                );

                if ($section->maxLevels !== 1) {
                    $actions[] = new ClientAction(
                        key: 'new-child',
                        label: t('Create a new child {type}', ['type' => $type]),
                        event: 'craft:new-element',
                        detail: ['url' => $newEntryUrl, 'param' => 'parentId'],
                        bulk: false,
                        selectionAttribute: 'acceptsChildren',
                    );
                }
            }

            if (
                $user->can("createEntries:$section->uid") &&
                $user->can("saveEntries:$section->uid")
            ) {
                $actions[] = [
                    'type' => Duplicate::class,
                    'asDrafts' => true,
                ];

                if ($section->type === SectionType::Structure && $section->maxLevels !== 1) {
                    $actions[] = [
                        'type' => Duplicate::class,
                        'asDrafts' => true,
                        'deep' => true,
                    ];
                }

                $actions[] = ClientAction::copy();
                $actions[] = new ClientAction(
                    key: 'move-to-section',
                    label: t('Move to…'),
                    event: 'entries:move-to-section',
                    detail: [
                        'siteId' => $site->id,
                        'currentSectionUid' => $section->uid,
                    ],
                    selectionAttribute: 'movable',
                );
            }

            $actions[] = Delete::class;

            if ($user->can("deleteEntries:$section->uid")
                && $section->type === SectionType::Structure
                && $section->maxLevels !== 1
                && $user->can("deletePeerEntries:$section->uid")
            ) {
                $actions[] = [
                    'type' => Delete::class,
                    'withDescendants' => true,
                ];
            }
        } else {
            $actions[] = ClientAction::copy();
        }

        if (
            (
                $section &&
                $section->propagationMethod === PropagationMethod::Custom &&
                $section->getHasMultiSiteEntries() &&
                $user->can("deleteEntriesForSite:$section->uid")
            ) ||
            (
                ! $section &&
                str_starts_with($source, 'custom:') &&
                Sites::isMultiSite() &&
                Sections::getEditableSections()
                    ->contains(fn (Section $section): bool => $section->propagationMethod === PropagationMethod::Custom)
            )
        ) {
            $actions[] = DeleteForSite::class;
        }

        $actions[] = Restore::class;

        return $actions;
    }

    #[Override]
    protected static function includeSetStatusAction(): bool
    {
        return true;
    }

    /** @return array<string, scalar|null> */
    #[Override]
    public static function baseBulkDuplicateAttributes(): array
    {
        return [
            ...parent::baseBulkDuplicateAttributes(),
            'sectionId' => null,
        ];
    }

    /** @return array<array-key, string|array<string, scalar|callable|null>> */
    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            'title' => t('Title'),
            'slug' => t('Slug'),
            'uri' => t('URI'),
            [
                'label' => t('Section'),
                'orderBy' => function (int $dir): FixedOrderExpression {
                    $sectionIds = Sections::getAllSections()
                        ->sort(
                            fn (Section $a, Section $b): int => $dir === SORT_ASC
                                ? $a->name <=> $b->name
                                : $b->name <=> $a->name
                        )
                        ->pluck('id')
                        ->all();

                    return new FixedOrderExpression('entries.sectionId', $sectionIds);
                },
                'attribute' => 'section',
            ],
            [
                'label' => t('Entry Type'),
                'orderBy' => function (int $dir): FixedOrderExpression {
                    $entryTypeIds = EntryTypes::getAllEntryTypes()
                        ->sort(fn (EntryType $a, EntryType $b): int => $dir === SORT_ASC
                            ? $a->name <=> $b->name
                            : $b->name <=> $a->name)
                        ->pluck('id')
                        ->all();

                    return new FixedOrderExpression('entries.typeId', $entryTypeIds);
                },
                'attribute' => 'type',
            ],
            [
                'label' => t('Post Date'),
                'orderBy' => function (int $dir) {
                    $postDate = DB::getQueryGrammar()->wrap('entries.postDate');

                    if ($dir === SORT_ASC) {
                        if (DB::isMysql()) {
                            return DB::raw("$postDate IS NOT NULL DESC, $postDate ASC");
                        }

                        return DB::raw("$postDate ASC NULLS LAST");
                    }
                    if (DB::isMysql()) {
                        return DB::raw("$postDate IS NULL DESC, $postDate DESC");
                    }

                    return DB::raw("$postDate DESC NULLS FIRST");
                },
                'attribute' => 'postDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Expiry Date'),
                'orderBy' => 'expiryDate',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Created'),
                'orderBy' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Updated'),
                'orderBy' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
        ];
    }

    /** @return array<string, array<string, string>> */
    #[Override]
    protected static function defineTableAttributes(): array
    {
        $attributes = array_merge(parent::defineTableAttributes(), [
            'section' => ['label' => t('Section')],
            'type' => ['label' => t('Entry Type')],
            'authors' => ['label' => t('Authors')],
            'ancestors' => ['label' => t('Ancestors')],
            'parent' => ['label' => t('Parent')],
            'postDate' => ['label' => t('Post Date')],
            'expiryDate' => ['label' => t('Expiry Date')],
            'revisionNotes' => ['label' => t('Revision Notes')],
            'revisionCreator' => ['label' => t('Last Edited By')],
            'drafts' => ['label' => t('Drafts')],
        ]);

        // Hide Author & Last Edited By from Craft Solo
        if (Edition::get() === Edition::Solo) {
            unset($attributes['authors'], $attributes['revisionCreator']);
        }

        return $attributes;
    }

    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = ['status'];

        if ($source === '*') {
            $attributes[] = 'section';
        }

        // Singles have no meaningful post or expiry dates, or authors.
        if (! self::isSingleSource($source)) {
            $attributes[] = 'postDate';
            $attributes[] = 'expiryDate';
            $attributes[] = 'authors';
        }

        $attributes[] = 'link';

        return $attributes;
    }

    /**
     * Whether a source is a single section's own.
     */
    private static function isSingleSource(string $source): bool
    {
        return preg_match('/^section:(.+)$/', $source, $matches) === 1
            && Sections::getSectionByUid($matches[1])?->type === SectionType::Single;
    }

    /** @return array<string, array<string, string|callable>> */
    #[Override]
    protected static function defineCardAttributes(): array
    {
        $currentUser = currentUserElement();

        $attributes = array_merge(parent::defineCardAttributes(), [
            'section' => [
                'label' => t('Section'),
                'placeholder' => fn (): string => t('Section'),
            ],
            'type' => [
                'label' => t('Entry Type'),
                'placeholder' => fn (): string => t('Entry Type'),
            ],
            'authors' => [
                'label' => t('Authors'),
                'placeholder' => fn () => $currentUser ? app(ElementHtml::class)->elementChipHtml($currentUser) : '',
            ],
            'parent' => [
                'label' => t('Parent'),
                'placeholder' => fn (): string => Html::tag(
                    'span',
                    t('Parent {type} Title', ['type' => self::displayName()]),
                    ['class' => 'card-placeholder'],
                ),
            ],
            'postDate' => [
                'label' => t('Post Date'),
                'placeholder' => fn () => now()->subDays(15),
            ],
            'expiryDate' => [
                'label' => t('Expiry Date'),
                'placeholder' => fn () => now()->addDays(15),
            ],
            'revisionNotes' => [
                'label' => t('Revision Notes'),
                'placeholder' => fn (): string => t('Revision Notes'),
            ],
            'revisionCreator' => [
                'label' => t('Last Edited By'),
                'placeholder' => fn () => $currentUser ? app(ElementHtml::class)->elementChipHtml($currentUser) : '',
            ],
            'drafts' => [
                'label' => t('Drafts'),
                'placeholder' => fn (): string => Html::tag(
                    'span',
                    t('Draft {num}', ['num' => 1]),
                    ['class' => 'card-placeholder'],
                ),
            ],
        ]);

        // Hide Author & Last Edited By from Craft Solo
        if (Edition::get() === Edition::Solo) {
            unset($attributes['authors'], $attributes['revisionCreator']);
        }

        return $attributes;
    }

    /** @param array<string, scalar|callable|null> $attribute */
    #[Override]
    public static function attributePreviewHtml(array $attribute): mixed
    {
        return match ($attribute['value']) {
            'authors', 'parent', 'revisionCreator', 'drafts' => $attribute['placeholder'],
            default => parent::attributePreviewHtml($attribute),
        };
    }

    /** @return array<string, class-string|array<array-key, scalar|array<string, int>|null>>|null|false */
    #[Override]
    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        switch ($handle) {
            case 'author':
            case 'authors':
                $entryIds = array_map(fn (ElementInterface $entry): ?int => $entry->id, $sourceElements);

                $map = DB::table(Table::ENTRIES_AUTHORS)
                    ->select([
                        'entryId as source',
                        'authorId as target',
                    ])
                    ->whereIn('entryId', $entryIds)
                    ->orderBy('sortOrder')
                    ->get()
                    ->map(fn (object $row): array => (array) $row)
                    ->all();

                return [
                    'elementType' => User::class,
                    'map' => $map,
                    'criteria' => [
                        'status' => null,
                    ],
                ];

            default:
                return self::traitEagerLoadingMap($sourceElements, $handle);
        }
    }

    /**
     * Returns the GraphQL type name that entries should use, based on their entry type.
     */
    public static function gqlTypeName(EntryType $entryType): string
    {
        // Don't use override data
        $entryType = $entryType->original ?? $entryType;

        return sprintf('%s_Entry', $entryType->handle);
    }

    #[Override]
    public static function baseGqlType(): Type
    {
        return EntryInterface::getType();
    }

    /** @return string[] */
    #[Override]
    public static function gqlScopesByContext(mixed $context): array
    {
        /** @var Section $section */
        $section = $context['section'];

        return ["sections.$section->uid"];
    }

    #[Override]
    protected static function prepElementQueryForTableAttribute(ElementQueryInterface $elementQuery, string $attribute): void
    {
        match ($attribute) {
            'authors' => $elementQuery->andWith(['authors', ['status' => null]]),
            default => parent::prepElementQueryForTableAttribute($elementQuery, $attribute),
        };
    }

    /** @return string[] */
    #[Override]
    public function attributes(): array
    {
        $names = array_flip($this->traitAttributes());

        unset($names['deletedWithEntryType'], $names['deletedWithSection']);

        $names['authorId'] = true;
        $names['authorIds'] = true;
        $names['typeId'] = true;

        return array_keys($names);
    }

    #[Override]
    public function extraFields(): array
    {
        $names = $this->traitExtraFields();
        $names[] = 'author';
        $names[] = 'authors';
        $names[] = 'section';
        $names[] = 'type';

        return $names;
    }

    #[Override]
    public function attributeLabels(): array
    {
        $authorLabel = t('{max, plural, =1{Author} other {Authors}}', [
            'max' => $this->getSection()->maxAuthors ?? PHP_INT_MAX,
        ]);

        return array_merge(parent::attributeLabels(), [
            'authorId' => $authorLabel,
            'authorIds' => $authorLabel,
            'expiryDate' => t('Expiry Date'),
            'postDate' => t('Post Date'),
            'typeId' => t('Entry Type'),
        ]);
    }

    /** @param array<string, array<array-key, int|string>|int|string|null> $values */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        // Existing entries can only change sections via `entries/move-to-section`, which checks the move permissions
        if (isset($this->id)) {
            unset($values['sectionId']);
        }

        $authorIds = Arr::pull($values, 'authorIds');
        $authorId = Arr::pull($values, 'authorId');

        // Typecasting would turn a date that can't be parsed into null, clearing the date, so keep the current one
        // and have validation report it
        $this->unparsableDateAttributes = [];
        foreach (['postDate', 'expiryDate'] as $attribute) {
            $value = $values[$attribute] ?? null;
            $isEmpty = is_array($value)
                ? empty($value['datetime']) && empty($value['date']) && empty($value['time'])
                : ! $value;

            if (! $isEmpty && ! DateTimeHelper::toDateTime($value)) {
                $this->unparsableDateAttributes[] = $attribute;
                unset($values[$attribute]);
            }
        }

        parent::setAttributesFromRequest($values);

        // Only set the author if the user has permission to change it
        if (
            ($authorIds !== null || $authorId !== null) &&
            isset($this->sectionId)
        ) {
            $authorIds = $this->normalizeAuthorIds($authorIds ?? $authorId);
            $this->_authorsErasedByImport = $this->importing && $authorIds === [];
            $oldAuthorIds = $this->getAuthorIds();
            if (
                $authorIds !== $oldAuthorIds &&
                ($this->canChangeAuthor() || $this->importing)
            ) {
                $this->_oldAuthorIds = $oldAuthorIds;
                $this->setAuthorIds($authorIds);
            }
        }

        // Did the entry type just change?
        if (isset($this->_typeId, $this->_oldTypeId) && $this->_typeId !== $this->_oldTypeId) {
            $this->handleChangedTypeId();
        }
    }

    /**
     * Returns whether the posted value for a date attribute couldn’t be parsed, so the attribute kept its value.
     *
     * @internal
     */
    public function hasUnparsableDate(string $attribute): bool
    {
        return in_array($attribute, $this->unparsableDateAttributes, true);
    }

    #[Override]
    public function shouldValidateTitle(): bool
    {
        $entryType = $this->getType();
        if (! $entryType->hasTitleField) {
            return false;
        }
        $fieldLayout = $entryType->getFieldLayout();

        try {
            /** @var EntryTitleField $titleField */
            $titleField = $fieldLayout->getField('title');
        } catch (InvalidArgumentException) {
            return true;
        }

        // Check the field’s tab conditions, too
        return $titleField->required && $fieldLayout->getFirstVisibleElementByType(EntryTitleField::class, $this) === $titleField;
    }

    public function getColor(): ?Color
    {
        return $this->getType()->getColor();
    }

    /** @return array<int, array{siteId: int, propagate: bool, enabledByDefault: bool}> */
    #[Override]
    public function getSupportedSites(): array
    {
        if (isset($this->fieldId)) {
            return $this->getField()->getSupportedSitesForElement($this);
        }

        if (! isset($this->sectionId)) {
            throw new RuntimeException('Either `sectionId` or `fieldId` + `ownerId` must be set on the entry.');
        }

        $section = $this->getSection();
        /** @var Site[] $allSites */
        $allSites = Sites::getAllSites(true)->keyBy('id')->all();
        $sites = [];

        // If the section is leaving it up to entries to decide which sites to be propagated to,
        // figure out which sites the entry is currently saved in
        if (
            ($this->duplicateOf->id ?? $this->id) &&
            $section->propagationMethod === PropagationMethod::Custom
        ) {
            if ($this->id) {
                // Read the rows directly, so the element’s unsaved archived or trashed state doesn’t hide them
                $currentSites = DB::table(Table::ELEMENTS_SITES)
                    ->where('elementId', $this->id)
                    ->pluck('siteId')
                    ->all();
            } else {
                $currentSites = [];
            }

            // If this is being duplicated from another element (e.g. a draft), include any sites the source element is saved to as well
            if (! empty($this->duplicateOf->id)) {
                array_push($currentSites, ...self::find()
                    ->status(null)
                    ->id($this->duplicateOf->id)
                    ->site('*')
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->revisions($this->duplicateOf->getIsRevision())
                    ->pluck('elements_sites.siteId')
                    ->all()
                );
            }

            $currentSites = array_flip($currentSites);
        }

        foreach ($section->getSiteSettings() as $siteSettings) {
            [$include, $propagate] = match ($section->propagationMethod) {
                PropagationMethod::None => [$siteSettings->siteId === $this->siteId, true],
                PropagationMethod::SiteGroup => [$allSites[$siteSettings->siteId]->groupId === $allSites[$this->siteId]->groupId, true],
                PropagationMethod::Language => [$allSites[$siteSettings->siteId]->getLanguage() === $allSites[$this->siteId]->getLanguage(), true],
                PropagationMethod::Custom => [
                    true,
                    // Only actually propagate to this site if it's the current site, or the entry has been assigned
                    // a status for this site, or the entry already exists for this site
                    (
                        $siteSettings->siteId === $this->siteId ||
                        $this->getEnabledForSite($siteSettings->siteId) !== null ||
                        isset($currentSites[$siteSettings->siteId])
                    ),
                ],
                default => [true, true],
            };

            if ($include) {
                $sites[] = [
                    'siteId' => $siteSettings->siteId,
                    'propagate' => $propagate,
                    'enabledByDefault' => $siteSettings->enabledByDefault,
                ];
            }
        }

        return $sites;
    }

    #[Override]
    protected function cacheTags(): array
    {
        $type = $this->getType();

        $tags = [
            sprintf('entryType:%s', $type->id),
        ];

        // Did the entry type just change?
        if ($type->id !== $this->_oldTypeId) {
            $tags[] = "entryType:$this->_oldTypeId";
        }

        if (isset($this->sectionId)) {
            $tags[] = "section:$this->sectionId";
        } elseif (isset($this->fieldId)) {
            $tags[] = "field:$this->fieldId";
        }

        return $tags;
    }

    /**
     * @throws RuntimeException if [[siteId]] is not set to a site ID that the entry’s section is enabled for
     */
    public function getUriFormat(): ?string
    {
        if (isset($this->fieldId)) {
            return $this->getField()->getUriFormatForElement($this);
        }

        if (! isset($this->sectionId)) {
            throw new RuntimeException('Either `sectionId` or `fieldId` + `ownerId` must be set on the entry.');
        }

        $sectionSiteSettings = $this->getSection()->getSiteSettings();

        if (! isset($sectionSiteSettings[$this->siteId])) {
            throw new RuntimeException('Entry’s section ('.$this->sectionId.') is not enabled for site '.$this->siteId);
        }

        return $sectionSiteSettings[$this->siteId]->uriFormat;
    }

    /** @return array{string, array{template: string, variables: array{entry: self}}}|ElementRoute|null */
    protected function route(): array|ElementRoute|null
    {
        // Make sure that the entry is actually live
        if (! $this->previewing && $this->getStatus() !== self::STATUS_LIVE) {
            return null;
        }

        if (! $section = $this->getSection()) {
            return null;
        }

        // Make sure the section is set to have URLs for this site
        $sectionSiteSettings = $section->getSiteSettings()[$this->siteId] ?? null;

        if (! $sectionSiteSettings?->hasUrls) {
            return null;
        }

        if ($destination = $this->getRouteDestination()) {
            return $destination;
        }

        return [
            'templates/render', [
                'template' => (string) $sectionSiteSettings->template,
                'variables' => [
                    'entry' => $this,
                ],
            ],
        ];
    }

    /** Resolves the configured destination without dispatching the SetRoute event. */
    public function getRouteDestination(): ?ElementRoute
    {
        if (! $this->previewing && $this->getStatus() !== self::STATUS_LIVE) {
            return null;
        }

        if ($field = $this->getField()) {
            $route = $field->getRouteForElement($this);

            return $route instanceof ElementRoute ? $route : null;
        }

        $settings = $this->getSection()?->getSiteSettings()[$this->siteId] ?? null;

        return $settings?->hasUrls && $settings->route ? new ElementRoute($settings->route) : null;
    }

    /** @return list<ActionItem> */
    #[Override]
    protected function crumbs(): array
    {
        $section = $this->getSection();

        if (! $section) {
            return [];
        }

        $page = $section->getPage();
        $crumbs = [
            new ActionItem()
                ->label($page && $page !== 'Entries' ? t($page, category: 'site') : t('Entries'))
                ->href(Url::cpUrl(sprintf('content/%s', $page ? ElementSourcesService::pageSlug($page) : 'entries'))),
        ];

        $sourceKey = "section:$section->uid";
        $sourceExists = ElementSources::sourceExists(self::class, $sourceKey);
        // A page with one source has nothing to choose between, and the page
        // and the source are the same place, so a crumb for each would repeat.
        $onlySource = $sourceExists && ElementSources::getSources(self::class, page: $page, siteId: $this->siteId)
            ->reject(fn (array $source): bool => $source['type'] === ElementSourcesService::TYPE_HEADING)
            ->count() === 1;

        // A single with a source of its own is named by the entry chip that
        // follows, so it only needs its page, and not even that when it's the
        // page's only source: the page and the single are the same place.
        if ($section->type === SectionType::Single && $sourceExists) {
            return $onlySource ? [] : $crumbs;
        }

        // Is the section’s source enabled? If it's the page's only source, the
        // page crumb already names it.
        if ($sourceExists && ! $onlySource) {
            $sections = Sections::getEditableSections();

            // Filter out any sections that aren’t enabled for this site
            $requestedSite = app(RequestedSite::class)->get();
            if ($requestedSite) {
                $sections = $sections->filter(fn (Section $s): bool => in_array($requestedSite->id, $s->getSiteIds()));
            }

            // Filter out any sections that don’t have an enabled source / don’t belong in this page
            $sources = ElementSources::getSources(self::class, page: $page)->all();
            $sourceKeys = array_flip(array_filter(array_map(fn (array $source) => $source['key'] ?? null, $sources)));
            $sectionOptions = $sections
                ->filter(fn (Section $s): bool => isset($sourceKeys["section:$s->uid"]))
                ->map(fn (Section $s): array => [
                    'type' => 'link',
                    'label' => $s->getUiLabel(),
                    'href' => Url::cpUrl($s->getCpIndexUri()),
                    'selected' => $s->id === $section->id,
                ]);

            $current = $sectionOptions->first(fn (array $o): bool => $o['selected'])
                ?? $sectionOptions->first();

            // A crumb is an action item like the options are, so the current
            // one doubles as the crumb and the whole set as its menu. One
            // option is no choice at all, so it gets a plain crumb.
            $crumbs[] = new ActionItem()
                ->label($current['label'])
                ->href($current['href'])
                ->items($sectionOptions->count() > 1 ? $sectionOptions->all() : []);
        } elseif (! $sourceExists && $section->type !== SectionType::Single) {
            // Just show its name w/o a link
            $crumbs[] = new ActionItem()->label($section->getUiLabel());
        }

        if ($section->type === SectionType::Structure) {
            $user = currentUser();

            $ancestors = $this->getAncestors();
            if ($ancestors instanceof ElementQueryInterface) {
                $ancestors->status(null);
            }

            foreach ($ancestors->get()->filter(fn ($ancestor) => $user->can('view', $ancestor)) as $ancestor) {
                $crumbs[] = [
                    'html' => app(ElementHtml::class)->elementChipHtml($ancestor, [
                        'appearance' => Appearance::Plain->value,
                        'hyperlink' => true,
                    ]),
                ];
            }
        }

        return $crumbs;
    }

    #[Override]
    public function getUiLabel(): string
    {
        if ($this->fieldId) {
            $entryType = $this->getType();
            if (
                ! $entryType->hasTitleField &&
                ! $entryType->titleFormat &&
                (! $entryType->uiLabelFormat || $entryType->uiLabelFormat === '{title}')
            ) {
                return '';
            }
        }

        return parent::getUiLabel();
    }

    protected function uiLabel(): ?string
    {
        $entryType = $this->getType();

        if ($entryType->uiLabelFormat && $entryType->uiLabelFormat !== '{title}') {
            $uiLabel = renderObjectTemplate(
                $entryType->uiLabelFormat,
                $this,
                ElementHelper::objectTemplateDateVariables($this, $entryType->uiLabelFormat),
            );

            if ($uiLabel !== '') {
                return $uiLabel;
            }
        }

        if (! $this->fieldId && (! isset($this->title) || trim($this->title) === '')) {
            $section = $this->getSection();
            if ($section?->type === SectionType::Single) {
                return $section->getUiLabel();
            }

            return t('Untitled {type}', [
                'type' => self::lowerDisplayName(),
            ]);
        }

        return null;
    }

    #[Override]
    public function getChipLabelHtml(): string
    {
        $html = parent::getChipLabelHtml();

        if ($html !== '') {
            return $html;
        }

        return Html::tag('em', t($this->getType()->name, category: 'site'), [
            'class' => 'light',
        ]);
    }

    #[Override]
    public function showStatusIndicator(): bool
    {
        return $this->getType()->showStatusField;
    }

    public function getCardTitle(): string
    {
        return $this->getType()->getUiLabel();
    }

    /** @return array<int, array{label: string, urlFormat: string}> */
    #[Override]
    protected function previewTargets(): array
    {
        if ($this->fieldId) {
            return parent::previewTargets();
        }

        return array_map(function (array $previewTarget): array {
            $previewTarget['label'] = t($previewTarget['label'], category: 'site');

            return $previewTarget;
        }, $this->getSection()->previewTargets ?? []);
    }

    public function getIcon(): ?string
    {
        return $this->getType()->getIcon();
    }

    /**
     * Returns the reference string to this element.
     */
    public function getRef(): ?string
    {
        if (isset($this->fieldId)) {
            return null;
        }

        return $this->getSection()->handle.'/'.$this->slug;
    }

    #[Override]
    public function getIsTitleTranslatable(): bool
    {
        return $this->getType()->titleTranslationMethod !== TranslationMethod::None;
    }

    #[Override]
    public function getTitleTranslationDescription(): ?string
    {
        return $this->getType()->titleTranslationMethod->description();
    }

    #[Override]
    public function getTitleTranslationKey(): string
    {
        $type = $this->getType();

        return $type->titleTranslationMethod->elementKey($this, $type->titleTranslationKeyFormat);
    }

    #[Override]
    public function getIsSlugTranslatable(): bool
    {
        return $this->getType()->slugTranslationMethod !== TranslationMethod::None;
    }

    #[Override]
    public function getSlugTranslationDescription(): ?string
    {
        return $this->getType()->slugTranslationMethod->description();
    }

    #[Override]
    public function getSlugTranslationKey(): string
    {
        $type = $this->getType();

        return $type->slugTranslationMethod->elementKey($this, $type->slugTranslationKeyFormat);
    }

    #[Override]
    public function getFieldLayout(): ?FieldLayout
    {
        try {
            return $this->getType()->getFieldLayout();
        } catch (RuntimeException) {
            // The entry type was probably deleted
            return null;
        }
    }

    public function getExpiryDate(): ?DateTimeInterface
    {
        return $this->expiryDate;
    }

    /**
     * Returns whether an entry with the given post and expiry dates is pending, live or expired right now.
     *
     * “Now” is the end of the current minute, as in entry queries, so an entry’s status, its stored status and the
     * results of entry queries all change in the same minute.
     *
     * @return self::STATUS_LIVE|self::STATUS_PENDING|self::STATUS_EXPIRED
     */
    private static function statusForDates(?DateTimeInterface $postDate, ?DateTimeInterface $expiryDate): string
    {
        $now = now()->endOfMinute();

        return match (true) {
            ! $postDate || $postDate > $now => self::STATUS_PENDING,
            $expiryDate && $expiryDate <= $now => self::STATUS_EXPIRED,
            default => self::STATUS_LIVE,
        };
    }

    /**
     * Returns the lock that saves and scheduled status updates take on an entry’s `entries` row. On PostgreSQL,
     * `FOR NO KEY UPDATE` still makes them wait for each other, without blocking inserts that reference the entry
     * by foreign key.
     */
    private static function rowLock(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'for no key update' : 'for update';
    }

    /**
     * @return Builder A query for the `entries` rows of entries that aren’t drafts, revisions or deleted
     */
    private static function canonicalEntryRows(): Builder
    {
        return DB::table(Table::ENTRIES, 'entries')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', '=', 'entries.id')
            ->whereNull('elements.draftId')
            ->whereNull('elements.revisionId')
            ->whereNull('elements.dateDeleted');
    }

    /**
     * Returns nothing while the deprecated `staticStatuses` config setting is on. Entry queries then read the stored
     * statuses, and `craft:update-statuses` keeps them up to date by re-saving entries.
     *
     * @internal
     */
    public static function findIdsWithOutdatedStatus(): array
    {
        if (Cms::config()->staticStatuses) {
            return [];
        }

        $now = Query::prepareDateForDb(now()->endOfMinute());

        // Saving an entry stores whether its dates make it pending, live or expired. After that, its stored status
        // only goes out of date when its post date or expiry date passes. So this only looks for pending entries
        // whose post date passed and live entries whose expiry date passed. Each runs as its own query on `entries`
        // alone, so it can use the (status, postDate) or (status, expiryDate) index.
        $ids = DB::table(Table::ENTRIES)
            ->where('status', self::STATUS_PENDING)
            ->where('postDate', '<=', $now)
            ->pluck('id')
            ->merge(DB::table(Table::ENTRIES)
                ->where('status', self::STATUS_LIVE)
                ->where('expiryDate', '<=', $now)
                ->pluck('id'));

        return $ids
            ->chunk(1000)
            ->flatMap(fn (Collection $chunk) => DB::table(Table::ELEMENTS)
                ->whereIn('id', $chunk->all())
                ->whereNull('draftId')
                ->whereNull('revisionId')
                ->whereNull('dateDeleted')
                ->pluck('id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
    }

    /** @internal */
    public static function updateStoredStatus(int $elementId): ?array
    {
        return DB::transaction(function () use ($elementId): ?array {
            // Saves lock the same row. If a save or another run updated the status first, this finds nothing to
            // change, so only one of them dispatches the change.
            $row = DB::table(Table::ENTRIES)
                ->where('id', $elementId)
                ->lock(self::rowLock())
                ->first(['status', 'postDate', 'expiryDate']);

            if ($row === null) {
                return null;
            }

            $dateStatus = self::statusForDates(
                $row->postDate !== null ? (DateTimeHelper::toDateTime($row->postDate) ?: null) : null,
                $row->expiryDate !== null ? (DateTimeHelper::toDateTime($row->expiryDate) ?: null) : null,
            );

            if ($row->status === $dateStatus) {
                return null;
            }

            $before = self::storedStatuses([$elementId])[$elementId] ?? [];

            DB::table(Table::ENTRIES)
                ->where('id', $elementId)
                ->update(['status' => $dateStatus]);

            return ['before' => $before, 'status' => $dateStatus];
        });
    }

    /** @internal */
    public function getStoredStatusWrite(): ?array
    {
        return $this->storedStatusWrite;
    }

    /** @internal */
    public static function storedStatuses(array $elementIds): array
    {
        if ($elementIds === []) {
            return [];
        }

        $statuses = [];

        self::canonicalEntryRows()
            ->join(Table::ELEMENTS_SITES.' as elements_sites', 'elements_sites.elementId', '=', 'entries.id')
            // A deleted site keeps its `elements_sites` rows until the entry is saved again
            ->join(Table::SITES.' as sites', 'sites.id', '=', 'elements_sites.siteId')
            ->whereNull('sites.dateDeleted')
            ->whereIn('entries.id', $elementIds)
            ->get(['entries.id', 'elements_sites.siteId', 'entries.status', 'elements.archived', 'elements.enabled', 'elements_sites.enabled as enabledForSite'])
            ->each(function (object $row) use (&$statuses): void {
                $statuses[(int) $row->id][(int) $row->siteId] = match (true) {
                    (bool) $row->archived => self::STATUS_ARCHIVED,
                    ! $row->enabled || ! $row->enabledForSite => self::STATUS_DISABLED,
                    default => $row->status,
                };
            });

        return $statuses;
    }

    /**
     * Returns the entry’s section.
     *
     * ---
     * ```php
     * $section = $entry->section;
     * ```
     * ```twig
     * {% set section = entry.section %}
     * ```
     *
     * @throws RuntimeException if [[sectionId]] is missing or invalid
     */
    #[AllowedInSandbox]
    public function getSection(): ?Section
    {
        if (! isset($this->sectionId)) {
            return null;
        }

        if (! $section = Sections::getSectionById($this->sectionId)) {
            throw new RuntimeException("Invalid section ID: $this->sectionId");
        }

        return $section;
    }

    #[AllowedInSandbox]
    public function getTypeId(): int
    {
        return $this->getType()->id;
    }

    #[ElementProperty(ElementPropertyType::Id, 'The ID of the entry type that contains the entry.', readable: true, nonNull: true)]
    #[Gql(write: false)]
    #[Mcp(hint: 'New entries default to the section’s first entry type.')]
    public function setTypeId(int $typeId): void
    {
        $this->_typeId = $typeId;
        $this->_type = null;
        $this->fieldLayoutId = null;
    }

    /**
     * Returns the available entry types for the entry.
     *
     * @return EntryType[]
     *
     * @throws RuntimeException
     */
    public function getAvailableEntryTypes(bool $triggerEvent = true): array
    {
        $entryTypes = match (true) {
            isset($this->fieldId) => $this->getFieldEntryTypes(),
            isset($this->sectionId) => $this->getSection()->getEntryTypes(),
            default => throw new RuntimeException('Either `sectionId` or `fieldId` + `ownerId` must be set on the entry.'),
        };

        if ($triggerEvent) {
            event($event = new EntryTypesResolving($this, $entryTypes));

            return $event->entryTypes;
        }

        return $entryTypes;
    }

    /**
     * Returns the entry type.
     *
     * ---
     * ```php
     * $entryType = $entry->type;
     * ```
     * ```twig{1}
     * {% switch entry.type.handle %}
     *   {% case 'article' %}
     *     {% include "news/_article" %}
     *   {% case 'link' %}
     *     {% include "news/_link" %}
     * {% endswitch %}
     * ```
     *
     * @throws RuntimeException if [[typeId]] is invalid, or the section has no entry types
     */
    #[AllowedInSandbox]
    public function getType(): EntryType
    {
        if (isset($this->_type)) {
            return $this->_type;
        }

        if (isset($this->_typeId)) {
            $entryType = Arr::first(
                $this->getAvailableEntryTypes(false),
                fn (EntryType $entryType): bool => $entryType->id === $this->_typeId,
            );

            // Maybe the section/field no longer allows this type,
            // so get it directly from the Entries service instead
            if (! $entryType && ! $entryType = EntryTypes::getEntryTypeById($this->_typeId, true)) {
                throw new RuntimeException("Invalid entry type ID: $this->_typeId");
            }

            return $this->_type = $entryType;
        }

        // Default to the section/field's first entry type
        if (! $entryType = Arr::first($this->getAvailableEntryTypes())) {
            throw new RuntimeException('Entry is missing its type ID');
        }

        return $this->_type = $entryType;
    }

    public function workflow(): ?Workflow
    {
        return $this->getSection()?->getWorkflow();
    }

    /**
     * Returns the field's entry types without resolving nested entry owners.
     *
     * @return EntryType[]
     */
    private function getFieldEntryTypes(): array
    {
        $field = app(Fields::class)->getFieldById($this->fieldId);

        if (! $field instanceof ElementContainerFieldInterface) {
            throw new RuntimeException("Invalid field ID: $this->fieldId");
        }

        return array_values(array_filter(
            $field->getFieldLayoutProviders(),
            fn (FieldLayoutProviderInterface $provider): bool => $provider instanceof EntryType,
        ));
    }

    #[AllowedInSandbox]
    public function getAuthorId(): ?int
    {
        return $this->getAuthorIds()[0] ?? null;
    }

    /**
     * Sets the entry author’s ID.
     *
     * @param  int|array{0:int}|string|null  $authorId
     */
    #[ElementProperty(ElementPropertyType::Id, 'The primary entry author’s ID.', nullable: true, readable: true)]
    #[Gql(Gql::CanQueryAllUsers)]
    #[Mcp(hint: 'New entries default to the acting user.')]
    public function setAuthorId(array|int|string|null $authorId): void
    {
        $authorId = $this->normalizeAuthorIds($authorId)[0] ?? null;
        $this->setAuthorIds($authorId);
    }

    /**
     * Returns the primary entry authors’ IDs.
     *
     * @return int[]
     */
    #[AllowedInSandbox]
    public function getAuthorIds(): array
    {
        return $this->_authorIds ??= array_map(fn (User $author): ?int => $author->id, $this->getAuthors());
    }

    /** @return int[]|null */
    public function getOldAuthorIds(): ?array
    {
        return $this->_oldAuthorIds;
    }

    /**
     * Sets the entry authors’ IDs.
     *
     * @param  User[]|int[]|string|int|null  $authorIds
     */
    #[ElementProperty(ElementPropertyType::IdList, 'The entry authors’ IDs.', readable: true)]
    #[Gql(Gql::CanQueryAllUsers)]
    public function setAuthorIds(array|string|int|null $authorIds): void
    {
        $authorIds = $this->normalizeAuthorIds($authorIds);

        if (isset($this->_authorIds) && $authorIds === $this->_authorIds) {
            return;
        }

        $this->_authorIds = $authorIds;
        $this->_authors = null;
    }

    /**
     * @param  array<array-key, User|int|string>|string|int|null  $authorIds
     * @return int[]
     */
    private function normalizeAuthorIds(array|string|int|null $authorIds): array
    {
        if ($authorIds === '' || $authorIds === null) {
            return [];
        }

        // make sure we're working with an array
        $authorIds = Arr::wrap($authorIds);

        return array_map(fn ($id): int => (int) $id, $authorIds);
    }

    /**
     * Returns the entry author.
     *
     * ---
     * ```php
     * $author = $entry->author;
     * ```
     * ```twig
     * <p>By {{ entry.author.name }}</p>
     * ```
     *
     * @throws RuntimeException if [[authorId]] is set but invalid
     */
    #[AllowedInSandbox]
    public function getAuthor(): ?User
    {
        return $this->getAuthors()[0] ?? null;
    }

    /**
     * Sets the entry author.
     */
    public function setAuthor(?User $author = null): void
    {
        $this->setAuthors($author ? [$author] : []);
    }

    /**
     * Returns the entry authors.
     *
     * ---
     * ```php
     * $authors = $entry->authors;
     * ```
     * ```twig
     * {% for author in entry.authors %}
     *     <p>By {{ author.name }}</p>
     * {% endfor %}
     * ```
     *
     * @return User[]
     */
    #[AllowedInSandbox]
    public function getAuthors(): array
    {
        if (isset($this->_authors)) {
            return $this->_authors;
        }

        if (! isset($this->sectionId)) {
            $this->setAuthors([]);

            return $this->_authors;
        }

        if (isset($this->_authorIds)) {
            $this->setAuthors(User::find()
                ->id($this->_authorIds)
                ->fixedOrder()
                ->status(null)
                ->all());

            return $this->_authors;
        }

        if (isset($this->elementQueryResult) && count($this->elementQueryResult) > 1) {
            // eager-load authors for all queried entries
            Elements::eagerLoadElements(self::class, $this->elementQueryResult, ['authors']);

            // a clone isn't among the queried entries, so the eager-load won't have set its authors
            if (isset($this->_authors)) {
                return $this->_authors;
            }
        }

        $this->setAuthors(User::find()
            ->authorOf($this)
            ->status(null)
            ->join(
                Table::ENTRIES_AUTHORS.' as entries_authors',
                function (JoinClause $join): void {
                    $join->on('entries_authors.authorId', '=', 'users.id')
                        ->where('entries_authors.entryId', '=', $this->id);
                }
            )
            ->orderBy('entries_authors.sortOrder')
            ->all());

        return $this->_authors;
    }

    /**
     * Sets the entry authors.
     *
     * @param  User[]  $authors
     */
    public function setAuthors(array $authors): void
    {
        $this->_authors = $authors;
        $this->_authorIds = array_map(fn (User $author): ?int => $author->id, $authors);
    }

    #[Override]
    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status !== self::STATUS_ENABLED) {
            return $status;
        }

        return $this->status ?? $this->_status();
    }

    /**
     * @return self::STATUS_LIVE|self::STATUS_PENDING|self::STATUS_EXPIRED
     */
    private function _status(): string
    {
        return self::statusForDates($this->postDate, $this->expiryDate);
    }

    /**
     * Sets the status, if it’s stored statically.
     *
     * @param  self::STATUS_LIVE|self::STATUS_PENDING|self::STATUS_EXPIRED  $status
     */
    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function createAnother(): self
    {
        $entry = new self([
            'sectionId' => $this->sectionId,
            'fieldId' => $this->fieldId,
            'primaryOwnerId' => $this->getPrimaryOwnerId(),
            'ownerId' => $this->getOwnerId(),
            'sortOrder' => null,
            'typeId' => $this->typeId,
            'siteId' => $this->siteId,
            'authorIds' => $this->getAuthorIds(),
        ]);

        if ($section = $this->getSection()) {
            // Set the default status based on the section's settings
            /** @var SectionSiteSettings $siteSettings */
            $siteSettings = collect($section->getSiteSettings())->firstWhere('siteId', $this->siteId);
            $enabled = $siteSettings->enabledByDefault;
        } else {
            $enabled = true;
        }

        if (Sites::isMultiSite() && count($entry->getSupportedSites()) > 1) {
            $entry->enabled = true;
            $entry->setEnabledForSite($enabled);
        } else {
            $entry->enabled = $enabled;
            $entry->setEnabledForSite(true);
        }

        // Structure parent
        if ($section?->type === SectionType::Structure && $section->maxLevels !== 1) {
            $entry->setParentId($this->getParentId());
        }

        return $entry;
    }

    #[Override]
    protected function initialRevisionCreatorId(): ?int
    {
        return $this->getAuthorId();
    }

    #[Override]
    public function hasRevisions(): bool
    {
        if ($section = $this->getSection()) {
            return $section->enableVersioning;
        }

        $field = $this->getField();

        return $field instanceof Matrix && $field->enableVersioning;
    }

    protected function cpEditUrl(): string
    {
        if (! $section = $this->getSection()) {
            // use the generic element editor URL
            return ElementHelper::elementEditorUrl($this, false);
        }

        $path = sprintf('%s/%s', $section->getCpIndexUri(), $this->getCanonicalId());

        // Ignore homepage/temp slugs
        if ($this->slug && ! str_starts_with($this->slug, '__')) {
            $path .= sprintf('-%s', str_replace('/', '-', $this->slug));
        }

        return $path;
    }

    public function getPostEditUrl(): string
    {
        $page = $this->getSection()?->getPage();

        return Url::cpUrl(sprintf('content/%s', $page ? ElementSourcesService::pageSlug($page) : 'entries'));
    }

    protected function cpRevisionsUrl(): string
    {
        if (! $this->sectionId) {
            return ElementHelper::elementRevisionsUrl($this);
        }

        return sprintf('%s/revisions', $this->cpEditUrl());
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Override]
    protected function extraActionMenuDescriptors(
        ElementActionContext $context = ElementActionContext::Editor,
    ): array {
        if (! currentUser()?->isAdmin() || ! Cms::config()->allowAdminChanges) {
            return [];
        }

        $items = [
            [
                'label' => t('Entry type settings'),
                'icon' => 'gear',
                'behavior' => [
                    'type' => 'slideout',
                    'url' => Url::cpUrl("settings/entry-types/$this->typeId"),
                    // A non-nested entry can have its type switched in the sidebar,
                    // so the slideout follows the field rather than the saved value.
                    'entryTypeFromField' => ! isset($this->fieldId),
                ],
            ],
        ];

        if (! empty($this->sectionId)) {
            $items[] = [
                'label' => t('Section settings'),
                'icon' => 'gear',
                'behavior' => [
                    'type' => 'slideout',
                    'url' => Url::cpUrl("settings/sections/$this->sectionId"),
                ],
            ];
        }

        if (! empty($this->fieldId)) {
            $items[] = [
                'label' => t('Field settings'),
                'icon' => 'gear',
                'behavior' => [
                    'type' => 'slideout',
                    'url' => Url::cpUrl("settings/fields/edit/$this->fieldId"),
                ],
            ];
        }

        return $items;
    }

    /** @return array<int, array<string, scalar|null>> */
    #[Override]
    protected function safeActionMenuItems(): array
    {
        $actions = parent::safeActionMenuItems();

        if (
            app(ElementRequest::class)->element === $this &&
            currentUser()?->isAdmin() &&
            Cms::config()->allowAdminChanges
        ) {
            $actions[] = [
                'icon' => 'gear',
                'label' => t('Entry type settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:edit-entry-type',
                    'detail' => ['entryTypeId' => $this->typeId],
                ],
            ];

            if (! empty($this->sectionId)) {
                $actions[] = [
                    'icon' => 'gear',
                    'label' => t('Section settings'),
                    'action' => [
                        'type' => 'event',
                        'name' => 'craft:open-slideout',
                        'detail' => ['url' => Url::cpUrl("settings/sections/$this->sectionId")],
                    ],
                ];
            }

            if (! empty($this->fieldId)) {
                $actions[] = [
                    'icon' => 'gear',
                    'label' => t('Field settings'),
                    'action' => [
                        'type' => 'event',
                        'name' => 'craft:edit-field',
                        'detail' => ['fieldId' => $this->fieldId],
                    ],
                ];
            }
        }

        return $actions;
    }

    #[Override]
    public function getGqlTypeName(): string
    {
        return self::gqlTypeName($this->getType());
    }

    /**
     * @param  User[]  $elements
     */
    #[Override]
    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        match ($plan->handle) {
            'author', 'authors' => $this->setAuthors($elements),
            default => $this->traitSetEagerLoadedElements($handle, $elements, $plan),
        };
    }

    // Indexes, etc.
    // -------------------------------------------------------------------------

    #[Override]
    protected function attributeHtml(string $attribute): string
    {
        switch ($attribute) {
            case 'authors':
                return app(PreviewHtml::class)->elementPreviewHtml($this->getAuthors());
            case 'section':
                $section = $this->getSection();
                if (! $section) {
                    return '';
                }

                return app(ElementHtml::class)->chipHtml($section, [
                    'appearance' => Appearance::Plain->value,
                    'showThumb' => false,
                ]);
            case 'type':
                try {
                    return app(ElementHtml::class)->chipHtml($this->getType(), [
                        'appearance' => Appearance::Plain->value,
                        'showThumb' => $this->viewMode !== 'cards',
                    ]);
                } catch (RuntimeException) {
                    return t('Unknown');
                }
            case 'link':
                // Only live entries get routed
                $entry = $this->isProvisionalDraft ? $this->getCanonical() : $this;
                if ($entry->getStatus() !== self::STATUS_LIVE) {
                    return '';
                }

                return parent::attributeHtml($attribute);
            default:
                return parent::attributeHtml($attribute);
        }
    }

    #[Override]
    protected function inlineAttributeInputUi(string $attribute): ?Ui
    {
        if ($attribute === 'authors') {
            $section = $this->getSection();
            if ($section === null) {
                return null;
            }

            $status = $this->getAttributeStatus('authorIds');

            return Ui::make([
                Field::make(t('{max, plural, =1{Author} other {Authors}}', [
                    'max' => $section->maxAuthors ?? PHP_INT_MAX,
                ]), ElementSelect::make('authorIds')
                    ->elementType(User::class)
                    ->criteria(['can' => "viewEntries:$section->uid"])
                    ->selectionLabel(t('Choose'))
                    ->limit($section->maxAuthors)
                    ->value($this->getAuthorIds())
                    ->mode($this->canChangeAuthor() ? ControlMode::Editable : ControlMode::Disabled))
                    ->status($status[0]->value ?? null, $status[1] ?? null),
            ]);
        }

        $control = match ($attribute) {
            'postDate', 'expiryDate' => DateTime::make($attribute)
                ->showTime()
                ->minuteIncrement(1)
                ->value(self::dateTimeControlValue($this->{$attribute} === null
                    ? null
                    : Date::instance($this->{$attribute})->setTimezone(Cms::timezone()))),
            'slug' => Slug::make('slug')->value($this->slug),
            default => null,
        };

        return $control === null
            ? parent::inlineAttributeInputUi($attribute)
            : Ui::make([Field::make(control: $control)]);
    }

    /** @return array<string, array<string, scalar>> */
    #[Override]
    protected function htmlAttributes(string $context): array
    {
        return $this->entryHtmlAttributes();
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function indexHtmlAttributes(string $context, bool $movable): array
    {
        return $this->resolveHtmlAttributes($context, $this->entryHtmlAttributes($movable));
    }

    /** @return array<string, array<string, scalar>> */
    private function entryHtmlAttributes(?bool $movable = null): array
    {
        return [
            'data' => [
                'entry-type-id' => $this->getType()->id,
                'movable' => $movable ?? $this->canMove(),
            ],
        ];
    }

    /**
     * Returns whether the given user is authorized to move this entry to a different section.
     */
    public function canMove(?CraftUser $user = null): bool
    {
        $user ??= currentUserElement();

        if (! $user) {
            return false;
        }

        return $user->can('move', $this);
    }

    /**
     * The entry's editor sidebar fields, for both the Inertia editor and the
     * HTML editor. Dispatches {@see EntryMetaFieldsResolving} so listeners can
     * change them.
     *
     * @return list<Node>
     */
    #[Override]
    protected function metaFieldsNodes(bool $static): array
    {
        $fields = [];
        $section = $this->getSection();
        $user = currentUserElement();

        $entryTypes = $this->getAvailableEntryTypes();
        if (collect($entryTypes)->doesntContain(fn (EntryType $entryType): bool => $entryType->id === $this->typeId)) {
            $entryTypes[] = $this->getType();
        }

        if (count($entryTypes) > 1 || ! $this->isEntryTypeAllowed($entryTypes)) {
            $fields['type'] = Field::make(t('Entry Type'))
                ->control(
                    Choice::make('typeId')
                        ->options(array_map(fn (EntryType $entryType): array => [
                            'label' => t($entryType->name, category: 'site'),
                            'value' => $entryType->id,
                        ], $entryTypes))
                        ->value($this->getType()->id)
                        ->mode($static ? ControlMode::Disabled : ControlMode::Editable),
                );
        }

        if ($this->getType()->showSlugField) {
            $slug = Slug::make('slug')
                ->value(! ElementHelper::isTempSlug($this->slug) ? $this->slug : null)
                ->mode($static ? ControlMode::Disabled : ControlMode::Editable);

            if (! $static && $this->getType()->hasTitleField) {
                $slug
                    ->source('title')
                    ->autoGenerate(
                        $this->slug === null
                        || ElementHelper::isTempSlug($this->slug)
                        // A new entry's autosave stores the generated slug, which mustn't stop generation.
                        || ($this->getIsUnpublishedDraft() && $this->slugMatchesTitle()),
                    );
            }

            $fields['slug'] = Field::make(t('Slug'))
                ->icon('link')
                ->control($slug);
        }

        if ($section?->type === SectionType::Structure && $section->maxLevels !== 1) {
            $fields['parent'] = Field::make(t('Parent'))
                ->icon('sitemap')
                ->control(
                    ElementSelect::make('parentId')
                        ->elementType(self::class)
                        ->sources(["section:$section->uid"])
                        ->criteria($this->_parentOptionCriteria($section))
                        ->selectionLabel(t('Choose'))
                        ->showSiteMenu()
                        ->limit(1)
                        ->value(array_filter([$this->parentIdForUi()]))
                        ->mode($static ? ControlMode::Disabled : ControlMode::Editable),
                );
        }

        if ($section && $section->type !== SectionType::Single) {
            if ($section->maxAuthors !== 0 && Edition::get() !== Edition::Solo) {
                $fields['authors'] = Field::make(t('{max, plural, =1{Author} other {Authors}}', [
                    'max' => $section->maxAuthors ?? PHP_INT_MAX,
                ]))
                    ->icon('user')
                    ->control(
                        ElementSelect::make('authorIds')
                            ->elementType(User::class)
                            ->criteria(['can' => "viewEntries:$section->uid"])
                            ->selectionLabel(t('Choose'))
                            ->limit($section->maxAuthors)
                            ->value($this->getAuthorIds())
                            ->mode($static || ! $this->canChangeAuthor($user)
                                ? ControlMode::Disabled
                                : ControlMode::Editable),
                    );
            }
        }

        // Only registered while delta tracking is active, which getSidebarHtml() turns on for the HTML editor.
        DeltaRegistry::registerName('postDate');
        DeltaRegistry::registerName('expiryDate');

        if ($this->getType()->showPostDateField) {
            $fields['postDate'] = Field::make(t('Post Date'))
                ->icon('calendar')
                ->control(
                    DateTime::make('postDate')
                        ->showTime()
                        ->fullWidth()
                        // Stored times aren't constrained to a picker step, and
                        // the screen submits natively — a coarser increment
                        // would make any off-step value fail validation and
                        // silently block saving.
                        ->minuteIncrement(1)
                        ->value(self::dateTimeControlValue($this->postDate))
                        ->mode($static ? ControlMode::Disabled : ControlMode::Editable),
                );
        }

        if ($this->getType()->showExpiryDateField) {
            $fields['expiryDate'] = Field::make(t('Expiry Date'))
                ->icon('calendar-xmark')
                ->control(
                    DateTime::make('expiryDate')
                        ->showTime()
                        ->fullWidth()
                        // Stored times aren't constrained to a picker step, and
                        // the screen submits natively — a coarser increment
                        // would make any off-step value fail validation and
                        // silently block saving.
                        ->minuteIncrement(1)
                        ->value(self::dateTimeControlValue($this->expiryDate))
                        ->mode($static ? ControlMode::Disabled : ControlMode::Editable),
                );
        }

        event($event = new EntryMetaFieldsResolving($this, $static, $fields));

        return array_values(array_filter($event->fields, fn (mixed $field): bool => $field instanceof Node));
    }

    /**
     * The {@see DateTime} Control's value shape — an empty date still needs the
     * date/time/timezone keys so the control renders.
     *
     * @return array{date: string, time: string, timezone: string}
     */
    private static function dateTimeControlValue(?DateTimeInterface $value): array
    {
        return [
            'date' => $value?->format('Y-m-d') ?? '',
            'time' => $value?->format('H:i') ?? '',
            'timezone' => $value?->getTimezone()->getName() ?? Cms::timezone(),
        ];
    }

    /**
     * Returns whether the entry's slug is the one the Slug field generates from its title.
     *
     * Mirrors `generateSlug()` in `resources/js/modules/input-generators/slug-generator.ts`, which
     * differs from {@see ElementHelper::generateSlug()}: it lowercases without language rules, only
     * strips complete HTML tags, and drops characters outside the Basic Multilingual Plane.
     */
    private function slugMatchesTitle(): bool
    {
        $config = Cms::config()->slugs;
        $title = (string) preg_replace(['/<(.*?)>/u', '/[\'"‘’“”ʻ\[\](){}:]/u'], '', (string) $this->title);

        if ($config->limitAutoToAscii) {
            $title = strtr(
                (string) Normalizer::normalize($title, Normalizer::FORM_C),
                Str::asciiCharMap(true, $this->getSite()->getLanguage()),
            );
        }

        if (! $config->allowUppercase) {
            $title = mb_strtolower($title);
        }

        preg_match_all('/(?:(?![\x{10000}-\x{10FFFF}])[\p{L}\p{N}\p{M}])+/u', $title, $words);
        $generatedSlug = implode($config->wordSeparator, $words[0]);

        if ($this->slug === $generatedSlug) {
            return true;
        }

        // Saving may have shortened the generated slug or appended a number to make the URI unique.
        $unsuffixedSlug = preg_replace(sprintf('/%s\d+$/', preg_quote($config->wordSeparator, '/')), '', (string) $this->slug);

        if (! str_starts_with($generatedSlug, (string) $unsuffixedSlug)) {
            return false;
        }

        $entry = clone $this;
        $entry->slug = $generatedSlug;

        try {
            ElementHelper::setUniqueUri($entry);
        } catch (OperationAbortedException) {
            return false;
        }

        return $entry->slug === $this->slug;
    }

    /**
     * The entry's current parent id, resolved the same way the legacy Parent
     * meta field resolves it.
     */
    private function parentIdForUi(): ?int
    {
        if ($parentId = $this->getParentId()) {
            return $parentId;
        }

        /** @var self|null $parent */
        $parent = self::find()
            ->site('*')
            ->preferSites([$this->siteId])
            ->unique()
            ->drafts(null)
            ->draftOf(false)
            ->status(null)
            ->ancestorOf($this->lft ? $this : ($this->getIsCanonical() ? $this->id : $this->getCanonical(true)))
            ->ancestorDist(1)
            ->one();

        return $parent?->id;
    }

    /**
     * @deprecated in 6.0.0. The editor sidebar is built from {@see metaFieldsNodes()}, including the HTML editor's.
     */
    #[Override]
    #[Deprecated(message: 'in 6.0.0. [[metaFieldsNodes()]] should be used instead.')]
    public function metaFieldsHtml(bool $static): string
    {
        $fields = [];
        $section = $this->getSection();
        $user = currentUserElement();

        $this->_applyActionBtnEntryTypeCompatibility();

        // Type
        $fields['type'] = (function () use ($static): ?string {
            $entryTypes = $this->getAvailableEntryTypes();
            if (collect($entryTypes)->doesntContain(fn (EntryType $entryType): bool => $entryType->id === $this->typeId)) {
                $entryTypes[] = $this->getType();
            }
            if (count($entryTypes) <= 1 && $this->isEntryTypeAllowed($entryTypes)) {
                return null;
            }

            return FormFields::customSelectFieldHtml([
                'fieldClass' => 'entry-type-select',
                'status' => $this->getAttributeStatus('typeId'),
                'label' => t('Entry Type'),
                'id' => 'entryType',
                'name' => 'typeId',
                'value' => $this->getType()->id,
                'options' => array_map(fn (EntryType $et): array => [
                    'icon' => $et->icon,
                    'iconColor' => $et->color,
                    'label' => t($et->name, category: 'site'),
                    'value' => $et->id,
                ], $entryTypes),
                'disabled' => $static,
                'attribute' => 'typeId',
                'errors' => $this->errors()->get('typeId'),
            ]);
        })();

        // Slug
        if ($this->getType()->showSlugField) {
            $fields['slug'] = $this->slugFieldHtml($static);
        }

        // Parent
        if ($section?->type === SectionType::Structure && $section->maxLevels !== 1) {
            $fields['parent'] = (function () use ($static, $section): string {
                $parentQuery = self::find()
                    ->site('*')
                    ->preferSites([$this->siteId])
                    ->unique()
                    ->drafts(null)
                    ->draftOf(false)
                    ->status(null);

                if ($parentId = $this->getParentId()) {
                    $parentQuery->id($parentId);
                } else {
                    // If the entry already has structure data, use it. Otherwise, use its canonical entry
                    $parentQuery
                        ->ancestorOf($this->lft ? $this : ($this->getIsCanonical() ? $this->id : $this->getCanonical(true)))
                        ->ancestorDist(1);
                }

                /** @var self|null $parent */
                $parent = $parentQuery->one();

                return FormFields::elementSelectFieldHtml([
                    'label' => t('Parent'),
                    'id' => 'parentId',
                    'name' => 'parentId',
                    'elementType' => self::class,
                    'selectionLabel' => t('Choose'),
                    'sources' => ["section:$section->uid"],
                    'criteria' => $this->_parentOptionCriteria($section),
                    'showSiteMenu' => true,
                    'limit' => 1,
                    'elements' => $parent ? [$parent] : [],
                    'disabled' => $static,
                    'describedBy' => 'parentId-label',
                    'errors' => $this->errors()->get('parentId'),
                ]);
            })();
        }

        if ($section && $section->type !== SectionType::Single) {
            // Author
            if (
                $section->maxAuthors !== 0 &&
                Edition::get() !== Edition::Solo
            ) {
                $fields['authors'] = (function () use ($static, $section, $user): string {
                    $authors = $this->getAuthors();

                    return FormFields::elementSelectFieldHtml([
                        'status' => $this->getAttributeStatus('authorIds'),
                        'label' => t('{max, plural, =1{Author} other {Authors}}', [
                            'max' => $section->maxAuthors ?? PHP_INT_MAX,
                        ]),
                        'id' => 'authorIds',
                        'name' => 'authorIds',
                        'elementType' => User::class,
                        'selectionLabel' => t('Choose'),
                        'criteria' => [
                            'can' => "viewEntries:$section->uid",
                        ],
                        'single' => false,
                        'elements' => $authors ?: null,
                        'disabled' => $static || ! $this->canChangeAuthor($user),
                        'errors' => $this->errors()->get('authorIds'),
                        'limit' => $section->maxAuthors,
                    ]);
                })();
            }
        }

        DeltaRegistry::withActive(true, function (): void {
            DeltaRegistry::registerName('postDate');
            DeltaRegistry::registerName('expiryDate');
        });

        // Post Date
        if ($this->getType()->showPostDateField) {
            $fields['postDate'] = FormFields::dateTimeFieldHtml([
                'status' => $this->getAttributeStatus('postDate'),
                'label' => t('Post Date'),
                'id' => 'postDate',
                'name' => 'postDate',
                'value' => $this->postDate,
                'width' => 'full',
                'errors' => $this->errors()->get('postDate'),
                'disabled' => $static,
            ]);
        }

        // Expiry Date
        if ($this->getType()->showExpiryDateField) {
            $fields['expiryDate'] = FormFields::dateTimeFieldHtml([
                'status' => $this->getAttributeStatus('expiryDate'),
                'label' => t('Expiry Date'),
                'id' => 'expiryDate',
                'name' => 'expiryDate',
                'value' => $this->expiryDate,
                'width' => 'full',
                'errors' => $this->errors()->get('expiryDate'),
                'disabled' => $static,
            ]);
        }

        $fields[] = parent::metaFieldsHtml($static);

        event($event = new EntryMetaFieldsResolving($this, $static, $fields));

        return implode("\n", $event->fields);
    }

    /**
     * Checks if the "Apply Draft" and "Revert to a revision" buttons should be disabled and if so
     * applies the tooltip message.
     */
    private function _applyActionBtnEntryTypeCompatibility(): void
    {
        $draftMessage = t('This draft’s entry type is no longer available. You can still view it, but not apply it.');
        $revisionMessage = t('This revision’s entry type is no longer available. You can still view it, but not revert to it.');

        if (! $this->isEntryTypeCompatible()) {
            $js = <<<JS
(() => {
  const applyDraftBtn = document.querySelector('#action-buttons .tooltip-draft-btn');
  if (applyDraftBtn) {
    applyDraftBtn.classList.add('disabled');
    applyDraftBtn.outerHTML = `<craft-tooltip aria-label="$draftMessage">` +
      applyDraftBtn.outerHTML +
      `</craft-tooltip>`;
  }

  const revertRevisionBtn = document.querySelector('#action-buttons .revision-draft-btn');
  if (revertRevisionBtn) {
    revertRevisionBtn.classList.add('disabled');
    revertRevisionBtn.outerHTML = `<craft-tooltip aria-label="$revisionMessage">` +
      revertRevisionBtn.outerHTML +
      `</craft-tooltip>`;
  }
})();
JS;
            HtmlStack::js($js);
        }
    }

    /**
     * Returns whether the current user has permission to change this entry’s author.
     */
    private function canChangeAuthor(?CraftUser $user = null): bool
    {
        if (! $user && ! $user = currentUserElement()) {
            return false;
        }

        return $user->can('changeAuthor', $this);
    }

    #[Override]
    public function showStatusField(): bool
    {
        try {
            $showStatusField = $this->getType()->showStatusField;
        } catch (RuntimeException) {
            $showStatusField = true;
        }

        return $showStatusField;
    }

    /** @return array<string, array<array-key, int|string>|bool|int|string|null> */
    private function _parentOptionCriteria(Section $section): array
    {
        $parentOptionCriteria = [
            'sectionId' => $section->id,
            'status' => null,
            'drafts' => null,
            'draftOf' => false,
        ];

        // Prevent the current entry, or any of its descendants, from being selected as a parent
        if ($this->id) {
            $excludeIds = self::find()
                ->descendantOf($this)
                ->drafts(null)
                ->draftOf(false)
                ->status(null)
                ->ids();
            $excludeIds[] = $this->getCanonicalId();
            $parentOptionCriteria['id'] = array_merge(['not'], $excludeIds);
        }

        if ($section->maxLevels) {
            if ($this->id) {
                // Figure out how deep the ancestors go
                $maxDepth = self::find()
                    ->descendantOf($this)
                    ->status(null)
                    ->leaves()
                    ->limit(1)
                    ->pluck('level')
                    ->first();
                $depth = 1 + ($maxDepth ?: $this->level) - $this->level;
            } else {
                $depth = 1;
            }

            $parentOptionCriteria['level'] = sprintf('<=%s', $section->maxLevels - $depth);
        }

        event($event = new EntryParentSelectionCriteriaResolving($this, $parentOptionCriteria));

        return $event->criteria;
    }

    /**
     * Updates the entry’s title, if its entry type has a dynamic title format.
     */
    public function updateTitle(): void
    {
        $entryType = $this->getType();

        // Leave the title alone if the layout has a Title field, and it's already set to something
        if ($entryType->hasTitleField && trim($this->title ?? '') !== '') {
            return;
        }

        if (! $entryType->titleFormat) {
            $this->title = null;

            return;
        }

        // Make sure that the locale has been loaded in case the title format has any Date/Time fields
        // Set Craft to the entry’s site’s language, in case the title format has any static translations
        $site = $this->getSite();
        $title = I18N::withLocale(
            $site->getLanguage(),
            $site->getLanguage(),
            fn (): string => renderObjectTemplate(
                $entryType->titleFormat,
                $this,
                ElementHelper::objectTemplateDateVariables($this, $entryType->titleFormat),
            ),
        );
        if ($title !== '') {
            $this->title = $title;
        }
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if ($section = $this->getSection()) {
            // Set the structure ID for Element::attributes() and afterSave()
            if ($section->type === SectionType::Structure) {
                $this->structureId = $section->structureId;

                // Has the entry been assigned to a new parent?
                if (! $this->duplicateOf && $this->hasNewParent()) {
                    if ($parentId = $this->getParentId()) {
                        $parentEntry = Entries::getEntryById($parentId, '*', [
                            'preferSites' => [$this->siteId],
                            'drafts' => null,
                            'draftOf' => false,
                        ]);

                        if (! $parentEntry) {
                            throw new RuntimeException("Invalid parent ID: $parentId");
                        }
                    } else {
                        $parentEntry = null;
                    }

                    $this->setParent($parentEntry);
                }
            }

            // Section type-specific stuff
            if ($section->type === SectionType::Single) {
                $this->setAuthorId(null);
            }
        }

        $this->maybeSetDefaultAttributes();

        $this->updateTitle();

        return parent::beforeSave($isNew);
    }

    #[Override]
    public function afterAssignedId(): void
    {
        if (ElementHelper::isDraftOrRevision($this)) {
            return;
        }

        $this->updateTitle();
    }

    /**
     * Set the default values for attributes if certain conditions are met.
     */
    private function maybeSetDefaultAttributes(): void
    {
        // if we're resaving, we shouldn't be setting the defaults
        if ($this->resaving || $this->getIsRevision()) {
            return;
        }

        $section = $this->getSection();
        if ($section?->type !== SectionType::Single
            && $section?->minAuthors === 1
            && empty($this->getAuthors())
            // authors are only required in the live scenario (see EntryRules)
            && ! ($this->_authorsErasedByImport && ! $this->ruleset->inScenarios(ElementRules::SCENARIO_LIVE))
            && $user = currentUserElement()
        ) {
            $this->setAuthor($user);
        }

        if (
            ! $this->postDate &&
            $this->enabled &&
            (
                $this->ruleset->inScenarios(ElementRules::SCENARIO_LIVE, ElementRules::SCENARIO_DEFAULT) ||
                isset($this->fieldId)
            )
        ) {
            // Default the post date to the current date/time, without the seconds
            $now = now();
            $this->postDate = $now->setTimestamp($now->getTimestamp() - ($now->getTimestamp() % 60));
            // ...unless an expiry date is set in the past
            if ($this->expiryDate && $this->postDate >= $this->expiryDate) {
                $this->postDate = Date::instance($this->expiryDate)->subDay();
            }
        }
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        $this->storedStatusWrite = null;

        if (! $this->propagating) {
            $section = $this->getSection();

            $replacedStatus = null;

            // Lock the entry’s row so a scheduled status update can’t change it until this save commits
            if (! $isNew) {
                $model = EntryModel::query()->lock(self::rowLock())->findOrFail($this->id);
                $replacedStatus = $model->status;
            } else {
                $model = new EntryModel;
                $model->id = (int) $this->id;
            }

            $model->sectionId = $this->sectionId;
            $model->fieldId = $this->fieldId;
            $model->primaryOwnerId = $this->getPrimaryOwnerId();
            $model->typeId = $this->getType()->id;
            $model->postDate = Query::prepareDateForDb($this->postDate);
            $model->expiryDate = Query::prepareDateForDb($this->expiryDate);

            $status = $this->_status();
            $model->status = $status;
            $this->storedStatusWrite = ['replaced' => $replacedStatus, 'written' => $status];
            // only update $this->status if it's already set, indicating that staticStatuses is enabled
            if (isset($this->status)) {
                $this->status = $status;
            }

            // Capture the entry attributes that changed. Every column of a new record is dirty, so none of them count.
            $dirtyAttributes = $isNew ? [] : array_keys(Arr::only($model->getDirty(), ['typeId', 'postDate', 'expiryDate']));
            $savedTypeId = $model->getOriginal('typeId');
            $model->save();

            if ($this->_carryOverFieldValues && in_array('typeId', $dirtyAttributes)) {
                $this->moveCarriedOverContentInOtherSites((int) $savedTypeId);
            }

            // save authors
            if (isset($this->sectionId) && isset($this->_authorIds)) {
                // save & add to dirty attributes
                $this->_saveAuthors();

                if (! $isNew && isset($this->_oldAuthorIds) && $this->_authorIds !== $this->_oldAuthorIds) {
                    $dirtyAttributes[] = 'authorIds';
                }

                // The saved authors are now the old ones, so a later save shouldn't report them as changed
                $this->_oldAuthorIds = $this->_authorIds;
            }

            $this->setDirtyAttributes($dirtyAttributes);

            $this->saveOwnership($isNew, Table::ENTRIES);

            if (
                (! $this->duplicateOf || $this->updatingFromDerivative || $this->placeInStructure) &&
                isset($this->sectionId) &&
                $section->type === SectionType::Structure
            ) {
                // Has the parent changed?
                if ($this->placeInStructure || $this->hasNewParent()) {
                    $this->_placeInStructure($isNew, $section);
                }

                // Update the entry’s descendants, who may be using this entry’s URI in their own URIs
                if (! $isNew && $this->getIsCanonical()) {
                    Elements::updateDescendantSlugsAndUris($this, true, true);
                }
            }
        }

        parent::afterSave($isNew);
    }

    private function _saveAuthors(): void
    {
        $this->_oldAuthorIds ??= DB::table(Table::ENTRIES_AUTHORS)
            ->where('entryId', $this->duplicateOf->id ?? $this->id)
            ->orderBy('sortOrder')
            ->pluck('authorId')
            ->map(fn ($id): int => (int) $id)
            ->all();

        // Only issue the delete if there’s something to delete: an unconditional delete for a brand-new
        // entry ID can take a gap lock on the primary index and deadlock against other transactions
        // inserting authors for their own new entries.
        $authorsQuery = DB::table(Table::ENTRIES_AUTHORS)->where('entryId', $this->id);
        if ($authorsQuery->exists()) {
            $authorsQuery->delete();
        }

        if (! empty($this->_authorIds)) {
            $data = [];
            foreach ($this->getAuthorIds() as $sortOrder => $authorId) {
                $data[] = [
                    'entryId' => $this->id,
                    'authorId' => $authorId,
                    'sortOrder' => $sortOrder + 1,
                ];
            }

            DB::table(Table::ENTRIES_AUTHORS)
                ->insert($data);
        }
    }

    private function _placeInStructure(bool $isNew, Section $section): void
    {
        $parentId = $this->getParentId();

        // If this is a provisional draft and its new parent matches the canonical entry’s, just drop it from the structure
        if ($this->isProvisionalDraft) {
            $canonicalParentId = self::find()
                ->ancestorOf($this->getCanonicalId())
                ->ancestorDist(1)
                ->status(null)
                ->site('*')
                ->unique()
                ->limit(1)
                ->pluck('elements.id')
                ->first();

            if ($parentId === $canonicalParentId) {
                Structures::remove($this->structureId, $this);

                return;
            }
        }

        $mode = $isNew ? Mode::Insert : Mode::Auto;

        if (! $parentId) {
            $section->defaultPlacement === DefaultPlacement::Beginning
                ? Structures::prependToRoot($this->structureId, $this, $mode)
                : Structures::appendToRoot($this->structureId, $this, $mode);
        } else {
            $section->defaultPlacement === DefaultPlacement::Beginning
                ? Structures::prepend($this->structureId, $this, $this->getParent(), $mode)
                : Structures::append($this->structureId, $this, $this->getParent(), $mode);
        }
    }

    #[Override]
    public function beforeDelete(): bool
    {
        if (! parent::beforeDelete()) {
            return false;
        }

        $data = [
            'deletedWithEntryType' => $this->deletedWithEntryType,
            'deletedWithSection' => $this->deletedWithSection,
            'parentId' => null,
        ];

        if ($this->structureId) {
            // Deleting other entries in the same batch may have shifted this one's position since it was loaded
            $node = StructureElementModel::query()
                ->where('structureId', $this->structureId)
                ->where('elementId', $this->id)
                ->first();

            if ($node) {
                $this->lft = $node->lft;
                $this->rgt = $node->rgt;
                $this->level = $node->level;
            }

            // Remember the parent ID, in case the entry needs to be restored later
            $parentId = $this->ancestors()
                ->ancestorDist(1)
                ->status(null)
                ->limit(1)
                ->pluck('elements.id')
                ->first();
            if ($parentId) {
                $data['parentId'] = $parentId;
            }
        }

        DB::table(Table::ENTRIES)
            ->where('id', $this->id)
            ->update($data);

        return true;
    }

    #[Override]
    public function afterRestore(): void
    {
        $this->deletedWithEntryType = false;
        $this->deletedWithSection = false;

        DB::table(Table::ENTRIES)
            ->where('id', $this->id)
            ->update([
                'deletedWithEntryType' => null,
                'deletedWithSection' => null,
                'dateUpdated' => Query::prepareDateForDb(now()),
            ]);

        $section = $this->getSection();

        // Entries deleted along with their section keep their structure nodes
        $hasNode = $section?->type === SectionType::Structure && StructureElementModel::query()
            ->where('structureId', $section->structureId)
            ->where('elementId', $this->id)
            ->exists();

        if ($section?->type === SectionType::Structure && ! $hasNode) {
            // Add the entry back into its structure
            /** @var self|null $parent */
            $parent = self::find()
                ->structureId($section->structureId)
                ->join(Table::ENTRIES.' as j', 'j.parentId', '=', 'elements.id')
                ->where('j.id', $this->id)
                ->first();

            $parent
                ? Structures::append($section->structureId, $this, $parent)
                : Structures::appendToRoot($section->structureId, $this);
        }

        parent::afterRestore();
    }

    #[Override]
    public function afterMoveInStructure(int $structureId): void
    {
        // Was the entry moved within its section's structure?
        $section = $this->getSection();

        if ($section->type === SectionType::Structure && $section->structureId === $structureId) {
            Elements::updateElementSlugAndUri(
                element: $this,
                updateOtherSites: true,
                updateDescendants: true,
                queue: true,
            );

            // If this is the canonical entry, update its drafts
            if ($this->getIsCanonical()) {
                /** @var self[] $drafts */
                $drafts = self::find()
                    ->draftOf($this)
                    ->status(null)
                    ->site('*')
                    ->unique()
                    ->all();
                $lastElement = $this;

                foreach ($drafts as $draft) {
                    Structures::moveAfter($section->structureId, $draft, $lastElement);
                    $lastElement = $draft;
                }
            }
        }

        parent::afterMoveInStructure($structureId);
    }

    /**
     * Returns whether the entry’s type is allowed in its section.
     */
    public function isEntryTypeCompatible(): bool
    {
        $section = $this->getSection();

        // if entry doesn't belong to a section (is nested) just allow it
        if (! $section) {
            return true;
        }

        $sectionEntryTypes = collect($section->getEntryTypes())
            ->map(fn (EntryType $et): ?int => $et->id)
            ->all();

        return in_array($this->getType()->id, $sectionEntryTypes);
    }

    /**
     * Check if current typeId is in the array of passed in entry types.
     * If no entry types are passed, check get all the available ones.
     */
    /** @param EntryType[]|null $entryTypes */
    public function isEntryTypeAllowed(?array $entryTypes = null): bool
    {
        $entryTypes ??= $this->getAvailableEntryTypes();

        return in_array($this->typeId, array_map(fn ($entryType) => $entryType->id, $entryTypes));
    }

    private function handleChangedTypeId(): void
    {
        if (! $oldLayout = EntryTypes::getEntryTypeById($this->_oldTypeId)?->getFieldLayout()) {
            return;
        }

        $newFields = $this->getType()->getFieldLayout()->getCustomFields();
        $oldFields = Arr::keyBy($oldLayout->getCustomFields(), fn (FieldInterface $field): ?string => $field->handle);
        $carriedOverFields = [];
        $this->_carryOverFieldValues = true;

        foreach ($newFields as $newField) {
            if (isset($oldFields[$newField->handle])) {
                $oldField = $oldFields[$newField->handle];
                if (! $this->canCarryOverFieldValue($oldField, $newField)) {
                    $this->setFieldValue($newField->handle, null);
                } elseif ($newField->layoutElement->uid !== $oldField->layoutElement->uid) {
                    $carriedOverFields[] = $newField->handle;
                }
            }
        }

        // Content is keyed by layout element UID, so carried-over values need to be saved under their new UIDs
        // (https://github.com/craftcms/cms/issues/19737)
        if ($carriedOverFields !== []) {
            $this->setDirtyFields($carriedOverFields);
        }
    }

    private function canCarryOverFieldValue(FieldInterface $oldField, FieldInterface $newField): bool
    {
        if (! app(Fields::class)->areFieldTypesCompatible($newField::class, $oldField::class)) {
            return false;
        }

        return $newField->id === $oldField->id || (
            ! $newField instanceof ElementContainerFieldInterface &&
            ! $oldField instanceof ElementContainerFieldInterface
        );
    }

    /**
     * Moves the carried-over field values in the entry’s other sites under their new layout element UIDs, so they’re
     * still there when the entry is propagated to those sites. (https://github.com/craftcms/cms/issues/21985)
     *
     * The values are moved from the entry type that was saved, which isn’t the type the entry was loaded with if it
     * was saved with another type since then.
     */
    private function moveCarriedOverContentInOtherSites(int $savedTypeId): void
    {
        if (! $oldLayout = EntryTypes::getEntryTypeById($savedTypeId)?->getFieldLayout()) {
            return;
        }

        $oldFields = Arr::keyBy($oldLayout->getCustomFields(), fn (FieldInterface $field): ?string => $field->handle);
        $uids = [];

        foreach ($this->getType()->getFieldLayout()->getCustomFields() as $newField) {
            $oldField = $oldFields[$newField->handle] ?? null;
            if (
                $oldField &&
                $oldField->layoutElement->uid !== $newField->layoutElement->uid &&
                $this->canCarryOverFieldValue($oldField, $newField)
            ) {
                $uids[$oldField->layoutElement->uid] = $newField->layoutElement->uid;
            }
        }

        if ($uids === []) {
            return;
        }

        $rows = DB::table(Table::ELEMENTS_SITES)
            ->select(['id', 'content'])
            ->where('elementId', $this->id)
            ->where('siteId', '!=', $this->siteId)
            ->whereNotNull('content')
            ->get();

        foreach ($rows as $row) {
            $content = is_string($row->content) ? Json::decode($row->content) : $row->content;
            $updated = false;

            foreach ($uids as $oldUid => $newUid) {
                if (isset($content[$oldUid]) && ! isset($content[$newUid])) {
                    $content[$newUid] = $content[$oldUid];
                    $updated = true;
                }
            }

            if ($updated) {
                DB::table(Table::ELEMENTS_SITES)
                    ->where('id', $row->id)
                    ->update(['content' => $content]);
            }
        }
    }

    #[Override]
    protected function partialTemplatePathCandidates(): array
    {
        $templates = parent::partialTemplatePathCandidates();

        $entryType = $this->getType();

        if (isset($entryType->original) && $entryType->original->handle !== $entryType->handle) {
            $templates[] = [
                'template' => sprintf(
                    '%s/%s/%s',
                    Cms::config()->templates->partialsPath,
                    self::refHandle(),
                    $entryType->original->handle,
                ),
                'priority' => 1,
            ];
        }

        return $templates;
    }
}
