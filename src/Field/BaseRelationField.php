<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Enums\ChipThumbSize;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\PreviewHtml;
use CraftCms\Cms\Database\ElementRelationParamFilter;
use CraftCms\Cms\Database\Expressions\FixedOrderExpression;
use CraftCms\Cms\Database\Expressions\JsonContains;
use CraftCms\Cms\Database\Expressions\OrderByPlaceholderExpression;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Data\Thumb;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementIndexes;
use CraftCms\Cms\Element\Events\ElementCriteriaResolving;
use CraftCms\Cms\Element\Jobs\LocalizeRelations;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Field\Conditions\RelationalFieldConditionRule;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\RelationalFieldInterface;
use CraftCms\Cms\Field\Contracts\ThumbableFieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Import\Data\FieldMappingSetting;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Import\ImportLookups;
use CraftCms\Cms\Site\Exceptions\SiteNotFoundException;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\DeltaRegistry;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\Cms\Support\Facades\ImportLog;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\InputObjectField;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;
use Override;
use RuntimeException;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\t;

/**
 * BaseRelationField is the base class for classes representing a relational field.
 *
 * @phpstan-import-type InputObjectFieldConfig from InputObjectField
 *
 * @since 6.0.0
 */
abstract class BaseRelationField extends Field implements EagerLoadingFieldInterface, InlineEditableFieldInterface, MergeableFieldInterface, RelationalFieldInterface, ThumbableFieldInterface
{
    /** The source key meaning “every source, including ones added later”. */
    public const string ALL_SOURCES = '*';

    public const string VIEW_MODE_LIST = 'list';

    public const string VIEW_MODE_LIST_INLINE = 'list-inline';

    public const string VIEW_MODE_THUMBS = 'thumbs';

    public const string VIEW_MODE_CARDS = 'cards';

    public const string VIEW_MODE_CARDS_GRID = 'cards-grid';

    public const string DEFAULT_PLACEMENT_BEGINNING = 'beginning';

    public const string DEFAULT_PLACEMENT_END = 'end';

    private static bool $validatingRelatedElements = false;

    /**
     * Returns the element class associated with this field type.
     *
     * @return class-string<ElementInterface> The Element class name
     */
    abstract public static function elementType(): string;

    /**
     * Returns whether the “Show the site menu” setting should be shown for the field.
     */
    protected static function canShowSiteMenu(): bool
    {
        return static::elementType()::isLocalized();
    }

    /**
     * Returns the default [[selectionLabel]] value.
     *
     * @return string The default selection label
     */
    public static function defaultSelectionLabel(): string
    {
        return t('Choose');
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%1$s<\\%3$s>|\\%2$s<int, \\%3$s>', ElementQueryInterface::class, ElementCollection::class, static::elementType());
    }

    #[Override]
    public static function dbType(): array|string|null
    {
        return Query::TYPE_JSON;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        /** @var self $field */
        $field = reset($instances);

        if (! is_array($value)) {
            $value = [$value];
        }

        if (isset($value[0]) && in_array($value[0], [':notempty:', ':empty:', 'not :empty:'])) {
            $emptyParam = array_shift($value);

            if (self::isQueryConditionFieldMultiInstance($instances)) {
                // look at the JSON values rather than the `relations` table data
                // (see https://github.com/craftcms/cms/issues/17290 + https://github.com/craftcms/cms/pull/18092)
                if (in_array($emptyParam, [':notempty:', 'not :empty:'])) {
                    $query->orWhere(function (Builder $query) use ($instances): void {
                        foreach ($instances as $instance) {
                            $valueSql = $instance->getValueSql();
                            $query->orWhere(function (Builder $query) use ($valueSql): void {
                                // Laravel’s MySQL grammar mistakes a JSON extraction in a null check for a JSON path, so compile it as raw SQL
                                $query->whereRaw($query->getGrammar()->getValue($valueSql).' is not null')
                                    ->whereNot($valueSql, '[]');
                            });
                        }
                    });
                } else {
                    $query->orWhere(function (Builder $query) use ($instances): void {
                        foreach ($instances as $instance) {
                            $valueSql = $instance->getValueSql();
                            $query->where(function (Builder $query) use ($valueSql): void {
                                $query->whereRaw($query->getGrammar()->getValue($valueSql).' is null')
                                    ->orWhere($valueSql, '[]');
                            });
                        }
                    });
                }
            } elseif (in_array($emptyParam, [':notempty:', 'not :empty:'])) {
                $query->orWhereExists(static::existsQuery($field));
            } else {
                $query->orWhereNotExists(static::existsQuery($field));
            }
        }

        if (! empty($value)) {
            $siteId = $elementQuery instanceof ElementQuery ? $elementQuery->siteId : null;

            // The relations table only knows the field, not which instance holds each target,
            // so layouts with multiple instances check the JSON values as well, as RelationalFieldConditionRule does
            $multiInstances = array_filter($instances, fn (self $instance): bool => self::isQueryConditionFieldMultiInstance([$instance]));
            $singleInstances = array_diff_key($instances, $multiInstances);

            // Relations from layouts outside the queried ones may come from other instances of the field
            $singleLayoutIds = array_map(fn (self $instance): ?int => $instance->layoutElement?->getLayout()->id, $singleInstances);
            $otherLayoutIds = [];
            if ($singleInstances !== [] && ! in_array(null, $singleLayoutIds, true)) {
                foreach (app(Fields::class)->findFieldUsages($field) as $layout) {
                    if (! in_array($layout->id, $singleLayoutIds, true)) {
                        $otherLayoutIds[] = $layout->id;
                    }
                }
            }

            if ($multiInstances === [] && $otherLayoutIds === []) {
                $filter = new ElementRelationParamFilter(fields: [
                    $field->handle => $field,
                ]);

                $relationCriteria = [
                    'targetElement' => $value,
                    'field' => $field->handle,
                ];

                $query->orWhere(fn (Builder $query): bool => $filter->apply($query, $relationCriteria, $siteId !== '*' ? $siteId : null));

                return;
            }

            $criteria = ElementRelationParamFilter::normalizeRelatedToCriteria(['targetElement' => $value], $siteId !== '*' ? $siteId : null);
            $glue = array_shift($criteria['targetElement']);
            $targetIds = [];

            foreach ($criteria['targetElement'] as $target) {
                if (is_numeric($target)) {
                    $targetIds[] = (int) $target;
                } elseif ($target instanceof ElementInterface) {
                    // Unsaved elements have no ID, and match nothing
                    $targetIds[] = $target->getCanonicalId();
                } elseif ($target instanceof ElementQueryInterface) {
                    array_push($targetIds, ...$target->ids());
                }
            }

            if ($targetIds === []) {
                $targetIds = [null];
            }

            // Looks up the relations of the given layouts through the relations table indexes
            $relationsCondition = function (Builder $query, ?array $layoutIds) use ($field, $criteria, $glue, $targetIds): void {
                foreach ($glue === 'and' ? array_map(fn (?int $id): array => [$id], $targetIds) : [$targetIds] as $ids) {
                    $ids = array_values(array_filter($ids, fn (?int $id): bool => $id !== null));
                    if ($ids === []) {
                        $query->whereRaw('0 = 1');

                        continue;
                    }

                    $subQuery = DB::table(Table::RELATIONS, 'relations')
                        ->select('relations.sourceId')
                        ->where('relations.fieldId', $field->id)
                        ->whereIn('relations.targetId', $ids);

                    if ($criteria['sourceSite']) {
                        $subQuery->where(function (Builder $query) use ($criteria): void {
                            $query->whereNull('relations.sourceSiteId')
                                ->orWhereIn('relations.sourceSiteId', Arr::wrap($criteria['sourceSite']));
                        });
                    }

                    if ($layoutIds !== null) {
                        $subQuery
                            ->join(Table::ELEMENTS.' as sources', 'sources.id', '=', 'relations.sourceId')
                            ->whereIn('sources.fieldLayoutId', $layoutIds);
                    }

                    $query->whereIn('elements.id', $subQuery);
                }
            };

            $query->orWhere(function (Builder $query) use ($multiInstances, $singleInstances, $singleLayoutIds, $otherLayoutIds, $glue, $targetIds, $relationsCondition): void {
                if ($multiInstances !== []) {
                    // The relations table narrows the elements down through its indexes,
                    // and the JSON values tell which instance holds each target
                    $query->orWhere(function (Builder $query) use ($multiInstances, $glue, $targetIds, $relationsCondition): void {
                        $relationsCondition($query, null);
                        $query->where(function (Builder $query) use ($multiInstances, $glue, $targetIds): void {
                            foreach ($multiInstances as $instance) {
                                $valueSql = $instance->getValueSql();
                                $query->orWhere(function (Builder $query) use ($valueSql, $glue, $targetIds): void {
                                    foreach ($targetIds as $targetId) {
                                        match (true) {
                                            $targetId === null => $query->whereRaw('0 = 1', [], $glue),
                                            is_string($valueSql) => $query->whereJsonContains($valueSql, $targetId, $glue),
                                            default => $query->where(new JsonContains($valueSql, $targetId), boolean: $glue),
                                        };
                                    }
                                });
                            }
                        });
                    });
                }

                if ($singleInstances !== []) {
                    $query->orWhere(fn (Builder $query) => $relationsCondition($query, $otherLayoutIds !== [] ? array_values($singleLayoutIds) : null));
                }
            });
        }
    }

    /**
     * @param  self[]  $instances
     */
    private static function isQueryConditionFieldMultiInstance(array $instances): bool
    {
        foreach ($instances as $instance) {
            // See if this instance is used multiple times within its field layout
            $allInstances = $instance->layoutElement?->getLayout()->getFields(fn (BaseField $field): bool => (
                $field instanceof CustomField &&
                $field->getFieldUid() === $instance->uid
            ));

            if ($allInstances && count($allInstances) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a query builder-compatible condition for an element query,
     * limiting the results to only elements where the given relation field has a value.
     *
     * @param  self  $field  The relation field
     * @param  bool  $enabledOnly  Whether to only
     */
    public static function existsQuery(
        self $field,
        bool $enabledOnly = true,
        bool $inTargetSiteOnly = true,
    ): Builder {
        $ns = sprintf('%s_%s', $field->handle, Str::random(5));

        $query = DB::table(Table::RELATIONS, "relations_$ns")
            ->join(Table::ELEMENTS." as elements_$ns", "elements_$ns.id", '=', "relations_$ns.targetId")
            ->leftJoin(Table::ELEMENTS_SITES." as elements_sites_$ns", "elements_sites_$ns.elementId", '=', "elements_$ns.id")
            ->whereColumn("relations_$ns.sourceId", 'elements.id')
            ->where("relations_$ns.fieldId", $field->id)
            ->whereNull("elements_$ns.dateDeleted")
            ->where(function (Builder $query) use ($ns): void {
                $query->whereNull("relations_$ns.sourceSiteId")
                    ->orWhereColumn("relations_$ns.sourceSiteId", 'elements_sites.siteId');
            });

        if ($enabledOnly) {
            $query->where("elements_$ns.enabled", true);
            $query->where("elements_sites_$ns.enabled", true);
        }

        if ($inTargetSiteOnly) {
            $query->where("elements_sites_$ns.siteId", $field->_targetSiteId() ?? DB::raw($query->getGrammar()->wrap('elements_sites.siteId')));
        }

        return $query;
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $sources = $this->getInputSources($context->element);
        $sources = $sources === '*' || $sources === [null] ? null : $sources;
        $sources = is_string($sources) ? [$sources] : $sources;
        // an unsaved element, such as an import preview's stand-in for a file it would upload, can't be selected by ID
        $value = $context->value === null
            ? []
            : array_values(array_filter((array) $this->serializeValue($context->value, $context->element), fn ($id): bool => $id !== null));
        $searchCriteria = $this->searchCriteria($context->element);

        return $this->selectControl($context)
            ->elementType(static::elementType())
            ->sources($sources)
            ->criteria($this->getInputSelectionCriteria())
            ->selectionCondition($this->getSelectionCondition())
            ->referenceElement($context->element)
            ->selectionLabel($this->selectionLabel ?? static::defaultSelectionLabel())
            ->limit($this->maxRelations)
            ->showSiteMenu($this->showSiteMenu)
            // A hierarchy is drawn as a nested list, whatever the view mode.
            ->viewMode($this->maintainHierarchy ? self::VIEW_MODE_LIST : $this->viewMode())
            ->thumbSize($this->thumbSize)
            ->maintainHierarchy($this->maintainHierarchy)
            ->branchLimit($this->branchLimit)
            ->prevalidate($this->validateRelatedElements)
            ->search($searchCriteria, $searchCriteria !== null ? $this->targetSiteId($context->element) : null)
            ->disabledElementIds($this->disabledElementIds($context->element))
            // Which elements can be selected can depend on the field’s settings, such as its selectable element
            // condition, so values are only copied between instances of this field.
            ->valueScope($this->uid ?? static::class)
            ->value($value);
    }

    /**
     * The select Control this field relates through.
     *
     * Override to return an {@see ElementSelect} subclass carrying whatever
     * the element type can do beyond plain relating — {@see Assets} returns an
     * {@see AssetSelect}, which can also upload. Configure it here; the shared
     * relation settings are applied by {@see uiControl()} afterwards.
     */
    protected function selectControl(FieldContext $context): ElementSelect
    {
        return ElementSelect::make($context->path);
    }

    /**
     * @var string|string[]|null The source keys that this field can relate elements from (used if [[allowMultipleSources]] is set to true)
     */
    public string|array|null $sources = '*';

    /**
     * @var string|null The source key that this field can relate elements from (used if [[allowMultipleSources]] is set to false)
     */
    public ?string $source = null;

    /**
     * @var string|null The UID of the site that this field should relate elements from
     */
    public ?string $targetSiteId = null;

    /**
     * @var bool Whether the site menu should be shown in element selector modals.
     */
    public bool $showSiteMenu = false;

    /**
     * @var bool Whether to automatically relate structural ancestors.
     */
    public bool $maintainHierarchy = false;

    /**
     * @var int|null Branch limit
     */
    public ?int $branchLimit = null;

    /**
     * @var string Default placement
     *
     * @phpstan-var self::DEFAULT_PLACEMENT_*
     */
    public string $defaultPlacement = self::DEFAULT_PLACEMENT_END;

    /**
     * @var string|null The view mode
     */
    public ?string $viewMode = null;

    /**
     * @var string|null The thumbnail size (`sm`, `md`, `lg`, `xl`, or `2xl`), or `null` for the view mode’s default.
     *
     * Which sizes apply depends on the view mode; see {@see ElementSelect::thumbSizes()}.
     */
    public ?string $thumbSize = null;

    /**
     * @var int|null The maximum number of relations this field can have (used if [[allowLimit]] is set to true).
     */
    public ?int $minRelations = null;

    /**
     * @var int|null The maximum number of relations this field can have (used if [[allowLimit]] is set to true).
     */
    public ?int $maxRelations = null;

    /**
     * @var bool Whether to show a search input.
     */
    public bool $showSearchInput = true;

    /**
     * @var string|null The label that should be used on the selection input
     */
    public ?string $selectionLabel = null;

    /**
     * @var bool Whether related elements should be validated when the source element is saved.
     */
    public bool $validateRelatedElements = false;

    /**
     * @var bool Whether each site should get its own unique set of relations
     *
     * @deprecated in 5.3.0
     */
    public bool $localizeRelations {
        get => $this->_translationMethod !== TranslationMethod::None;
        set {
            $this->translationMethod = $value ? TranslationMethod::Site : TranslationMethod::None;
        }
    }

    /**
     * @var bool Whether to allow multiple source selection in the settings
     */
    public bool $allowMultipleSources = true;

    /**
     * @var bool Whether to show the Min Relations and Max Relations settings.
     */
    public bool $allowLimit = true;

    /**
     * @var bool Whether elements should be allowed to relate themselves.
     */
    public bool $allowSelfRelations = false;

    /**
     * @var bool Whether to allow the “Large Thumbnails” view mode
     */
    protected bool $allowLargeThumbsView = false;

    /**
     * @var string|null The JS class that should be initialized for the input
     */
    protected ?string $inputJsClass = null;

    /**
     * @var bool Whether the elements have a custom sort order
     */
    protected bool $sortable = true;

    /**
     * @phpstan-var ElementConditionInterface|array{class:class-string<ElementConditionInterface>}|null
     *
     * @see getSelectionCondition()
     * @see setSelectionCondition()
     */
    private array|null|ElementConditionInterface $_selectionCondition = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        // limit => maxRelations
        if (array_key_exists('limit', $config)) {
            $config['maxRelations'] = Arr::pull($config, 'limit');
        }

        // Config normalization
        if (($config['source'] ?? null) === '') {
            unset($config['source']);
        }

        if (array_key_exists('sources', $config) && empty($config['sources'])) {
            // Not possible to have no sources selected, so go with the default
            unset($config['sources']);
        }
        if (($config['sources'] ?? null) === ['*']) {
            $config['sources'] = '*';
        }

        // If useTargetSite is in here, but empty, then disregard targetSiteId
        if (array_key_exists('useTargetSite', $config)) {
            if (empty($config['useTargetSite'])) {
                unset($config['targetSiteId']);
            } elseif (empty($config['targetSiteId'])) {
                // Nothing is stored for the switch itself — it's just "is there
                // a target site" — so switching it on with nothing chosen has to
                // land on one, or it reads as still being off.
                $config['targetSiteId'] = Sites::getPrimarySite()->uid;
            }
            unset($config['useTargetSite']);
        }

        // Default showSiteMenu to true for existing fields
        if (isset($config['id']) && ! isset($config['showSiteMenu'])) {
            $config['showSiteMenu'] = true;
        }

        // if relating ancestors, then clear min/max limits, otherwise clear branch limit
        if ($config['maintainHierarchy'] ?? false) {
            $config['maxRelations'] = null;
            $config['minRelations'] = null;
        } else {
            $config['branchLimit'] = null;
        }

        // remove settings that shouldn't be here
        unset($config['allowMultipleSources'], $config['allowLimit'], $config['allowLargeThumbsView'], $config['sortable']);
        if ($this->allowMultipleSources) {
            unset($config['source']);
        } else {
            unset($config['sources']);
        }

        if (isset($config['localizeRelations'])) {
            $config['translationMethod'] = $config['localizeRelations'] ? TranslationMethod::Site : TranslationMethod::None;
        }

        $config['viewMode'] ??= self::VIEW_MODE_LIST;

        if ($config['viewMode'] === 'large') {
            $config['viewMode'] = self::VIEW_MODE_THUMBS;
        }

        // The settings UI posts a thumbnail size per view mode family (see
        // thumbSizeField()). The view mode's own becomes the setting.
        if (isset($config['thumbSizes'])) {
            $family = self::thumbSizeFamily($config['viewMode']);
            $config['thumbSize'] = $family !== null ? ($config['thumbSizes'][$family] ?? null) : null;
            unset($config['thumbSizes']);
        }

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'minRelations' => ['nullable', 'integer'],
            'maxRelations' => ['nullable', 'integer'],
            'branchLimit' => ['nullable', 'integer'],
            'thumbSize' => ['nullable', Rule::enum(ChipThumbSize::class)],
        ]);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        // Each setting is its own overridable chunk, mirroring the blocks Craft 5
        // exposed from `elementfieldsettings.twig`. Nulls are filtered out, so a
        // subclass can drop or reorder settings without reimplementing the UI.
        return Ui::make(array_values(array_filter([
            $this->sourcesField(),
            $this->selectionConditionField(),
            $this->maintainHierarchyField(),
            ...$this->limitFields(),
            $this->branchLimitField(),
            $this->defaultPlacementField(),
            $this->viewModeField(),
            $this->thumbSizeField(),
            $this->selectionLabelField(),
            $this->showSearchInputField(),
            $this->validateRelatedElementsField(),
            $this->advancedSettingsGroup(),
        ])));
    }

    /**
     * Returns the settings of a Table column that relates this field type’s elements: which elements can be
     * selected, and how many.
     *
     * @see TableCells\BaseRelationCell
     */
    public function tableCellSettingsUi(): Ui
    {
        return Ui::make(array_values(array_filter([
            $this->sourcesField(),
            $this->selectionConditionField(),
            ...$this->limitFields(),
            $this->selectionLabelField(),
        ])));
    }

    /**
     * Returns the “Sources” (or “Source”) setting.
     *
     * Mirrors the `sourcesField` block of Craft 5’s `elementfieldsettings.twig`.
     */
    protected function sourcesField(bool $reactive = false): UiField
    {
        $elementType = static::elementType();
        $sourceOptions = array_map(fn (array $option): array => [
            'label' => (string) $option['label'],
            'value' => $option['value'],
        ], $this->getSourceOptions());
        $instructions = t('Which sources do you want to select {type} from?', [
            'type' => $elementType::pluralLowerDisplayName(),
        ]);

        if (! $this->allowMultipleSources) {
            return UiField::make(t('Source'))
                ->instructions($instructions)
                ->control(Choice::make('source')
                    ->options($sourceOptions)
                    ->value($this->source)
                    ->reactive($reactive));
        }

        // Some element types expose an “All …” source of their own (entries,
        // users); it becomes the group's All checkbox rather than rendering
        // beside it. Others (assets) have none, and fall back to “All”.
        $allLabel = null;
        $sourceOptions = array_values(array_filter(
            $sourceOptions,
            function (array $option) use (&$allLabel): bool {
                if ($option['value'] !== self::ALL_SOURCES) {
                    return true;
                }

                $allLabel = $option['label'];

                return false;
            },
        ));

        return UiField::make(t('Sources'))
            ->instructions($instructions)
            ->control(Choice::make('sources')
                ->multiple()
                ->presentation(ChoicePresentation::Checkboxes)
                ->options($sourceOptions)
                // Storing “all” as a token rather than today's source list is
                // what lets the field pick up sources added later.
                ->allOption($allLabel, self::ALL_SOURCES)
                ->value($this->sources === self::ALL_SOURCES ? [self::ALL_SOURCES] : $this->sources)
                ->reactive($reactive));
    }

    /**
     * Returns the selection condition builder, or `null` if the element type has no condition.
     */
    protected function selectionConditionField(): ?UiField
    {
        $selectionCondition = $this->getSelectionCondition() ?? $this->createSelectionCondition();

        if ($selectionCondition === null) {
            return null;
        }

        $elementType = static::elementType();

        return UiField::make(t('Selectable {type} Condition', ['type' => $elementType::pluralDisplayName()]))
            ->instructions(mb_ucfirst(t('Only allow {type} to be selected if they match the following rules:', [
                'type' => $elementType::pluralLowerDisplayName(),
            ])))
            ->control(ConditionBuilder::make('selectionCondition')
                ->conditionClass($selectionCondition::class)
                ->queryParams(['site'])
                ->forProjectConfig()
                ->value($selectionCondition->getConfig()));
    }

    /**
     * Returns the “Maintain hierarchy” setting.
     *
     * Field types that can’t relate to a structure (e.g. Assets) omit this from
     * their Ui entirely, the way Craft 5’s `Assets/settings.twig` never
     * rendered the `maintainHierarchy` block. Return `null` to drop it.
     */
    protected function maintainHierarchyField(): ?UiField
    {
        return UiField::make(t('Maintain hierarchy'))
            ->instructions(t('Whether the structure of the related {type} should be maintained.', [
                'type' => static::elementType()::pluralLowerDisplayName(),
            ]))
            ->control(Lightswitch::make('maintainHierarchy')->value($this->maintainHierarchy));
    }

    /**
     * Returns the “Min Relations” / “Max Relations” settings, or nothing when
     * the field type doesn’t support limits.
     *
     * @return list<UiField>
     */
    protected function limitFields(): array
    {
        if (! $this->allowLimit) {
            return [];
        }

        $pluralType = static::elementType()::pluralLowerDisplayName();

        return [
            UiField::make(t('Min Relations'))
                ->instructions(t('The minimum number of {type} that may be selected.', ['type' => $pluralType]))
                ->control(Number::make('minRelations')->min(0)->value($this->minRelations)),
            UiField::make(t('Max Relations'))
                ->instructions(t('The maximum number of {type} that may be selected.', ['type' => $pluralType]))
                ->control(Number::make('maxRelations')->min(0)->value($this->maxRelations)),
        ];
    }

    /**
     * Returns the “Branch Limit” setting, which only applies to structured
     * sources. Return `null` to drop it.
     */
    protected function branchLimitField(): ?UiField
    {
        return UiField::make(t('Branch Limit'))
            ->instructions(t('Limit the number of selectable {type} branches.', [
                'type' => static::elementType()::lowerDisplayName(),
            ]))
            ->control(Number::make('branchLimit')->min(0)->value($this->branchLimit));
    }

    /**
     * Returns the “Default {Type} Placement” setting.
     */
    protected function defaultPlacementField(): UiField
    {
        $elementType = static::elementType();
        $pluralType = $elementType::pluralLowerDisplayName();

        return UiField::make(t('Default {type} Placement', ['type' => $elementType::displayName()]))
            ->instructions(t('Where new {type} should be placed by default in the field.', ['type' => $pluralType]))
            ->control(Choice::make('defaultPlacement')->options([
                ['label' => t('Before other {type}', ['type' => $pluralType]), 'value' => self::DEFAULT_PLACEMENT_BEGINNING],
                ['label' => t('After other {type}', ['type' => $pluralType]), 'value' => self::DEFAULT_PLACEMENT_END],
            ])->value($this->defaultPlacement));
    }

    /**
     * Returns the “View Mode” setting, or `null` when there’s only one supported mode.
     */
    protected function viewModeField(): ?UiField
    {
        $viewModes = [];
        foreach ($this->supportedViewModes() as $value => $label) {
            $viewModes[] = [
                'label' => $label,
                'value' => $value,
                'thumbnail' => Cp::viewModeThumbnail($value),
            ];
        }

        if (count($viewModes) <= 1) {
            return null;
        }

        return UiField::make(t('View Mode'))
            ->instructions(t('Choose how the field should look for authors.'))
            ->control(Choice::make('viewMode')
                ->presentation(ChoicePresentation::Radios)
                ->options($viewModes)
                ->value($this->viewMode())
                ->reactive());
    }

    /**
     * Returns the “Thumb Size” setting, offering the sizes the view mode has,
     * as the element index’s View menu does. Card view modes have none, so the
     * setting is hidden for them.
     *
     * Chips and thumbnail tiles offer different sizes with different defaults,
     * so each family gets its own control (`thumbSizes[list]` and
     * `thumbSizes[thumbs]`). Switching view modes then starts the other
     * family at its own default, and switching back finds the size chosen
     * before, rather than carrying one family’s size over to the other.
     */
    protected function thumbSizeField(): Group
    {
        $viewMode = $this->viewMode();
        $labels = [
            ChipThumbSize::Sm->value => t('Small'),
            ChipThumbSize::Md->value => t('Medium'),
            ChipThumbSize::Lg->value => t('Large'),
            ChipThumbSize::Xl->value => t('XL'),
            ChipThumbSize::Xxl->value => t('2XL'),
        ];
        $sizes = ElementSelect::thumbSizes($viewMode);

        return Group::make('relation-thumb-size-settings', $sizes === [] ? [] : [
            UiField::make(t('Thumb Size'))
                ->control(Choice::make(['thumbSizes', self::thumbSizeFamily($viewMode)])
                    ->presentation(ChoicePresentation::Buttons)
                    ->options(array_map(fn (ChipThumbSize $size): array => [
                        'label' => $labels[$size->value],
                        'value' => $size->value,
                    ], $sizes))
                    ->value(ElementSelect::resolveThumbSize($viewMode, ChipThumbSize::tryFrom((string) $this->thumbSize))?->value)),
        ])->dependsOn('settings.viewMode');
    }

    /** Which family of thumbnail sizes a view mode uses, or `null` for card view modes. */
    private static function thumbSizeFamily(string $viewMode): ?string
    {
        return match ($viewMode) {
            self::VIEW_MODE_LIST, self::VIEW_MODE_LIST_INLINE => self::VIEW_MODE_LIST,
            self::VIEW_MODE_THUMBS => self::VIEW_MODE_THUMBS,
            default => null,
        };
    }

    /**
     * Returns the “‘Add’ Button Label” setting.
     */
    protected function selectionLabelField(): UiField
    {
        return UiField::make(t('“Add” Button Label'))
            ->instructions(t('The text label for {type} selection buttons.', [
                'type' => static::elementType()::lowerDisplayName(),
            ]))
            ->control(Text::make('selectionLabel')->placeholder(static::defaultSelectionLabel())->value($this->selectionLabel));
    }

    /**
     * Returns the “Show the search input” setting.
     */
    protected function showSearchInputField(): UiField
    {
        return UiField::make(t('Show the search input'))
            ->control(Lightswitch::make('showSearchInput')->value($this->showSearchInput));
    }

    /**
     * Returns the “Validate related {type}” setting.
     */
    protected function validateRelatedElementsField(): UiField
    {
        $pluralType = static::elementType()::pluralLowerDisplayName();

        return UiField::make(t('Validate related {type}', ['type' => $pluralType]))
            ->instructions(t('Whether validation errors on the related {type} should prevent the source element from being saved.', [
                'type' => $pluralType,
            ]))
            ->control(Lightswitch::make('validateRelatedElements')->value($this->validateRelatedElements));
    }

    /**
     * Returns the collapsible “Advanced” group.
     */
    protected function advancedSettingsGroup(): Group
    {
        $elementType = static::elementType();
        $advanced = Group::make('relation-advanced-settings', [
            UiField::make(t('Allow self relations'))
                ->instructions(t('Whether {type} elements should be allowed to relate to themselves.', [
                    'type' => $elementType::lowerDisplayName(),
                ]))
                ->control(Lightswitch::make('allowSelfRelations')->value($this->allowSelfRelations)),
        ])->label(t('Advanced'))->collapsible();

        if (Sites::isMultiSite() && $elementType::isLocalized()) {
            $pluralType = $elementType::pluralLowerDisplayName();
            $sites = Sites::getAllSites()->map(fn ($site): array => [
                'label' => t($site->getName(), category: 'site'),
                'value' => $site->uid,
            ])->values()->all();
            // `useTargetSite` isn't stored: it's the presence of a target site.
            // The site picker is hidden rather than omitted so its value survives
            // the refresh and the switch can be turned back on.
            $useTargetSite = ! empty($this->targetSiteId);
            $targetSiteNodes = [
                UiField::make(t('Which site should {type} be related from?', ['type' => $pluralType]))
                    ->control(Choice::make('targetSiteId')->options($sites)->value($this->targetSiteId))
                    ->visible($useTargetSite),
            ];

            // The inverse of the picker above: relating from one fixed site
            // leaves nothing for a site menu to switch between.
            if (static::canShowSiteMenu()) {
                $targetSiteNodes[] = UiField::make(t('Show the site menu'))
                    ->control(Lightswitch::make('showSiteMenu')->value($this->showSiteMenu))
                    ->visible(! $useTargetSite);
            }

            $advanced->add(
                UiField::make(t('Relate {type} from a specific site?', ['type' => $pluralType]))
                    ->control(Lightswitch::make('useTargetSite')
                        ->value($useTargetSite)
                        ->reactive()),
                Group::make('relation-target-site-settings', $targetSiteNodes)
                    ->dependsOn('settings.useTargetSite'),
            );
        }

        return $advanced;
    }

    public function afterValidate(?Validator $validator = null): void
    {
        $this->validateSources();

        if ($condition = $this->getSelectionCondition()) {
            foreach (Conditions::validate($condition) as $path => $messages) {
                $this->errors()->merge(["selectionCondition.$path" => $messages]);
            }
        }
    }

    /**
     * Ensure the selected sources exist, and only one structured source is selected when maintainHierarchy is true.
     */
    public function validateSources(): void
    {
        $attribute = $this->allowMultipleSources ? 'sources' : 'source';
        $sourceKeys = array_column($this->getSourceOptions(), 'value');

        foreach ((array) $this->$attribute as $source) {
            if ($source !== self::ALL_SOURCES && ! in_array($source, $sourceKeys, true)) {
                $this->errors()->add($attribute, t('Source “{source}” doesn’t exist.', ['source' => $source]));
            }
        }

        if (! $this->maintainHierarchy) {
            return;
        }

        $inputSources = $this->getInputSources();

        if ($inputSources === null) {
            $this->maintainHierarchy = false;

            return;
        }

        if (is_string($inputSources)) {
            $inputSources = [$inputSources];
        }

        $elementSources = ElementSources::getSources(static::elementType())
            ->whereIn('key', $inputSources);

        if (count($elementSources) > 1) {
            $this->maintainHierarchy = false;

            return;
        }

        foreach ($elementSources as $elementSource) {
            if (! isset($elementSource['structureId'])) {
                $this->maintainHierarchy = false;

                return;
            }
        }
    }

    #[Override]
    public function settingsAttributes(): array
    {
        $attributes = parent::settingsAttributes();
        $attributes[] = 'allowSelfRelations';
        $attributes[] = 'branchLimit';
        $attributes[] = 'defaultPlacement';
        $attributes[] = 'maintainHierarchy';
        $attributes[] = 'maxRelations';
        $attributes[] = 'minRelations';
        $attributes[] = 'selectionLabel';
        $attributes[] = 'showSearchInput';
        $attributes[] = 'showSiteMenu';
        $attributes[] = 'source';
        $attributes[] = 'sources';
        $attributes[] = 'targetSiteId';
        $attributes[] = 'thumbSize';
        $attributes[] = 'validateRelatedElements';
        $attributes[] = 'viewMode';

        return $attributes;
    }

    #[Override]
    public function getSettings(): array
    {
        $settings = parent::getSettings();

        // cleanup
        unset($settings['allowMultipleSources'], $settings['allowLimit'], $settings['allowLargeThumbsView'], $settings['sortable']);
        if ($this->allowMultipleSources) {
            unset($settings['source']);
        } else {
            unset($settings['sources']);
        }

        if ($selectionCondition = $this->getSelectionCondition()) {
            $settings['selectionCondition'] = $selectionCondition->getConfig();
        }

        return $settings;
    }

    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        if (! $element->ruleset->inScenarios(ElementRules::SCENARIO_LIVE)) {
            return [];
        }

        $rules = [
            fn (
                string $attribute,
                ElementQueryInterface|ElementCollection $value,
                Closure $fail,
                Validator $validator,
            ) => $this->validateRelationCount($element, $attribute, $value, $validator),
        ];

        if ($this->validateRelatedElements) {
            $rules[] = fn (
                string $attribute,
                ElementQueryInterface|ElementCollection $value,
                Closure $fail,
                Validator $validator,
            ) => $this->validateRelatedElements($element, $value, $fail);
        }

        return $rules;
    }

    /**
     * Validates that the number of related elements are within the min/max relation bounds.
     *
     * @param  ElementQueryInterface|ElementCollection<int, ElementInterface>  $value
     */
    public function validateRelationCount(ElementInterface $element, string $attribute, ElementQueryInterface|ElementCollection $value, Validator $validator): void
    {
        if (! $this->allowLimit) {
            return;
        }

        if (! $this->minRelations && ! $this->maxRelations) {
            return;
        }

        if ($value instanceof ElementQueryInterface) {
            $value = $this->_all($value, $element)->eagerly();
        }

        $rules = [
            $attribute => array_filter([
                'integer',
                $this->minRelations ? 'min:'.$this->minRelations : null,
                $this->maxRelations ? 'max:'.$this->maxRelations : null,
            ]),
        ];

        $messages = array_filter([
            $attribute.'.min' => $this->minRelations
                ? t('{attribute} should contain at least {min, number} {min, plural, one{selection} other{selections}}.', [
                    'attribute' => $validator->getDisplayableAttribute($attribute),
                    'min' => $this->minRelations, // Need to pass this in now
                ])
                : null,
            $attribute.'.max' => $this->maxRelations
                ? t('{attribute} should contain at most {max, number} {max, plural, one{selection} other{selections}}.', [
                    'attribute' => $validator->getDisplayableAttribute($attribute),
                    'max' => $this->maxRelations, // Need to pass this in now
                ])
                : null,
        ]);

        $v = ValidatorFacade::make([$attribute => $value->count()], $rules, $messages);

        if ($v->fails()) {
            $validator->errors()->merge($v->errors());
        }
    }

    /**
     * Drops the errors {@see validateRelatedElements()} copied from invalid related elements, keyed
     * `handle[index].attribute`. The field's own error already tells the user to edit them, and their editors show
     * the details, so the error summary leaves them out too.
     */
    #[Override]
    public function uiErrors(ElementInterface $element, array $errors): array
    {
        $prefix = "{$this->handle}[";

        return array_filter(
            $errors,
            fn (string|int $key): bool => ! str_starts_with((string) $key, $prefix),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Validates the related elements.
     *
     * @param  ElementQueryInterface|ElementCollection<int, ElementInterface>  $value
     */
    public function validateRelatedElements(ElementInterface $element, ElementQueryInterface|ElementCollection $value, Closure $fail): void
    {
        // No recursive related element validation
        if (self::$validatingRelatedElements) {
            return;
        }

        if ($value instanceof ElementQueryInterface) {
            $value
                ->site('*')
                ->unique()
                ->preferSites([$this->targetSiteId($element)])
                ->eagerly();
        }

        $invalidTargetIds = [];

        foreach ($value->all() as $i => $target) {
            if (! self::_validateRelatedElement($element, $target)) {
                /** @var Element $target */
                $element->addModelErrors($target, "$this->handle[$i]");
                $invalidTargetIds[] = $target->id;
            }
        }

        if (! empty($invalidTargetIds)) {
            $element->addInvalidNestedElementIds($invalidTargetIds);
            $selectedCount = $value->count();
            $fail(t('The selected {relatedType} {count, plural, =1{contains} other{contain}} validation errors, preventing this {type} from being saved. Edit the {relatedType} to fix them.', [
                'relatedType' => $selectedCount === 1
                    ? static::elementType()::lowerDisplayName()
                    : static::elementType()::pluralLowerDisplayName(),
                'count' => $selectedCount,
                'type' => $element::lowerDisplayName(),
            ]));
        }
    }

    /**
     * Returns whether a related element validates.
     */
    private static function _validateRelatedElement(ElementInterface $source, ElementInterface $target): bool
    {
        if (
            self::$validatingRelatedElements ||
            ! $target->enabled ||
            ! $target->getEnabledForSite() ||
            $target->getCanonicalId() === $source->getCanonicalId()
        ) {
            return true;
        }

        // Prevent relational fields on this element from enforcing related element validation
        self::$validatingRelatedElements = true;

        $target->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $validates = $target->validate();

        self::$validatingRelatedElements = false;

        return $validates;
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        /** @var ElementQuery<ElementInterface>|ElementCollection<int, ElementInterface> $value */
        if ($value instanceof ElementQueryInterface) {
            return ! $this->_all($value, $element)->exists();
        }

        return $value->isEmpty();
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        // If we're propagating a value, and we don't show the site menu,
        // only save relations to elements in the current site.
        // (see https://github.com/craftcms/cms/issues/15459)
        if (
            $value instanceof ElementQueryInterface &&
            $element?->propagating &&
            $element->isNewForSite &&
            ! $element->resaving &&
            ! $element->isNewSite &&
            ! $this->targetSiteId &&
            ! $this->showSiteMenu
        ) {
            $value = $this->_all($value, $element)
                ->siteId($this->targetSiteId($element))
                ->ids();
        }

        if ($value instanceof ElementQueryInterface || $value instanceof ElementCollection) {
            return $value;
        }

        $class = static::elementType();
        /** @var ElementQuery<ElementInterface> $query */
        $query = $class::find()
            ->siteId($this->targetSiteId($element));

        if (is_array($value) || is_int($value)) {
            $value = collect($value)->filter()->values()->all();
            $query->whereIn('elements.id', $value);
            if (! empty($value)) {
                // Use the related order by default, but let explicit orders replace it
                $query->reorder()->orderBy(new OrderByPlaceholderExpression(new FixedOrderExpression('elements.id', $value)));
            }
        } elseif ($value === null && $element?->id && $this->fetchRelationsFromDbTable($element)) {
            // If $value is null, the element + field haven’t been saved since updating to Craft 5.3+,
            // or since the field was added to the field layout,
            // or the value was added to not first instance of the field.
            // So only actually look at the `relations` table
            // if this is the first instance of the field that was ever added to the field layout
            // and none of the other instances (which would have been added later on) have a value.
            if (! $this->allowMultipleSources && $this->source) {
                $source = ElementSources::findSource($class, $this->source, ElementSources::CONTEXT_FIELD);

                // Does the source specify any criteria attributes?
                if (isset($source['criteria'])) {
                    Typecast::configure($query, $source['criteria']);
                }
            }

            $relationsAlias = sprintf('relations_%s', Str::random(10));

            $query->beforeQuery(function (ElementQuery $elementQuery) use ($element, $relationsAlias): void {
                // Make these changes directly on the prepared queries, so `sortOrder` doesn't ever make it into
                // the criteria. Otherwise, if the query ends up A) getting executed normally, then B) getting
                // eager-loaded with eagerly(), the `orderBy` value referencing the join table will get applied
                // to the eager-loading query and cause a SQL error.
                $query = $elementQuery->getQuery();

                $query->join(
                    Table::RELATIONS." as $relationsAlias",
                    function (JoinClause $join) use ($element, $relationsAlias): void {
                        $join->whereColumn("$relationsAlias.targetId", 'elements.id')
                            ->where("$relationsAlias.sourceId", $element->id)
                            ->where("$relationsAlias.fieldId", $this->id)
                            ->where(function (JoinClause $join) use ($element, $relationsAlias): void {
                                $join->whereNull("$relationsAlias.sourceSiteId")
                                    ->orWhere("$relationsAlias.sourceSiteId", $element->siteId);
                            });
                    },
                );

                if (
                    $this->sortable &&
                    ! $this->maintainHierarchy &&
                    count($query->orders ?? []) === 1 &&
                    ($query->orders[0]['column'] ?? null) instanceof OrderByPlaceholderExpression
                ) {
                    $query->orderBy("$relationsAlias.sortOrder");
                }
            });
        } else {
            $query->id(false);
        }

        // Prepare the query for lazy eager loading, but only when element exists
        if ($element !== null) {
            $query->prepForEagerLoading($this->handle, $element);
        }

        if ($this->allowLimit && $this->maxRelations) {
            $query->limit($this->maxRelations);
        }

        return $query;
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->normalizeValue($value ?? [], $element);
    }

    protected function fetchRelationsFromDbTable(?ElementInterface $element): bool
    {
        if ($this->layoutElement?->uid === null) {
            return false;
        }

        // Get all the instances of this field
        /** @var Collection<int, CustomField> $fieldInstances */
        $fieldInstances = Collection::make($element?->getFieldLayout()?->getCustomFieldElements())
            ->filter(fn (CustomField $layoutElement): bool => $layoutElement->getField()->id === $this->id)
            ->sortBy(fn (CustomField $layoutElement): ?\DateTimeInterface => $layoutElement->dateAdded);

        // Only fetch DB relations if this is the first instance
        // (Compare handles here rather than UUIDs, since the UUID will change
        // if we're hot-swapping field layouts, e.g. changing an entry's type)
        /** @var CustomField|null $first */
        $first = $fieldInstances->shift();
        if ($this->handle !== $first?->getField()->handle) {
            return false;
        }

        // Make sure none of the other instances have values
        foreach ($fieldInstances as $fieldInstance) {
            /** @var self $field */
            $field = $fieldInstance->getField();
            if ($element->hasCustomFieldValue($field->handle)) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function normalizeValueForImport(mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): mixed
    {
        // A cleared relation field arrives as null, which normalizeValue() reads as “never set” and
        // resolves back to the stored relations; an empty list is what actually clears them - the
        // same translation normalizeValueFromRequest() does for the control panel.
        $value = $importer->listValue($value) ?? [];
        $matchBy = $importSettings['matchBy'] ?? 'id';

        if (! is_string($matchBy) || ! array_key_exists($matchBy, $this->importMatchAttributes())) {
            $matchBy = 'id';
        }

        // the Craft export format refers to each element by several attributes, such as its UID and slug
        if (is_array($value) && array_is_list($value)) {
            $value = array_values(array_filter(array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->importReferenceValue($item, $matchBy) : $item,
                $value,
            ), fn (mixed $item): bool => $item !== null));
        }

        if ($matchBy === 'id') {
            return $value;
        }

        return $this->importedElementIds(array_values(Arr::wrap($value)), $matchBy, $rootOwner, $importer);
    }

    #[Override]
    public function importMappingSettings(): array
    {
        $attributes = $this->importMatchAttributes();

        if (count($attributes) < 2) {
            return [];
        }

        return [
            new FieldMappingSetting(
                name: 'matchBy',
                label: t('Match related elements by'),
                options: array_map(fn (string $attribute, string $label): array => ['value' => $attribute, 'label' => $label], array_keys($attributes), $attributes),
                default: 'id',
                instructions: t('Which of the related elements’ values the incoming data holds. Elements are looked up among those the field lets you select; live ones come first, then the one with the lowest ID.'),
            ),
        ];
    }

    /**
     * Exports each related element as the attribute the column's `exportAs` setting names, such as its title.
     */
    #[Override]
    public function serializeValueForExport(mixed $value, ElementInterface $element, array $settings = []): mixed
    {
        $exportAs = $settings['exportAs'] ?? 'id';

        if (! is_string($exportAs) || ! array_key_exists($exportAs, $this->importMatchAttributes())) {
            $exportAs = 'id';
        }

        /** @var ElementQueryInterface|ElementCollection<int, ElementInterface> $value */
        $related = match (true) {
            // Enforce the “Maintain hierarchy” and “Branch Limit” settings, as serializeValue() does
            $this->maintainHierarchy => $this->normalizeValueForInput($value, $element),
            $value instanceof ElementCollection => $value->all(),
            default => $this->_all($value, $element)->all(),
        };

        if (ExportColumn::isCraftFormat($settings)) {
            return array_map($this->exportReference(...), array_values($related));
        }

        return ElementExportSource::relatedValues($related, $exportAs);
    }

    /**
     * Returns a related element as the Craft format refers to it: by its UID, and by the readable attribute from
     * `exportReferenceAttribute()`.
     *
     * @return array<string, mixed>
     */
    protected function exportReference(ElementInterface $element): array
    {
        return ElementExportSource::references([$element], $this->exportReferenceAttribute())[0];
    }

    /**
     * Returns the readable attribute the Craft format refers to related elements by, besides their UID, and suggests
     * that Import match them by: slug, username, filename or title, whichever Import can match them by first.
     */
    public function exportReferenceAttribute(): string
    {
        $readable = array_intersect(['slug', 'username', 'filename', 'title'], array_keys($this->importMatchAttributes()));

        return reset($readable) ?: 'title';
    }

    /**
     * Offers the attributes that importing the field can match related elements by, so exported files import back.
     * Defaults to a readable one: title, or else username.
     */
    #[Override]
    public function exportColumnSettings(): array
    {
        $attributes = ['id' => t('ID'), ...Arr::except($this->importMatchAttributes(), ['id'])];
        $default = match (true) {
            isset($attributes['title']) => 'title',
            isset($attributes['username']) => 'username',
            default => 'id',
        };

        return [
            new FieldMappingSetting(
                name: 'exportAs',
                label: t('Export related elements as'),
                options: array_map(fn (string $attribute, string $label): array => ['value' => $attribute, 'label' => $label], array_keys($attributes), $attributes),
                default: $default,
            ),
        ];
    }

    /**
     * Returns the attributes that incoming values can identify related elements by, when the field is imported into,
     * keyed by element query param, with their labels. `id` must come first.
     *
     * @return array<string, string>
     */
    protected function importMatchAttributes(): array
    {
        $attributes = ['id' => t('ID')];

        if (static::elementType()::hasTitles()) {
            $attributes['title'] = t('Title');
        }

        $attributes['uid'] = t('UID');

        return $attributes;
    }

    /**
     * Returns the value an incoming reference to a related element holds for the attribute it's matched by, such as
     * the `uid` of `['uid' => '…', 'slug' => 'about']`, or null if it holds none, which leaves it out.
     *
     * @param  array<array-key, mixed>  $reference
     */
    protected function importReferenceValue(array $reference, string $matchBy): mixed
    {
        $value = $reference[$matchBy] ?? null;

        if ($value === null || $value === '') {
            ImportLog::warning("A reference to an element without a $matchBy can’t be related by the “{$this->handle}” field, so it was skipped.");

            return null;
        }

        return $value;
    }

    /**
     * Looks up the elements an import’s values identify by an attribute, among those the field lets you select, and
     * returns their IDs in the order of the values. A value matching several elements gets the first live one, or else
     * the first one, by ID; a value matching none is left out and logged. An integer is already an ID, as a default's
     * are.
     *
     * @param  list<mixed>  $values
     * @return list<int>
     */
    private function importedElementIds(array $values, string $attribute, ?ElementInterface $rootOwner, BaseImporter $importer): array
    {
        $values = array_values(array_unique(array_filter(
            array_map(fn (mixed $value): int|string => is_int($value) ? $value : (is_scalar($value) ? trim((string) $value) : ''), $values),
            fn (int|string $value): bool => $value !== '',
        )));
        $wanted = array_values(array_filter($values, is_string(...)));

        if ($values === []) {
            return [];
        }

        $lookup = function (array $wanted) use ($attribute, $rootOwner): array {
            $ids = $this->selectableElementIds($wanted, $attribute, $rootOwner, live: true);
            $missing = array_values(array_filter($wanted, fn (string $value): bool => ! isset($ids[mb_strtolower($value)])));

            // values without a live match fall back to elements in any status, as the element selector offers them too
            if ($missing !== []) {
                $ids += $this->selectableElementIds($missing, $attribute, $rootOwner, live: false);
            }

            return $ids;
        };

        // the same values are looked up again for each item; a selection condition can depend on the item, though
        $ids = match (true) {
            $wanted === [] => [],
            $this->getSelectionCondition() !== null => $lookup($wanted),
            default => ImportLookups::remember($importer, implode('|', [
                $this->uid ?? spl_object_id($this),
                $attribute,
                Json::encode($this->importSourceKeys($rootOwner)),
                $this->targetSiteId($rootOwner),
            ]), $wanted, $lookup),
        };

        $elementIds = [];

        foreach ($values as $value) {
            if (is_int($value)) {
                $elementIds[] = $value;

                continue;
            }

            $id = $ids[mb_strtolower($value)] ?? null;

            if ($id === null) {
                ImportLog::warning("No element with the $attribute “{$value}” can be related by the “{$this->handle}” field, so it was skipped.");

                continue;
            }

            $elementIds[] = $id;
        }

        return array_values(array_unique($elementIds));
    }

    /**
     * Returns the lowest ID of the selectable elements whose attribute matches each value, keyed by lowercased value.
     *
     * Elements are queried as the field’s element selector lists them: from the field’s input sources, with its
     * selection condition and criteria, in its target site, as canonical elements and unpublished drafts.
     *
     * @param  list<string>  $values
     * @return array<string, int>
     */
    private function selectableElementIds(array $values, string $attribute, ?ElementInterface $rootOwner, bool $live): array
    {
        $elementType = static::elementType();
        $elementIndexes = app(ElementIndexes::class);
        $condition = $this->getSelectionCondition();

        if ($condition instanceof ElementCondition) {
            $condition->forQuery = true;
            $condition->referenceElement = $rootOwner;
        }

        $ids = [];

        foreach ($this->importSources($rootOwner) as $source) {
            $query = $elementIndexes->buildQueryState(
                elementType: $elementType,
                source: $source,
                condition: $condition,
                baseCriteria: [
                    ...$elementIndexes->baseCriteria($elementType),
                    ...$this->importLookupCriteria(),
                    'siteId' => $this->targetSiteId($rootOwner),
                ],
            )['query'];

            if (! $live) {
                $query->status(null);
            }

            // the leading `or` keeps a value such as “and” from being read as the list's glue; commas are only
            // special in a string param, so their escaping (which an array keeps) is undone
            $param = ['or', ...array_map(fn (string $value): string => str_replace('\\,', ',', Query::escapeParam($value)), $values)];

            // the uid param is case-sensitive on PostgreSQL
            $query = $attribute === 'uid'
                ? $query->whereParam('elements.uid', $param, caseInsensitive: true)
                : $query->{$attribute}($param);

            $elements = $query
                ->reorder()
                ->orderBy('elements.id')
                ->all();

            foreach ($elements as $element) {
                $key = mb_strtolower((string) $element->{$attribute});

                if (! isset($ids[$key]) || $element->id < $ids[$key]) {
                    $ids[$key] = $element->id;
                }
            }
        }

        return $ids;
    }

    /**
     * Returns the keys of the sources an import can relate elements from: those the field is configured with.
     *
     * Unlike `getInputSources()`, they aren't narrowed to what the current user may view, as an import usually runs
     * without one (in a queue job or from the CLI); who may create and run import plans is decided by their own
     * permissions.
     *
     * @return list<string|null>|string|null
     */
    protected function importSourceKeys(?ElementInterface $rootOwner): array|string|null
    {
        return $this->allowMultipleSources ? $this->sources : [$this->source];
    }

    /**
     * Returns the criteria, beyond each source’s own, that an import’s lookup of related elements applies.
     *
     * @return array<string, mixed>
     */
    protected function importLookupCriteria(): array
    {
        return $this->getInputSelectionCriteria();
    }

    /**
     * Returns the sources the field is configured with, which an import can relate elements from.
     *
     * @return list<array<string, mixed>>
     */
    private function importSources(?ElementInterface $rootOwner): array
    {
        $elementType = static::elementType();
        $sourceKeys = $this->importSourceKeys($rootOwner);

        if ($sourceKeys === '*' || $sourceKeys === null) {
            // the user's temporary uploads aren't part of what an import can relate
            return ElementSources::getSources($elementType, ElementSources::CONTEXT_FIELD)
                ->filter(fn (array $source): bool => isset($source['key']) && $source['key'] !== 'temp')
                ->values()
                ->all();
        }

        return array_values(array_filter(array_map(
            fn (?string $key) => $key !== null ? ElementSources::findSource($elementType, $key, ElementSources::CONTEXT_FIELD) : null,
            (array) $sourceKeys,
        )));
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->maintainHierarchy) {
            // Enforce the “Maintain hierarchy” and “Branch Limit” settings
            $value = $this->normalizeValueForInput($value, $element);

            return array_map(fn (ElementInterface $element): ?int => $element->id, $value);
        }

        /** @var ElementQueryInterface|ElementCollection<int, ElementInterface> $value */
        if ($value instanceof ElementCollection) {
            return $value->ids()->all();
        }

        return $this->_all($value, $element)->ids();
    }

    public function getElementConditionRuleType(): array|string
    {
        return RelationalFieldConditionRule::class;
    }

    #[Override]
    public function modifyElementIndexQuery(ElementQueryInterface $query): void
    {
        $criteria = [
            'drafts' => null,
            'status' => null,
        ];

        if (! $this->targetSiteId) {
            $criteria['siteId'] = '*';
            $criteria['unique'] = true;
            // Just to be safe...
            /** @var ElementQuery<ElementInterface> $query */
            if (is_numeric($query->siteId)) {
                $criteria['preferSites'] = [$query->siteId];
            }
        }

        $query->andWith([$this->handle, $criteria]);
    }

    #[Override]
    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        return $this->_inputHtml($value, $element, $inline, false);
    }

    private function _inputHtml(mixed $value, ?ElementInterface $element, bool $inline, bool $static): string
    {
        $value = $this->normalizeValueForInput($value, $element, $initialValue);

        /** @var ElementInterface[] $value */
        $variables = $this->inputTemplateVariables($value, $element);

        if ($inline && ! in_array($variables['viewMode'], [self::VIEW_MODE_LIST_INLINE, self::VIEW_MODE_THUMBS])) {
            $variables['viewMode'] = self::VIEW_MODE_LIST_INLINE;
        }

        if ($static) {
            $variables['disabled'] = true;
            $variables['allowAdd'] = false;

            return FormFields::elementSelectHtml($variables);
        }

        if ($initialValue !== null) {
            // make sure the field gets updated on save, even if it hasn't changed
            DeltaRegistry::setInitialValue($this->handle, $initialValue);
        }

        return $this->elementSelectHtml($variables);
    }

    /**
     * Renders the editable input from {@see inputTemplateVariables()}.
     *
     * @param  array<string, mixed>  $variables
     */
    protected function elementSelectHtml(array $variables): string
    {
        if (isset(get_object_vars($this)['inputTemplate'])) {
            throw new LogicException(sprintf(
                '%s sets $inputTemplate, which only craftcms/yii2-adapter supports. Override elementSelectHtml() to customize the input instead.',
                static::class,
            ));
        }

        return FormFields::elementSelectHtml($variables);
    }

    /**
     * @param  ElementQueryInterface|ElementCollection<int, ElementInterface>  $value
     * @param  array<int|null>|null  $initialValue
     * @return ElementInterface[]
     */
    private function normalizeValueForInput(
        mixed $value,
        ?ElementInterface $element,
        ?array &$initialValue = null,
    ): array {
        if ($element !== null && $element->hasEagerLoadedElements($this->handle)) {
            $value = $element->getEagerLoadedElements($this->handle)->all();
        } elseif ($value instanceof ElementCollection) {
            $value = $value->all();
        } else {
            $value = $this->_all($value, $element)->all();
        }

        if ($this->maintainHierarchy) {
            $initialValue = array_map(fn (ElementInterface $element): ?int => $element->id, $value);
            // Fill in any gaps
            app(Structures::class)->fillGapsInElements($value);
            // Enforce the branch limit
            if ($this->branchLimit) {
                app(Structures::class)->applyBranchLimitToElements($value, $this->branchLimit);
            }

            if (count($initialValue) === count($value)) {
                $initialValue = null;
            }
        }

        return $value;
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        /** @var ElementQuery<ElementInterface>|ElementCollection<int, ElementInterface> $value */
        $titles = [];

        if ($value instanceof ElementCollection) {
            $value = $value->all();
        } else {
            $value = $this->_all($value, $element)->all();
        }

        foreach ($value as $relatedElement) {
            $titles[] = (string) $relatedElement;
        }

        return parent::searchKeywords($titles, $element);
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        /** @var ElementQueryInterface|ElementCollection<int, ElementInterface> $value */
        if ($value instanceof ElementQueryInterface) {
            $value = ElementCollection::make($this->_all($value, $element)->all());
        } else {
            // todo: come up with a way to get the normalized field value ignoring the eager-loaded value
            $rawValue = $element->getCustomFieldRawValue($this->handle);
            if (is_array($rawValue)) {
                $ids = array_flip($rawValue);
                $value = $value->filter(fn (ElementInterface $element): bool => isset($ids[$element->id]));
            }
        }

        return $this->previewHtml($value);
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        $mockup = new (static::elementType());
        $mockup->title = t('Related {type} Title', ['type' => $mockup->displayName()]);

        return app(ElementHtml::class)->chipHtml($mockup);
    }

    /**
     * Returns the HTML that should be shown for this field in table and card views.
     *
     * @param  ElementCollection<int, ElementInterface>  $elements
     */
    protected function previewHtml(ElementCollection $elements): string
    {
        return app(PreviewHtml::class)->elementPreviewHtml($elements->all());
    }

    public function getThumbHtml(mixed $value, ElementInterface $element, int $size, ImageTransformMode $mode = ImageTransformMode::Fit): ?string
    {
        return $this->getThumb($value)?->getHtml($size, $mode);
    }

    /**
     * Returns the field’s thumbnail for a value: the first related element’s thumbnail.
     */
    public function getThumb(mixed $value): ?Thumb
    {
        /** @var ElementQueryInterface|ElementCollection<int, ElementInterface> $value */
        if ($value instanceof ElementQueryInterface) {
            $value = (clone $value)->eagerly(sprintf('%s-%s', preg_replace('/:+/', '-', __METHOD__), $this->id));
        }

        return $value->one()?->getThumb();
    }

    /**
     * Relation fields always map to a single element type, so this returns one
     * set of mappings rather than the list form the interface also allows.
     *
     * @param  ElementInterface[]  $sourceElements
     * @return array{
     *     elementType:class-string<ElementInterface>,
     *     map:list<array{source:int, target:int}>,
     *     criteria:array{siteId:int, orderBy?:string},
     * }|null|false
     */
    public function getEagerLoadingMap(array $sourceElements): array|null|false
    {
        $sourceSiteId = $sourceElements[0]->siteId;

        $map = [];
        $missingSourceElementIds = [];

        foreach ($sourceElements as $sourceElement) {
            $rawValue = $sourceElement->getCustomFieldRawValue($this->handle);
            if ($rawValue instanceof ElementQuery) {
                $rawValue = $rawValue->getWhereForColumn('elements.id')['values'] ?? null;
            }
            if (is_array($rawValue)) {
                foreach ($rawValue as $targetElementId) {
                    $map[] = ['source' => $sourceElement->id, 'target' => $targetElementId];
                }
            } elseif ($this->fetchRelationsFromDbTable($sourceElement)) {
                // The relation IDs aren't hardcoded yet and this is the first
                // instance of this field in the field layout, so fetch the relations
                // via the DB table
                $missingSourceElementIds[] = $sourceElement->id;
            }
        }

        // Are there any source elements that don't have hardcoded relation IDs yet?
        if (! empty($missingSourceElementIds)) {
            $missingMappingsQuery = DB::table(Table::RELATIONS)
                ->select(['sourceId as source', 'targetId as target'])
                ->where('fieldId', $this->id)
                ->whereIn('sourceId', $missingSourceElementIds)
                ->where(fn (Builder $query) => $query
                    ->where('sourceSiteId', $sourceSiteId)
                    ->orWhereNull('sourceSiteId'),
                )
                ->orderBy('sortOrder')
                ->get()
                ->map(fn (object $row): array => (array) $row)
                ->all();

            array_push($map, ...$missingMappingsQuery);
        }

        $criteria = [
            'siteId' => $this->targetSiteId($sourceElements[0]),
        ];

        if ($this->maintainHierarchy) {
            $criteria['orderBy'] = 'structureelements.lft';
        }

        return [
            'elementType' => static::elementType(),
            'map' => $map,
            'criteria' => $criteria,
        ];
    }

    #[Override]
    public function getContentGqlMutationArgumentType(): array
    {
        return [
            'name' => $this->handle,
            'type' => Type::listOf(Type::int()),
            'description' => $this->instructions,
        ];
    }

    /**
     * Returns the custom field arguments for the selected source(s).
     *
     * @return array<string, Type|InputObjectFieldConfig>
     */
    protected function gqlFieldArguments(): array
    {
        $fieldLayouts = [];
        $arguments = [];

        foreach ((array) $this->getInputSources() as $source) {
            $sourceFieldLayouts = ElementSources::getFieldLayoutsForSource(static::elementType(), $source);
            foreach ($sourceFieldLayouts as $fieldLayout) {
                $fieldLayouts[$fieldLayout->uid] = $fieldLayout;
            }
        }

        foreach ($fieldLayouts as $fieldLayout) {
            $arguments += Gql::getFieldLayoutArguments($fieldLayout);
        }

        return $arguments;
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function afterSave(bool $isNew): void
    {
        // If the propagation method just changed, resave all the elements
        if (isset($this->oldSettings)) {
            $oldLocalizeRelations = (bool) ($this->oldSettings['localizeRelations'] ?? false);
            if ($this->localizeRelations !== $oldLocalizeRelations) {
                dispatch(new LocalizeRelations($this->id));
            }
        }

        parent::afterSave($isNew);
    }

    public function localizeRelations(): bool
    {
        return $this->localizeRelations;
    }

    public function forceUpdateRelations(ElementInterface $element): bool
    {
        return $this->maintainHierarchy;
    }

    public function getRelationTargetIds(ElementInterface $element): array
    {
        /** @var ElementQuery<ElementInterface>|ElementCollection<int, ElementInterface> $value */
        $value = $element->getFieldValue($this->handle);

        // $value will be an element query and its $id will be set if we're saving new relations
        if ($value instanceof ElementCollection) {
            $targetIds = $value->map(fn (ElementInterface $element): ?int => $element->id)->all();
        } elseif (
            is_array($value->id) &&
            Arr::isNumeric($value->id)
        ) {
            $targetIds = $value->id;
        } elseif (
            $value instanceof ElementQuery &&
            ($where = $value->getWhereForColumn('elements.id')) !== null &&
            Arr::isNumeric($where['values'])
        ) {
            $targetIds = $where['values'] ?? [];
        } else {
            // just running $this->_all()->ids() will cause the query to get adjusted
            // see https://github.com/craftcms/cms/issues/14674 for details
            $targetIds = $this->_all($value, $element)
                ->get()
                ->pluck('id')
                ->all();
        }

        if ($this->maintainHierarchy) {
            $class = static::elementType();

            /** @var ElementInterface[] $structureElements */
            $structureElements = $class::find()
                ->id($targetIds)
                ->drafts(null)
                ->revisions(null)
                ->provisionalDrafts(null)
                ->status(null)
                ->site('*')
                ->unique()
                ->all();

            // Fill in any gaps
            app(Structures::class)->fillGapsInElements($structureElements);

            // Enforce the branch limit
            if ($this->branchLimit) {
                app(Structures::class)->applyBranchLimitToElements($structureElements, $this->branchLimit);
            }

            $targetIds = array_map(fn (ElementInterface $element): ?int => $element->id, $structureElements);
        }

        return $targetIds;
    }

    #[Override]
    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        // Skip if nothing changed, or the element is just propagating and we're not localizing relations
        if (
            ($element->duplicateOf || $element->isFieldDirty($this->handle) || $this->maintainHierarchy) &&
            (! $element->propagating || $this->localizeRelations)
        ) {
            if (! $this->localizeRelations && ElementHelper::shouldTrackChanges($element)) {
                // Mark the field as dirty across all of the element’s sites
                // (this is a little hacky but there’s not really a non-hacky alternative unfortunately.)
                $siteIds = array_map(
                    fn (array $siteInfo): int => $siteInfo['siteId'],
                    ElementHelper::supportedSitesForElement($element),
                );
                $siteIds = Arr::where($siteIds, fn ($siteId): bool => $siteId !== $element->siteId);
                if (! empty($siteIds)) {
                    $userId = craftAuth()->id();
                    $timestamp = Query::prepareDateForDb(now());

                    foreach ($siteIds as $siteId) {
                        DB::table(Table::CHANGEDFIELDS)
                            ->upsert([
                                'elementId' => $element->id,
                                'siteId' => $siteId,
                                'fieldId' => $this->id,
                                'layoutElementUid' => $this->layoutElement->uid,
                                'dateUpdated' => $timestamp,
                                'propagated' => $element->propagating,
                                'userId' => $userId,
                            ], ['elementId', 'siteId', 'fieldId', 'layoutElementUid']);
                    }
                }
            }
        }

        parent::afterElementSave($element, $isNew);
    }

    /**
     * Normalizes the available sources into select input options.
     *
     * @return list<array{label:string, value:string, data:array{'structure-id':int|null}}>
     */
    public function getSourceOptions(): array
    {
        return Collection::make($this->availableSources())
            ->map(fn ($s): array => [
                'label' => $s['label'] ?? '',
                'value' => $s['key'],
                'data' => [
                    'structure-id' => $s['structureId'] ?? null,
                ],
            ])
            ->sortBy(fn ($option) => $option['value'] === '*' ? 0 : $option['label'], SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    #[Override]
    public function useFieldset(): bool
    {
        return true;
    }

    /**
     * Returns an array of variables that should be passed to the input template.
     *
     * @param  ElementInterface[]|ElementQueryInterface|null  $value
     * @return array{
     *     jsClass:string|null,
     *     elementType:class-string<ElementInterface>,
     *     id:string,
     *     fieldId:int|null,
     *     storageKey:string,
     *     describedBy:string|null,
     *     labelId:string,
     *     name:string,
     *     elements:list<ElementInterface>,
     *     sources:array<array-key, string|null>|string|null,
     *     searchCriteria:array<string, mixed>|null,
     *     condition:ElementConditionInterface|null,
     *     referenceElement:ElementInterface|null,
     *     criteria:array<string, mixed>,
     *     showSiteMenu:bool|'auto',
     *     siteIds:list<int>|null,
     *     allowSelfRelations:bool,
     *     maintainHierarchy:bool,
     *     branchLimit:int|null,
     *     sourceElementId:int|null,
     *     disabledElementIds:list<int|null>,
     *     limit:int|null,
     *     defaultPlacement:string,
     *     viewMode:string,
     *     selectionLabel:string,
     *     sortable:bool,
     *     prevalidate:bool,
     *     modalSettings:array{defaultSiteId:int|null},
     * }
     */
    protected function inputTemplateVariables(
        array|ElementQueryInterface|null $value = null,
        ?ElementInterface $element = null,
    ): array {
        if ($value instanceof ElementQueryInterface) {
            $value = $value->eagerly()->all();
        } elseif (! is_array($value)) {
            $value = [];
        }

        app(Drafts::class)->loadProvisionalChanges($value);

        if ($this->validateRelatedElements && $element !== null) {
            // Pre-validate related elements
            foreach ($value as $target) {
                self::_validateRelatedElement($element, $target);
            }
        }

        $elementType = static::elementType();
        $selectionCriteria = $this->getInputSelectionCriteria();
        $selectionCriteria['siteId'] = $this->targetSiteId($element);

        $disabledElementIds = $this->disabledElementIds($element);

        $selectionCondition = $this->getSelectionCondition();
        if ($selectionCondition instanceof ElementCondition) {
            $selectionCondition->referenceElement = $element;
        }

        $sources = $this->getInputSources($element);
        $searchCriteria = $this->searchCriteria($element);

        $targetSiteId = $this->_targetSiteId();

        return [
            'jsClass' => $this->inputJsClass,
            'elementType' => $elementType,
            'id' => $this->getInputId(),
            'fieldId' => $this->id,
            'storageKey' => 'field.'.$this->id,
            'describedBy' => $this->describedBy,
            'labelId' => $this->getLabelId(),
            'name' => $this->handle,
            'elements' => $value,
            'sources' => $sources,
            'searchCriteria' => $searchCriteria,
            'condition' => $selectionCondition,
            'referenceElement' => $element,
            'criteria' => $selectionCriteria,
            'showSiteMenu' => ($this->targetSiteId || ! $this->showSiteMenu || ! static::canShowSiteMenu()) ? false : 'auto',
            'siteIds' => $targetSiteId ? [$targetSiteId] : null,
            'allowSelfRelations' => $this->allowSelfRelations,
            'maintainHierarchy' => $this->maintainHierarchy,
            'branchLimit' => $this->branchLimit,
            'sourceElementId' => ! empty($element->id) ? $element->id : null,
            'disabledElementIds' => $disabledElementIds,
            'limit' => $this->allowLimit ? $this->maxRelations : null,
            'defaultPlacement' => $this->defaultPlacement,
            'viewMode' => $this->viewMode(),
            'selectionLabel' => $this->selectionLabel ? t($this->selectionLabel, category: 'site') : static::defaultSelectionLabel(),
            'sortable' => $this->sortable && ! $this->maintainHierarchy,
            'prevalidate' => $this->validateRelatedElements,
            'modalSettings' => [
                'defaultSiteId' => $targetSiteId ?? $element->siteId ?? null,
            ],
        ];
    }

    /**
     * Returns the IDs of elements the field can’t relate to `$element`: the element itself and its owners, unless
     * self relations are allowed.
     *
     * @return list<int>
     */
    protected function disabledElementIds(?ElementInterface $element): array
    {
        $disabledElementIds = [];

        if (! $this->allowSelfRelations && $element) {
            if ($element->id) {
                $disabledElementIds[] = $element->getCanonicalId();
            }
            if ($element instanceof NestedElementInterface) {
                $el = $element;
                do {
                    try {
                        $el = $el->getOwner();
                        if ($el) {
                            $disabledElementIds[] = $el->getCanonicalId();
                        }
                    } catch (RuntimeException) {
                        break;
                    }
                } while ($el instanceof NestedElementInterface);
            }
        }

        return $disabledElementIds;
    }

    /**
     * Returns the criteria the search input finds elements with: its one source’s, with the field’s selection criteria
     * over them as the selector modal applies them, or `null` when it isn’t shown.
     *
     * @return array<string, mixed>|null
     */
    protected function searchCriteria(?ElementInterface $element): ?array
    {
        if (! $this->showSearchInput($element)) {
            return null;
        }

        $sources = $this->getInputSources($element);
        $sourceKey = is_array($sources) ? reset($sources) : $sources;

        if (! is_string($sourceKey)) {
            return null;
        }

        $source = ElementSources::findSource(static::elementType(), $sourceKey, ElementSources::CONTEXT_FIELD);

        return empty($source['criteria']) ? null : [...$source['criteria'], ...$this->getInputSelectionCriteria()];
    }

    /**
     * Returns whether the search input should be shown.
     */
    protected function showSearchInput(?ElementInterface $element): bool
    {
        if (! $this->showSearchInput) {
            return false;
        }

        if (! $this->allowMultipleSources) {
            return true;
        }

        if ($this->sources === '*') {
            return false;
        }

        $sources = $this->getInputSources($element);

        return is_array($sources) && count($sources) === 1;
    }

    /**
     * Returns an array of the source keys the field should be able to select elements from.
     *
     * @return array<array-key, string|null>|string|null
     */
    public function getInputSources(?ElementInterface $element = null): array|string|null
    {
        if ($this->allowMultipleSources) {
            return $this->sources;
        }

        return [$this->source];
    }

    /**
     * Returns any additional criteria parameters limiting which elements the field should be able to select.
     *
     * @return array<string, mixed>
     */
    public function getInputSelectionCriteria(): array
    {
        event($event = new ElementCriteriaResolving(field: $this));

        return $event->criteria;
    }

    /**
     * Returns the element condition that should be used to determine which elements are selectable by the field.
     */
    public function getSelectionCondition(): ?ElementConditionInterface
    {
        if ($this->_selectionCondition !== null && ! $this->_selectionCondition instanceof ConditionInterface) {
            /** @var ElementConditionInterface $condition */
            $condition = Conditions::createCondition($this->_selectionCondition);
            if (! empty($condition->getConditionRules()->getRules())) {
                $this->_selectionCondition = $condition;
            } else {
                $this->_selectionCondition = null;
            }
        }

        return $this->_selectionCondition;
    }

    /**
     * Sets the element condition that should be used to determine which elements are selectable by the field.
     *
     * @param  ElementConditionInterface|string|array|null  $condition
     *
     * @phpstan-param ElementConditionInterface|string|array{class:string}|null $condition
     */
    public function setSelectionCondition(mixed $condition): void
    {
        if ($condition instanceof ConditionInterface && ! $condition->getConditionRules()->getRules()) {
            $condition = null;
        }

        // Don't instantiate it unless we actually end up needing it.
        // Avoids an infinite recursion bug (ElementCondition::selectableConditionRules() => getAllFields() => setSelectionCondition() => ...)
        $this->_selectionCondition = $condition;
    }

    /**
     * Creates an element condition that should be used to determine which elements are selectable by the field.
     *
     * The condition’s `queryParams` property should be set to any element query params that are already covered by other field settings.
     */
    protected function createSelectionCondition(): ?ElementConditionInterface
    {
        return null;
    }

    /**
     * Returns whether the field is configured with a selection condition.
     */
    protected function hasSelectionCondition(): bool
    {
        return isset($this->_selectionCondition);
    }

    /**
     * Returns the site ID that target elements should have.
     */
    protected function targetSiteId(?ElementInterface $element = null): int
    {
        $targetSiteId = $this->_targetSiteId();
        if ($targetSiteId) {
            return $targetSiteId;
        }

        if ($element !== null && $element::isLocalized()) {
            return $element->siteId;
        }

        return Sites::getCurrentSite()->id;
    }

    private function _targetSiteId(): ?int
    {
        if ($this->targetSiteId && Sites::isMultiSite()) {
            try {
                return Sites::getSiteByUid($this->targetSiteId)->id;
            } catch (SiteNotFoundException $exception) {
                Log::warning($exception->getMessage(), [__METHOD__]);
            }
        }

        return null;
    }

    /**
     * Returns the field’s supported view modes.
     *
     * @return array<string, string>
     */
    protected function supportedViewModes(): array
    {
        $viewModes = [
            self::VIEW_MODE_LIST => t('List'),
            self::VIEW_MODE_LIST_INLINE => t('Inline list'),
        ];

        if ($this->allowLargeThumbsView) {
            $viewModes[self::VIEW_MODE_THUMBS] = t('Thumbs');
        }

        $viewModes[self::VIEW_MODE_CARDS] = t('Cards');
        $viewModes[self::VIEW_MODE_CARDS_GRID] = t('Card grid');

        return $viewModes;
    }

    /**
     * Returns the field’s current view mode.
     */
    protected function viewMode(): string
    {
        $supportedViewModes = $this->supportedViewModes();
        $viewMode = $this->viewMode;

        if ($viewMode && isset($supportedViewModes[$viewMode])) {
            return $viewMode;
        }

        return self::VIEW_MODE_LIST;
    }

    /**
     * Returns the sources that should be available to choose from within the field's settings
     *
     * @return list<array{key:string, label:string, structureId?:int}>
     */
    protected function availableSources(): array
    {
        return ElementSources::getSources(static::elementType(), ElementSources::CONTEXT_MODAL)
            ->where('type', '!=', ElementSources::TYPE_HEADING)
            ->values()
            ->all();
    }

    /**
     * Returns a clone of the element query value, prepped to include disabled and cross-site elements.
     */
    private function _all(ElementQueryInterface $query, ?ElementInterface $element = null): ElementQueryInterface
    {
        $clone = (clone $query)
            ->drafts(null)
            ->status(null)
            ->site('*')
            ->limit(null)
            ->unique()
            ->eagerly(false);

        if ($element !== null) {
            $clone->preferSites([$this->targetSiteId($element)]);
        }

        return $clone;
    }
}
