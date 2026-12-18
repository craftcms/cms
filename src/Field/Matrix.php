<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Components\ActionMenu as ActionMenuComponent;
use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Data\ElementSiteSettings;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Enums\ElementIndexViewMode;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Jobs\ApplyNewPropagationMethod;
use CraftCms\Cms\Element\Jobs\ResaveElements;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Field\Concerns\ImportableElementContainerField;
use CraftCms\Cms\Field\Conditions\EmptyFieldConditionRule;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\ImportableElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Events\EntryTypesForFieldResolving;
use CraftCms\Cms\Field\Exceptions\InvalidFieldException;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Gql\Arguments\Elements\Entry as EntryArguments;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentFieldInterface;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentInterface;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\Gql\Types\Generators\EntryType as EntryTypeGenerator;
use CraftCms\Cms\Gql\Types\Input\Matrix as MatrixInputType;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Route\ElementRoute;
use CraftCms\Cms\Route\RouteDestination;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Gql;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\GroupedEntryTypeManager;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\NestedElementBlocks;
use CraftCms\Cms\Ui\Controls\NestedElements;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Validation\Rules\ElementRouteRule;
use CraftCms\Cms\Validation\Rules\UriFormatRule;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use LogicException;
use Override;
use RuntimeException;
use Tpetry\QueryExpressions\Language\Alias;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Matrix field type
 *
 * @phpstan-import-type ArgumentConfig from \GraphQL\Type\Definition\Argument
 * @phpstan-import-type InputObjectFieldConfig from \GraphQL\Type\Definition\InputObjectField
 *
 * @phpstan-type SerializedEntryData array{type?:string,title?:string|null,slug?:string|null,uid?:string|null,enabled?:bool|int|string,enabledForSite?:bool|int|string,collapsed?:bool|int|string,fresh?:bool|int|string,fields?:array<string,mixed>}
 * @phpstan-type SerializedEntries array<int|string,SerializedEntryData>
 *
 * @since 6.0.0
 */
class Matrix extends Field implements EagerLoadingFieldInterface, ElementContainerFieldInterface, GqlInlineFragmentFieldInterface, ImportableElementContainerFieldInterface, MergeableFieldInterface
{
    use ImportableElementContainerField;

    public const string VIEW_MODE_CARDS = 'cards';

    public const string VIEW_MODE_CARDS_GRID = 'cards-grid';

    public const string VIEW_MODE_BLOCKS = 'blocks';

    public const string VIEW_MODE_INDEX = 'index';

    #[Override]
    public static function displayName(): string
    {
        return t('Matrix');
    }

    #[Override]
    public static function icon(): string
    {
        return 'binary';
    }

    #[Override]
    public static function supportedTranslationMethods(): array
    {
        // Don't ever automatically propagate values to other sites.
        return [
            TranslationMethod::Site,
        ];
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%1$s<\\%3$s>|\\%2$s<int, \\%3$s>', EntryQuery::class, ElementCollection::class, Entry::class);
    }

    #[Override]
    public static function dbType(): array|string|null
    {
        return null;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        /** @var self $field */
        $field = reset($instances);
        $ns = $field->handle.'_'.Str::random(5);

        $exists = DB::table(Table::ENTRIES, "entries_$ns")
            ->join(Table::ELEMENTS." as elements_$ns", "elements_$ns.id", '=', "entries_$ns.id")
            ->join(Table::ELEMENTS_OWNERS." as elements_owners_$ns", "elements_owners_$ns.elementId", '=', "elements_$ns.id")
            ->where("entries_$ns.fieldId", $field->id)
            ->where("elements_$ns.enabled", true)
            ->whereNull("elements_$ns.dateDeleted")
            ->whereColumn("elements_owners_$ns.ownerId", 'elements.id');

        // GraphQL arguments and params like `[':notempty:']` arrive as one-item lists
        if (is_array($value) && count($value) === 1) {
            $value = reset($value);
        }

        if ($value === 'not :empty:') {
            $value = ':notempty:';
        }

        if ($value === ':empty:') {
            $query->whereNotExists($exists);

            return;
        }

        if ($value !== ':notempty:') {
            $ids = $value;
            if (! is_array($ids)) {
                $ids = is_string($ids) ? str($ids)->explode(',')->all() : [$ids];
            }

            $ids = array_map(fn ($id): ?int => $id instanceof Entry ? $id->id : (int) $id, $ids);

            $exists->whereIn("entries_$ns.id", $ids);
        }

        $query->whereExists($exists);
    }

    /**
     * Returns the “Default Table Columns” options for the given entry types.
     *
     * @param  EntryType[]  $entryTypes
     * @return list<array{label:string,value:string}>
     */
    public static function defaultTableColumnOptions(array $entryTypes): array
    {
        $fieldLayouts = array_map(fn (EntryType $entryType): FieldLayout => $entryType->getFieldLayout(), $entryTypes);
        $tableColumns = array_merge(
            ElementSources::getAvailableTableAttributes(Entry::class)->all(),
            ElementSources::getTableAttributesForFieldLayouts(collect($fieldLayouts))->all(),
        );

        $options = [];
        foreach ($tableColumns as $attribute => $column) {
            $options[] = ['label' => $column['label'], 'value' => $attribute];
        }

        return $options;
    }

    public ?int $minEntries = null;

    public ?int $maxEntries = null;

    public bool $enableVersioning = false;

    /**
     * @var string The view mode
     *
     * @phpstan-var self::VIEW_MODE_*
     */
    public string $viewMode = self::VIEW_MODE_CARDS;

    /**
     * @var bool Include table view in element indexes
     */
    public bool $includeTableView = false;

    /**
     * @var string[] The default table columns to show in table view
     */
    public array $defaultTableColumns = [];

    /**
     * @var string The default view mode that should be used
     *             if the field's view mode is set to element index and has "Include Table View" turned on.
     */
    public string $defaultIndexViewMode = 'cards';

    /**
     * @var int|null The total entries to display per page within element indexes
     */
    public ?int $pageSize = null;

    /**
     * @var string|null The “New entry” button label.
     */
    public ?string $createButtonLabel = null;

    /**
     * @var PropagationMethod Propagation method
     *
     * This will be set to one of the following:
     *
     * - [[PropagationMethod::None]] – Only save entries in the site they were created in
     * - [[PropagationMethod::SiteGroup]] – Save entries to other sites in the same site group
     * - [[PropagationMethod::Language]] – Save entries to other sites with the same language
     * - [[PropagationMethod::Custom]] – Save entries to other sites based on a custom [[$propagationKeyFormat|propagation key format]]
     * - [[PropagationMethod::All]] – Save entries to all sites supported by the owner element
     */
    public PropagationMethod $propagationMethod = PropagationMethod::All;

    /**
     * @var string|null The field’s propagation key format, if [[propagationMethod]] is `custom`
     */
    public ?string $propagationKeyFormat = null;

    /**
     * @var array<string,array{uriFormat?:string|null,template?:string|null,route?:string|null,errors?:array<string,list<string>>}> Site settings
     */
    public array $siteSettings = [];

    /**
     * @var EntryType[] The field’s available entry types
     *
     * @see getEntryTypes()
     * @see setEntryTypes()
     */
    private array $_entryTypes = [];

    /**
     * @see entryManager()
     */
    private NestedElementManager $_entryManager;

    /**
     * Owners' entry counts while {@see nestedEntriesControl()} renders, keyed by field, owner, and site IDs.
     *
     * Static, as nested entries' permission checks get their own instances of the field.
     *
     * @var array<string, int>|null
     */
    private static ?array $renderingTotalEntries = null;

    public function __construct($config = [])
    {
        // Config normalization
        unset($config['contentTable']);

        if (array_key_exists('localizeBlocks', $config)) {
            $config['propagationMethod'] = $config['localizeBlocks'] ? 'none' : 'all';
            unset($config['localizeBlocks']);
        }

        if (isset($config['entryTypes']) && $config['entryTypes'] === '') {
            $config['entryTypes'] = [];
        }

        if (array_key_exists('minBlocks', $config)) {
            $config['minEntries'] = Arr::pull($config, 'minBlocks');
        }
        if (array_key_exists('maxBlocks', $config)) {
            $config['maxEntries'] = Arr::pull($config, 'maxBlocks');
        }
        if (isset($config['siteSettings']) && is_array($config['siteSettings'])) {
            foreach ($config['siteSettings'] as &$siteSettings) {
                if (is_array($siteSettings)) {
                    unset($siteSettings['heading']);
                    if (array_key_exists('destination', $siteSettings)) {
                        $settings = new ElementSiteSettings;
                        $settings->applyForm($siteSettings);
                        unset($siteSettings['destination']);
                        $siteSettings = [
                            ...$siteSettings,
                            ...Arr::only($settings->toArray(), ['template', 'route']),
                        ];
                    }
                    if (! empty($siteSettings['route'])) {
                        $siteSettings['route'] = RouteDestination::normalize($siteSettings['route']);
                        $siteSettings['template'] = null;
                    }
                }
            }
            unset($siteSettings);
        }

        parent::__construct($config);

        foreach ($this->siteSettings as &$siteSettings) {
            if (($siteSettings['uriFormat'] ?? null) === '') {
                unset($siteSettings['uriFormat']);
            }
            if (($siteSettings['template'] ?? null) === '') {
                unset($siteSettings['template']);
            }
            if (empty($siteSettings['route'])) {
                unset($siteSettings['route']);
            }
        }

        if ($this->viewMode === self::VIEW_MODE_BLOCKS) {
            $this->includeTableView = false;
            $this->pageSize = null;
        }

        if (! $this->includeTableView) {
            $this->defaultTableColumns = [];
        }

        if ($this->minEntries === 0) {
            $this->minEntries = null;
        }

        if ($this->maxEntries === 0) {
            $this->maxEntries = null;
        }
    }

    #[Override]
    public function settingsAttributes(): array
    {
        return Arr::except(parent::settingsAttributes(), 'localizeEntries');
    }

    #[Override]
    public function getSettings(): array
    {
        $settings = parent::getSettings();
        $settings['entryTypes'] = array_map(
            fn (EntryType $entryType): array => $entryType->getUsageConfig(),
            $this->_entryTypes,
        );

        return $settings;
    }

    #[Override]
    public function attributeLabels(): array
    {
        return array_merge(parent::attributeLabels(), [
            'siteSettings.*.uriFormat' => t('Entry URI Format'),
        ]);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'entryTypes' => ['array', 'min:1'],
            'siteSettings' => ['array'],
            'siteSettings.*.uriFormat' => ['nullable', new UriFormatRule],
            'siteSettings.*.template' => ['nullable', 'string', 'max:500'],
            'siteSettings.*.route' => ['nullable', 'string', 'max:500', new ElementRouteRule],
            'minEntries' => ['nullable', 'integer', 'min:0'],
            'maxEntries' => ['nullable', 'integer', 'min:0'],
            'viewMode' => Rule::in([
                self::VIEW_MODE_CARDS,
                self::VIEW_MODE_CARDS_GRID,
                self::VIEW_MODE_INDEX,
                self::VIEW_MODE_BLOCKS,
            ]),
        ]);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $objectTemplateTip = SelectOptions::getObjectTemplateTip();
        $ownerTemplateTriggers = SelectOptions::getObjectTemplateTextExpanderTriggers();
        $entryTemplateTriggers = SelectOptions::getObjectTemplateTextExpanderTriggers(
            Entry::class,
            array_map(fn (EntryType $entryType): FieldLayout => $entryType->getFieldLayout(), $this->_entryTypes),
        );
        $ui = Ui::make([
            UiField::make(t('Entry Types'))
                ->instructions(t('Choose the types of entries that can be created in this field.'))
                ->control(GroupedEntryTypeManager::make('entryTypes')
                    ->value(array_map(fn (EntryType $type): array => $type->getUsageConfig(), $this->_entryTypes))
                    ->reactive()),
        ]);

        if (Sites::isMultiSite()) {
            $ui->add(
                UiField::make(t('Propagation Method'))
                    ->instructions(t('Which sites should entries be saved to?'))
                    ->control(Choice::make('propagationMethod')->options([
                        ['label' => t('Only save entries to the site they were created in'), 'value' => PropagationMethod::None->value],
                        ['label' => t('Save entries to other sites in the same site group'), 'value' => PropagationMethod::SiteGroup->value],
                        ['label' => t('Save entries to other sites with the same language'), 'value' => PropagationMethod::Language->value],
                        ['label' => t('Save entries to all sites the owner element is saved in'), 'value' => PropagationMethod::All->value],
                        ['label' => t('Custom…'), 'value' => PropagationMethod::Custom->value],
                    ])->value($this->propagationMethod->value)),
                UiField::make(t('Propagation Key Format'))
                    ->instructions(t('Template that defines the field’s custom “propagation key” format. Entries will be saved to all sites that produce the same key.'))
                    ->control(Text::make('propagationKeyFormat')
                        ->monospace()
                        ->textExpanderTriggers($ownerTemplateTriggers)
                        ->value($this->propagationKeyFormat))
                    ->tip($objectTemplateTip),
            );
        }

        $siteSettings = [];
        foreach (Sites::getAllSites() as $site) {
            $settings = $this->siteSettingsForSite($site->uid)->toForm();
            $siteSettings[$site->uid] = [
                'heading' => t($site->getName(), category: 'site'),
                ...(Cms::config()->headlessMode ? Arr::only($settings, ['uriFormat']) : $settings),
            ];
        }
        // The URI and Route columns share the remaining width equally
        $uriWidth = Cms::config()->headlessMode ? [] : ['width' => '50%'];
        $siteColumns = [
            'heading' => ['heading' => t('Site'), 'type' => 'heading', 'class' => 'thin'],
            'uriFormat' => [
                'heading' => t('Entry URI Format'),
                'type' => 'singleline',
                'placeholder' => t('Leave blank if entries don’t have URLs'),
                'code' => true,
                'info' => $objectTemplateTip,
                'textExpanderTriggers' => $entryTemplateTriggers,
                ...$uriWidth,
            ],
        ];
        if (! Cms::config()->headlessMode) {
            $siteColumns['destination'] = [
                ...ElementSiteSettings::destinationColumn(Entry::class),
                'width' => '50%',
            ];
        }

        $indexViewModes = array_values(array_map(fn (array $viewMode): array => [
            'label' => $viewMode['title'],
            'value' => $viewMode['mode'],
        ], array_filter(Entry::indexViewModes(), fn (array $viewMode): bool => ! ($viewMode['structuresOnly'] ?? false))));

        $isIndex = $this->viewMode === self::VIEW_MODE_INDEX;

        return $ui->add(
            Group::make('matrix-site-settings', [
                UiField::make(t('Site Settings'))
                    ->instructions(t('Choose the site-specific settings for nested entries.'))
                    ->control(TableControl::make('siteSettings')->columns($siteColumns)->keyed()->value($siteSettings)),
            ])->dependsOn('settings.entryTypes'),
            UiField::make(t('Min {type}', ['type' => t('Entries')]))
                ->instructions(t('The minimum number of {type} the field is allowed to have.', ['type' => t('entries')]))
                ->control(Number::make('minEntries')->min(0)->value($this->minEntries)),
            UiField::make(t('Max {type}', ['type' => t('Entries')]))
                ->instructions(t('The maximum number of {type} the field is allowed to have.', ['type' => t('entries')]))
                ->control(Number::make('maxEntries')->min(0)->value($this->maxEntries)),
            UiField::make(t('Enable versioning for entries in this field'))
                ->control(Lightswitch::make('enableVersioning')->value($this->enableVersioning)),
            UiField::make(t('View Mode'))
                ->instructions(t('Choose how nested {type} should be presented to authors.', ['type' => t('entries')]))
                ->control(Choice::make('viewMode')
                    ->presentation(ChoicePresentation::Radios)
                    // Illustrated the way a relation field's view mode is, so the
                    // two settings screens read the same.
                    ->options(array_map(fn (array $mode): array => [
                        ...$mode,
                        'thumbnail' => Cp::viewModeThumbnail($mode['value']),
                    ], [
                        ['label' => t('Cards'), 'value' => self::VIEW_MODE_CARDS],
                        ['label' => t('Card grid'), 'value' => self::VIEW_MODE_CARDS_GRID],
                        ['label' => t('Blocks'), 'value' => self::VIEW_MODE_BLOCKS],
                        ['label' => t('Index'), 'value' => self::VIEW_MODE_INDEX],
                    ]))
                    ->value($this->viewMode)
                    ->reactive()),
            // Only the index view has a table to include, or pages to size — and
            // there are only columns to choose once that table is switched on.
            UiField::make(t('Include Table View'))
                ->instructions(t('Whether the element index should allow viewing nested {type} in a table.', ['type' => t('entries')]))
                ->control(Lightswitch::make('includeTableView')
                    ->value($this->includeTableView)
                    ->reactive())
                ->visible($isIndex),
            Group::make('matrix-table-columns', [
                UiField::make(t('Default Table Columns'))
                    ->instructions(t('Choose which table columns should be visible by default.'))
                    ->control(Choice::make('defaultTableColumns')
                        ->multiple()
                        ->options(self::defaultTableColumnOptions($this->_entryTypes))
                        ->value($this->defaultTableColumns))
                    ->visible($isIndex && $this->includeTableView),
            ])->dependsOn('settings.includeTableView'),
            UiField::make(t('Default View Mode'))
                ->control(Choice::make('defaultIndexViewMode')->options($indexViewModes)->value($this->defaultIndexViewMode)),
            UiField::make(t('{type} Per Page', ['type' => t('Entries')]))
                ->instructions(t('The total number of {type} to display per page within the element index.', ['type' => t('entries')]))
                ->control(Choice::make('pageSize')->options(array_map(fn (int $size): array => [
                    'label' => (string) $size,
                    'value' => $size,
                ], [10, 20, 50, 100]))->value($this->pageSize ?? 50))
                ->visible($isIndex),
            UiField::make(t('“New” Button Label'))
                ->instructions(t('The text label for the entry creation button.'))
                ->control(Text::make('createButtonLabel')->placeholder($this->defaultCreateButtonLabel())->value($this->createButtonLabel)),
        );
    }

    private function entryManager(): NestedElementManager
    {
        if (! isset($this->_entryManager)) {
            $this->_entryManager = new NestedElementManager(
                Entry::class,
                fn (ElementInterface $owner): EntryQuery => $this->createEntryQuery($owner),
                [
                    'field' => $this,
                    'criteria' => [
                        'fieldId' => $this->id,
                    ],
                    'propagationMethod' => $this->propagationMethod,
                    'propagationKeyFormat' => $this->propagationKeyFormat,
                ],
            );

        }

        return $this->_entryManager;
    }

    /**
     * Returns the available entry types.
     *
     * @return EntryType[]
     */
    public function getEntryTypes(): array
    {
        return $this->_entryTypes;
    }

    /**
     * Whether a type is configured on this field or supplied by its owner's creation choices.
     */
    public function isEntryTypeAvailableForOwner(int $entryTypeId, ElementInterface $owner): bool
    {
        if (in_array($entryTypeId, array_column($this->getEntryTypes(), 'id'), true)) {
            return true;
        }

        return in_array($entryTypeId, array_column($this->getEntryTypesForOwner($owner), 'id'), true);
    }

    /** @return list<EntryType> */
    public function getEntryTypesForOwner(ElementInterface $owner): array
    {
        return $this->getEntryTypesForField(
            $this->entriesForUi($owner->getFieldValue($this->handle)),
            $owner,
        );
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        if (in_array($this->viewMode, [self::VIEW_MODE_CARDS, self::VIEW_MODE_CARDS_GRID, self::VIEW_MODE_INDEX])) {
            return $this->nestedEntriesControl($context);
        }

        $entries = $this->entriesForUi($context->value);
        $creationTypes = $this->getEntryTypesForField($entries, $context->element);
        $entryTypes = collect([
            ...array_map(fn (Entry $entry): EntryType => $entry->getType(), $entries),
            ...$this->getEntryTypes(),
            ...$creationTypes,
        ])
            ->mapWithKeys(fn (EntryType $type): array => [$type->handle => [
                'label' => t($type->name, category: 'site'),
                'icon' => $type->icon !== null ? Icons::resolveIconData($type->icon) : null,
                'color' => $type->color?->value,
                'group' => $type->group,
            ]])
            ->all();
        $values = $uis = $sortOrder = $blocks = [];
        $identities = ElementHelper::nestedElementIdentities($entries);

        foreach ($entries as $index => $entry) {
            $uid = $identities[$index];
            $values[$uid] = [
                'type' => $entry->getType()->handle,
                'enabled' => $entry->enabled,
                'enabledForSite' => $entry->getEnabledForSite(),
                'collapsed' => $entry->collapsed,
            ];
            $blocks[$uid] = $this->blockPresentation($entry, $uid, $creationTypes);
            $scope = [...$context->resolvedPath(), 'entries', $uid];
            // The client already shows the fields of a saved block this request didn't post, so it gets a placeholder,
            // unless the scope the request asked for is that block or inside it.
            $uis[$uid] = $context->ui->reuseUnchanged &&
                $entry->id &&
                ! $entry->forceSave &&
                $entry->errors()->isEmpty() &&
                array_slice($context->ui->requiredScope, 0, count($scope)) !== $scope
                ? null
                : app(FieldLayoutCompiler::class)->ui(
                    $entry->getFieldLayout(),
                    $entry,
                    $context->ui->nested(
                        $scope,
                        $context->mode === ControlMode::Editable ? $context->ui->mode : $context->mode,
                    ),
                );
            $sortOrder[] = $uid;
        }

        return NestedElementBlocks::make($context->path)
            ->entryTypes($entryTypes)
            ->createEntryTypes(array_map(fn (EntryType $type): string => $type->handle, $creationTypes))
            ->elementType(Entry::class)
            ->blocks($blocks)
            ->create($this->createConfig($context->element, $creationTypes))
            ->uis($uis)
            ->siteName($this->localizedSiteName($context->element))
            ->siteId($context->element?->siteId)
            ->addLabel($this->createButtonLabel())
            ->minEntries($this->minEntries)
            ->maxEntries($this->maxEntries)
            ->value(['entries' => $values, 'sortOrder' => $sortOrder]);
    }

    /**
     * Moves the errors validation copied from invalid entries, keyed `handle[uid].attribute`, onto the controls their
     * blocks show them on.
     */
    #[Override]
    public function uiErrors(ElementInterface $element, array $errors): array
    {
        $entryErrors = [];
        $pattern = sprintf('/^%s\[([^\]]+)\]\.(.+)$/', preg_quote($this->handle, '/'));

        foreach ($errors as $key => $messages) {
            if (preg_match($pattern, (string) $key, $match)) {
                $entryErrors[$match[1]][$match[2]] = $messages;
                unset($errors[$key]);
            }
        }

        if ($entryErrors === []) {
            return $errors;
        }

        foreach ($this->inlineEntries($element) ?? [] as $identity => $entry) {
            if ($entry->uid !== null && isset($entryErrors[$entry->uid])) {
                $errors = $this->addNestedUiErrors($errors, $entry, $entryErrors[$entry->uid], "{$this->handle}.entries.{$identity}");
                unset($entryErrors[$entry->uid]);
            }
        }

        // Entries without a block, such as new ones posted without a UUID, show their errors on the field.
        foreach ($entryErrors as $messages) {
            $errors[$this->handle] = [...$errors[$this->handle] ?? [], ...array_merge(...array_values($messages))];
        }

        return $errors;
    }

    /**
     * Returns the entries the field shows inline with their own fields, indexed by the identity their blocks have in
     * the UI, or `null` if the field shows its entries as cards or in an element index.
     *
     * @return array<string, Entry>|null
     */
    public function inlineEntries(ElementInterface $element): ?array
    {
        if (in_array($this->viewMode, [self::VIEW_MODE_CARDS, self::VIEW_MODE_CARDS_GRID, self::VIEW_MODE_INDEX])) {
            return null;
        }

        $entries = $this->entriesForUi($element->getFieldValue($this->handle));

        return array_combine(ElementHelper::nestedElementIdentities($entries), $entries);
    }

    /** @return list<Entry> */
    private function entriesForUi(mixed $value): array
    {
        // Include disabled entries and in-memory values retained after validation.
        $entries = array_values(match (true) {
            $value instanceof ElementCollection => $value->all(),
            $value instanceof EntryQuery => $value->getResultOverride()
                ?? (clone $value)
                    ->drafts(null)
                    ->canonicalsOnly()
                    ->status(null)
                    ->limit(null)
                    // Its own alias, since validation eager-loads this field with other criteria, other fields can
                    // share its handle, and owners from other sites load their own entries.
                    ->eagerly($this->eagerLoadAlias('matrix-ui', $value))
                    ->all(),
            default => [],
        });

        foreach ($entries as $entry) {
            if (! $entry instanceof Entry) {
                throw new LogicException('Matrix Controls require Entry values.');
            }
        }

        return $entries;
    }

    /**
     * Everything about a block that isn't its value: what it's called, what it
     * looks like, what can be done to it, and who it is.
     *
     * Kept out of the value so it never posts back. `matrix/create-entry` hands
     * the same shape back for a block it has just minted, so a new block looks
     * like its neighbours right away rather than waiting for the next save.
     *
     * @param  list<EntryType>|null  $creationTypes
     * @return array<string, mixed>
     */
    public function blockPresentation(Entry $entry, string $uid, ?array $creationTypes = null): array
    {
        $entryType = $entry->getType();

        return [
            // What the block is called once it's folded up and its fields
            // aren't there to identify it. Empty for a block type with no
            // title or UI label format — there'd be nothing to say.
            'label' => $entry->getUiLabel(),
            'icon' => $entryType->icon !== null ? Icons::resolveIconData($entryType->icon) : null,
            // Drives `data-color`, which the CP's generated colorable rules
            // turn into the whole `--c-color-*` alias set — so the card and
            // everything in it takes the entry type's color for free.
            'color' => $entryType->color?->value,
            'actions' => $this->blockActions($entry, $uid, $creationTypes),
            'data' => $this->blockData($entry, $entryType),
            // Folded up, a block hides the fields its errors are attached
            // to, so the header says there are some. Craft 5 put an alert
            // icon on the block type for the same reason.
            'error' => $entry->errors()->isNotEmpty(),
        ];
    }

    /**
     * The block's identity, as `data-*` attributes on the block (`[data-matrix-block]`).
     *
     * Craft 5's `block.twig` wrote the same set. The CP's element clipboard reads
     * it back off the DOM — copy, paste and duplicate all need an element to
     * point at, and a block is keyed by its UID everywhere else.
     *
     * @return array<string, int|string>
     */
    private function blockData(Entry $entry, EntryType $entryType): array
    {
        return array_filter([
            // Not `id`: `data-id` is the block's UID, which is what both
            // renderers, the sort order and the posted value are all keyed by.
            'element-id' => $entry->isProvisionalDraft ? $entry->getCanonicalId() : $entry->id,
            // Matches the block to the same entry in another version, such as on the Compare screen.
            'canonical-id' => $entry->getCanonicalId(),
            'draft-id' => $entry->isProvisionalDraft ? null : $entry->draftId,
            'revision-id' => $entry->revisionId,
            'owner-id' => $entry->getOwnerId(),
            'site-id' => $entry->siteId,
            'field-id' => $entry->fieldId,
            'type-id' => $entryType->id,
            'type-name' => t($entryType->name, category: 'site'),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * What the browser posts to `matrix/create-entry` to have the server mint a
     * block. Null until the owner has an ID to hang one off — a nested block
     * inside an unsaved block, say, which has nothing to own it yet.
     *
     * @param  list<EntryType>  $creationTypes
     * @return array<string, mixed>|null
     */
    private function createConfig(?ElementInterface $element, array $creationTypes): ?array
    {
        if ($element?->id === null || $this->id === null) {
            return null;
        }

        return [
            'fieldId' => $this->id,
            'ownerId' => $element->id,
            'ownerElementType' => $element::class,
            'ownerIsDerivative' => $element->getIsDerivative(),
            'ownerIsInDerivativeTree' => ElementHelper::isDraftOrRevision($element),
            'ownerIsUnpublishedDraft' => $element->getIsUnpublishedDraft(),
            'ownerHasDrafts' => $element->getRootOwner()::hasDrafts(),
            'siteId' => $element->siteId,
            'entryTypeIds' => collect($creationTypes)
                ->mapWithKeys(fn (EntryType $type): array => [$type->handle => $type->id])
                ->all(),
        ];
    }

    /**
     * The items for one block's "⋮" menu.
     *
     * Built here rather than in either renderer so both stacks get the same menu,
     * and so the permission checks stay on the server. Behavior travels with each
     * item as a declarative `action` descriptor — the instance-local ones as a
     * `craft:matrix-block-action` event the owning Control listens for, scoped by
     * the invoking element (see `resources/js/modules/ui/nested-elements/NestedElementBlocksControl.vue`).
     *
     * @param  list<EntryType>|null  $creationTypes
     * @return list<array<string, mixed>>
     */
    private function blockActions(Entry $entry, string $uid, ?array $creationTypes = null): array
    {
        $blockAction = fn (string $action, array $detail = []): array => [
            'type' => 'event',
            'name' => 'craft:matrix-block-action',
            'detail' => ['action' => $action, 'uid' => $uid] + $detail,
        ];
        $currentUser = currentUserElement();
        $items = [
            [
                'icon' => 'down-left-and-up-right-to-center',
                'label' => t('Collapse'),
                'action' => $blockAction('collapse'),
                'hidden' => $entry->collapsed,
            ],
            [
                'icon' => 'up-right-and-down-left-from-center',
                'label' => t('Expand'),
                'action' => $blockAction('expand'),
                'hidden' => ! $entry->collapsed,
            ],
        ];

        $owner = $entry->getOwner();
        $siteName = $this->localizedSiteName($owner);

        if ($siteName === null) {
            $items[] = [
                'icon' => 'circle-dashed',
                'label' => t('Disable'),
                'action' => $blockAction('disable'),
                'hidden' => ! $entry->enabled,
            ];
            $items[] = [
                'icon' => 'circle',
                'label' => t('Enable'),
                'action' => $blockAction('enable'),
                'hidden' => $entry->enabled,
            ];
        } else {
            $items[] = [
                'icon' => 'circle-dashed',
                'label' => t('Disable for {site}', ['site' => $siteName]),
                'action' => $blockAction('disableForSite'),
                'hidden' => ! $entry->enabled || ! $entry->getEnabledForSite(),
            ];
            $items[] = [
                'icon' => 'circle',
                'label' => t('Enable for {site}', ['site' => $siteName]),
                'action' => $blockAction('enableForSite'),
                'hidden' => ! $entry->enabled || $entry->getEnabledForSite(),
            ];
            $items[] = [
                'icon' => 'circle-dashed',
                'label' => t('Disable globally'),
                'action' => $blockAction('disableGlobally'),
                'hidden' => ! $entry->enabled,
            ];
            $items[] = [
                'icon' => 'circle',
                'label' => t('Enable globally'),
                'action' => $blockAction('enableGlobally'),
                'hidden' => $entry->enabled,
            ];
        }

        if ($entry->id !== null) {
            $items[] = ['hr' => true];
            $items[] = [
                'type' => 'link',
                'icon' => 'external',
                'label' => t('Open in a new tab'),
                'url' => $entry->getCpEditUrl(),
                'target' => '_blank',
            ];
        }

        if ($currentUser?->isAdmin() && Cms::config()->allowAdminChanges) {
            $items[] = [
                'icon' => 'gear',
                'label' => t('Entry type settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:edit-entry-type',
                    'detail' => ['entryTypeId' => $entry->getType()->id],
                ],
            ];
        }

        $items[] = ['hr' => true];
        $items[] = [
            'icon' => 'trash',
            'label' => t('Delete'),
            'destructive' => true,
            'action' => $blockAction('delete'),
        ];

        if ($entry->id !== null) {
            $items[] = ['hr' => true];

            if (Gate::allows('duplicateAsDraft', $entry)) {
                $items[] = [
                    'icon' => 'clone',
                    'label' => t('Duplicate'),
                    'action' => $blockAction('duplicate'),
                ];
            }

            $items[] = [
                'icon' => 'clone-dashed',
                'color' => Color::Fuchsia,
                'label' => t('Copy'),
                'action' => $blockAction('copy'),
            ];
        }

        // Shown only once there's something on the clipboard that fits, which
        // only the browser knows — see `NestedElementBlocksControl.vue`.
        $items[] = [
            'icon' => 'duplicate',
            'color' => Color::Fuchsia,
            'label' => t('Paste {type} above', ['type' => Entry::lowerDisplayName()]),
            'action' => $blockAction('paste'),
            'hidden' => true,
        ];
        $items[] = ['hr' => true];

        $creationTypes ??= $this->getEntryTypesForOwner($owner);
        foreach ($creationTypes as $entryType) {
            $items[] = [
                'icon' => $entryType->icon ?? 'plus',
                'color' => $entryType->color,
                'label' => t('Add {type} above', ['type' => t($entryType->name, category: 'site')]),
                'action' => $blockAction('add', ['entryType' => $entryType->handle]),
            ];
        }

        return ActionMenuComponent::make()->menuItems($items)->getItems();
    }

    /**
     * Returns the available entry types for the given owner element.
     *
     * @param  Entry[]  $value
     * @return EntryType[]
     */
    public function getEntryTypesForField(array $value, ?ElementInterface $element): array
    {
        $entryTypes = $this->_entryTypes;

        event($event = new EntryTypesForFieldResolving(
            field: $this,
            entryTypes: $entryTypes,
            element: $element,
            value: $value,
        ));

        if (empty($event->entryTypes)) {
            throw new RuntimeException('At least one entry type is required.');
        }

        return array_values($event->entryTypes);
    }

    /**
     * Sets the available entry types.
     *
     * @param  array<EntryType|int|string|array{id?:int,uid?:string,name?:string,handle?:string}>  $entryTypes  The entry types
     */
    public function setEntryTypes(array $entryTypes): void
    {
        $entryTypesService = app(EntryTypes::class);
        $this->_entryTypes = array_values(array_filter(array_map(
            $entryTypesService->getEntryType(...),
            $entryTypes,
        )));
    }

    public function getFieldLayoutProviders(): array
    {
        return $this->_entryTypes;
    }

    private function siteSettingsForSite(string $siteUid): ElementSiteSettings
    {
        return new ElementSiteSettings(Arr::only($this->siteSettings[$siteUid] ?? [], ['uriFormat', 'template', 'route']));
    }

    public function getUriFormatForElement(NestedElementInterface $element): ?string
    {
        $site = $element->getSite();

        return $this->siteSettingsForSite($site->uid)->uriFormat;
    }

    public function getRouteForElement(NestedElementInterface $element): mixed
    {
        $site = $element->getSite();
        $settings = $this->siteSettingsForSite($site->uid);

        if ($destination = $settings->route) {
            return $element->previewing || $element->getStatus() === Entry::STATUS_LIVE
                ? new ElementRoute($destination)
                : null;
        }

        return [
            'templates/render', [
                'template' => $settings->template ?? '',
                'variables' => [
                    'entry' => $element,
                ],
            ],
        ];
    }

    /** @return list<int> */
    public function getSupportedSitesForElement(NestedElementInterface $element): array
    {
        try {
            $owner = $element->getOwner();
        } catch (RuntimeException) {
            $owner = $element->duplicateOf;
        }

        if (! $owner) {
            return [Sites::getPrimarySite()->id];
        }

        return $this->entryManager()->getSupportedSiteIds($owner);
    }

    public function canViewElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        return $owner && $user->can('view', $owner);
    }

    public function canSaveElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $owner) {
            return false;
        }

        if ($user->can('save', $owner)) {
            return true;
        }

        // Check all the owners. Maybe the user can save one of the other ones?
        if (! $owner->getIsRevision()) {
            foreach ($element->getOwners(['revisions' => false]) as $o) {
                if ($o->id !== $owner->id && $user->can('save', $o)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function canDuplicateElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $owner || ! $user->can('save', $owner)) {
            return false;
        }

        // Make sure we aren't hitting the Max Entries limit
        return ! $this->maxEntriesReached($owner);
    }

    public function canDeleteElement(NestedElementInterface $element, User $user): bool
    {
        $owner = $element->getOwner();

        if (! $owner || ! $user->can('save', $element->getOwner())) {
            return false;
        }

        return true;
    }

    public function canDeleteElementForSite(NestedElementInterface $element, User $user): bool
    {
        return false;
    }

    private function maxEntriesReached(ElementInterface $owner): bool
    {
        return
            $this->maxEntries &&
            $this->maxEntries <= $this->totalEntries($owner);
    }

    private function totalEntries(ElementInterface $owner): int
    {
        /** @var EntryQuery<Entry>|ElementCollection<int,Entry> $value */
        $value = $owner->getFieldValue($this->handle);

        if (! $value instanceof EntryQuery) {
            return $value->count();
        }

        $key = "$this->id:$owner->id:$owner->siteId";

        if (isset(self::$renderingTotalEntries[$key])) {
            return self::$renderingTotalEntries[$key];
        }

        $total = (clone $value)
            ->status(null)
            ->siteId($owner->siteId)
            ->getCountForPagination();

        if (self::$renderingTotalEntries !== null && $this->id && $owner->id) {
            self::$renderingTotalEntries[$key] = $total;
        }

        return $total;
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->_normalizeValueInternal($value, $element, false);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->_normalizeValueInternal($value, $element, true);
    }

    private function _normalizeValueInternal(mixed $value, ?ElementInterface $element, bool $fromRequest): mixed
    {
        if ($value instanceof ElementQueryInterface) {
            return $value;
        }

        $query = $this->createEntryQuery($element);

        // Set the initially matched elements if $value is already set, which is the case if there was a validation
        // error or we're loading an entry revision.
        // An empty POST value means every entry was removed. It arrives as
        // null rather than '' because of Laravel's ConvertEmptyStringsToNull
        // middleware — and delta ensures the value is only applied from the
        // request when the field was actually modified.
        if ($value === '' || ($fromRequest && $value === null)) {
            $query->setResultOverride([]);
        } elseif ($value === '*') {
            // preload the nested entries so NestedElementManager::saveNestedElements() doesn't resave them all
            $query->drafts(null)->savedDraftsOnly()->status(null)->limit(null);
            $query->setResultOverride($query->all());
        } elseif ($element && is_array($value)) {
            $query->setResultOverride($this->_createEntriesFromSerializedData($value, $element, $fromRequest));
        } elseif (request()->isPreview()) {
            $query->withProvisionalDrafts();
        }

        return $query;
    }

    /** @return EntryQuery<Entry> */
    private function createEntryQuery(?ElementInterface $owner): EntryQuery
    {
        $query = Entry::find();

        // Existing element?
        if ($owner && $owner->id) {
            $query
                ->owner($owner)
                ->excludeEagerLoadCriteria(['ownerId', 'primaryOwnerId']);

            // Clear out id=false if this query was populated previously
            if ($query->id === false) {
                $query->id = null;
            }

            // If the owner is a revision, allow revision entries to be returned as well
            if ($owner->getIsRevision()) {
                $query
                    ->revisions(null)
                    ->trashed(null);
            }

            // Prepare the query for lazy eager loading
            $query->prepForEagerLoading($this->handle, $owner);
        } else {
            $query->id = false;
        }

        $query
            ->fieldId($this->id)
            ->siteId($owner->siteId ?? null);

        return $query;
    }

    /** @return array<int|string,array{title:string|null,slug:string|null,type:string,enabled:bool,enabledForSite:bool|null,collapsed:bool,fields:array<string,mixed>}> */
    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): array
    {
        /** @var EntryQuery<Entry>|ElementCollection<int,Entry> $value */
        $serialized = [];
        $new = 0;

        foreach ($value->all() as $entry) {
            /** @var Entry $entry */
            $entryId = $entry->id ?? sprintf('new%s', ++$new);
            $serialized[$entryId] = [
                'title' => $entry->title,
                'slug' => $entry->slug,
                'type' => $entry->getType()->handle,
                'enabled' => $entry->enabled,
                'enabledForSite' => $entry->getEnabledForSite(),
                'collapsed' => $entry->collapsed,
                'fields' => $entry->getSerializedFieldValues(),
            ];
        }

        return $serialized;
    }

    /**
     * Exports the nested entries as a list in the flat shape Import reads: each with its entry type's handle, its
     * title, slug and enabled state, and its custom field values under `fields`.
     *
     * @return list<array{type:string,title:string|null,slug:string|null,enabled:bool,fields:array<string,mixed>}>
     */
    #[Override]
    public function serializeValueForExport(mixed $value, ElementInterface $element, array $settings = []): array
    {
        $mask = ExportColumn::sensitiveDataMask($settings);

        /** @var EntryQuery<Entry>|ElementCollection<int,Entry> $value */
        return array_map(fn (Entry $entry): array => ElementExportSource::maskAttributes($entry, [
            'type' => $entry->getType()->handle,
            'title' => $entry->title,
            'slug' => $entry->slug,
            'enabled' => $entry->enabled,
            'fields' => ElementExportSource::fieldValues($entry, $mask, ExportColumn::isCraftFormat($settings)),
        ], $mask), array_values($value->all()));
    }

    /** @return array<int|string,array{title:string|null,slug:string|null,type:string,enabled:bool,enabledForSite:bool|null,collapsed:bool,fields:array<string,mixed>}> */
    #[Override]
    public function serializeValueForDb(mixed $value, ElementInterface $element): array
    {
        /** @var EntryQuery<Entry>|ElementCollection<int,Entry> $value */
        $serialized = [];
        $new = 0;

        foreach ($value->all() as $entry) {
            /** @var Entry $entry */
            $entryId = $entry->id ?? sprintf('new%s', ++$new);
            $serialized[$entryId] = [
                'title' => $entry->title,
                'slug' => $entry->slug,
                'type' => $entry->getType()->handle,
                'enabled' => $entry->enabled,
                'enabledForSite' => $entry->getEnabledForSite(),
                'collapsed' => $entry->collapsed,
                'fields' => $entry->getSerializedFieldValuesForDb(),
            ];
        }

        return $serialized;
    }

    #[Override]
    public function copyValue(ElementInterface $from, ElementInterface $to): void
    {
        // We'll do it later from afterElementPropagate()
    }

    public function getElementConditionRuleType(): string
    {
        return EmptyFieldConditionRule::class;
    }

    #[Override]
    public function getIsTranslatable(?ElementInterface $element): bool
    {
        return $this->entryManager()->getIsTranslatable($element);
    }

    #[Override]
    public function getTranslationDescription(?ElementInterface $element): ?string
    {
        return $this->entryManager()->getTranslationDescription($element);
    }

    /** @return list<array<string,mixed>> */
    #[Override]
    protected function fieldLayoutActionMenuItems(FieldLayoutElementContext $context): array
    {
        $items = match (true) {
            $this->maxEntries === 1 => [],
            in_array($this->viewMode, [self::VIEW_MODE_CARDS, self::VIEW_MODE_CARDS_GRID]) => [$this->cardsCopyAction()],
            default => $this->blockViewActionMenuItems($context->element),
        };

        $parentItems = parent::fieldLayoutActionMenuItems($context);

        if (! empty($items) && ! empty($parentItems)) {
            return [
                ...$items,
                ['type' => 'hr'],
                ...$parentItems,
            ];
        }

        return [...$items, ...$parentItems];
    }

    /** @return array{id:string,icon:string,color:Color,label:string,showInChips:false,action:array<string,mixed>} */
    private function cardsCopyAction(): array
    {
        return $this->copyAction(
            Entry::pluralLowerDisplayName(),
            '.nested-element-cards .elements > li > .element[data-copyable], [data-nested-id] > craft-card[data-copyable]',
        );
    }

    /** @return list<array<string,mixed>> */
    private function blockViewActionMenuItems(?ElementInterface $owner = null): array
    {
        $items = [];
        $type = Entry::pluralLowerDisplayName();

        // Grouped by what they do — selecting, folding, enabling, copying — with a
        // separator between groups. Everything operates on the field's input, so
        // it's all excluded from chip menus, where the input may not be present
        // (e.g. the field layout designer's field-settings slideout).
        // Behavior travels with each item as a declarative action, handled by
        // the field action listeners in `resources/js/modules/fields`. The
        // listeners resolve the blocks from the invoking item's own field, so
        // no ID coordination between PHP and the Vue renderer is needed.
        // The input decides which items apply right now, what each says, and
        // hides the separators around a group with nothing left showing
        // (see `resources/js/modules/matrix/selection-menu.ts`).

        // Select
        $items[] = $this->selectionAction('select', 'check', t('Select all {type}', [
            'type' => $type,
        ]), hidden: false);
        $items[] = $this->selectionAction('deselect', 'xmark', t('Deselect all {type}', [
            'type' => $type,
        ]));
        $items[] = ['type' => 'hr'];

        // Expand/Collapse
        $items[] = [
            'id' => sprintf('expand-all-%s', mt_rand()),
            'icon' => 'expand',
            'label' => mb_ucfirst(t('Expand all blocks', [
                'type' => $type,
            ])),
            'showInChips' => false,
            'action' => [
                'type' => 'event',
                'name' => 'craft:matrix-toggle-all',
                'detail' => ['collapse' => false],
            ],
        ];
        $items[] = [
            'id' => sprintf('collapse-all-%s', mt_rand()),
            'icon' => 'collapse',
            'label' => mb_ucfirst(t('Collapse all blocks', [
                'type' => $type,
            ])),
            'showInChips' => false,
            'action' => [
                'type' => 'event',
                'name' => 'craft:matrix-toggle-all',
                'detail' => ['collapse' => true],
            ],
        ];
        $items[] = $this->selectionAction('collapse', 'collapse', t('Collapse selected blocks'));
        $items[] = ['type' => 'hr'];

        // Enable/Disable
        $siteName = $this->localizedSiteName($owner);
        if ($siteName === null) {
            $items[] = $this->selectionAction('disable', 'circle-dashed', t('Disable selected {type}', [
                'type' => $type,
            ]));
        } else {
            $items[] = $this->selectionAction('disableForSite', 'circle-dashed', t('Disable selected {type} for {site}', [
                'type' => $type,
                'site' => $siteName,
            ]), detail: ['site' => $siteName]);
            $items[] = $this->selectionAction('disableGlobally', 'circle-dashed', t('Disable selected {type} globally', [
                'type' => $type,
            ]));
        }
        $items[] = ['type' => 'hr'];

        // Copy
        $items[] = $this->copyAction($type, '[data-matrix-block]');

        return $items;
    }

    private function localizedSiteName(?ElementInterface $owner): ?string
    {
        if ($owner === null) {
            return null;
        }

        $siteIds = $this->entryManager()->getSupportedSiteIds($owner);

        return count($siteIds) > 1
            ? t($owner->getSite()->getName(), category: 'site')
            : null;
    }

    /** @return array{id:string,icon:string,color:Color,label:string,showInChips:false,action:array<string,mixed>} */
    private function copyAction(string $type, string $entrySelector): array
    {
        return [
            'id' => sprintf('action-copy-%s', mt_rand()),
            'icon' => 'clone-dashed',
            'color' => Color::Fuchsia,
            'label' => mb_ucfirst(t('Copy all {type}', [
                'type' => $type,
            ])),
            // Operates on the field's input, which isn't present where chips
            // render (e.g. the field layout designer's settings slideout)
            'showInChips' => false,
            'action' => [
                'type' => 'event',
                'name' => 'craft:copy-nested-elements',
                'detail' => [
                    'selector' => $entrySelector,
                    'elementType' => Entry::class,
                    'fieldId' => $this->id,
                    // What the input calls them when it relabels this for a selection
                    'type' => $type,
                ],
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $detail
     * @return array{id:string,icon:string,label:string,showInChips:false,hidden:bool,action:array<string,mixed>}
     */
    private function selectionAction(string $action, string $icon, string $label, bool $hidden = true, array $detail = []): array
    {
        return [
            'id' => sprintf('selection-%s-%s', $action, mt_rand()),
            'icon' => $icon,
            'label' => mb_ucfirst($label),
            // Operates on the field's input, like the items above
            'showInChips' => false,
            'hidden' => $hidden,
            'action' => [
                'type' => 'event',
                'name' => 'craft:matrix-selection-action',
                'detail' => [
                    'action' => $action,
                    'type' => Entry::pluralLowerDisplayName(),
                ] + $detail,
            ],
        ];
    }

    /** The Cards, Cards Grid, and Index view modes manage their entries outside the owner form. */
    private function nestedEntriesControl(FieldContext $context): NestedElements
    {
        $owner = $context->element;
        $editable = $context->mode === ControlMode::Editable
            && $context->ui->mode === ControlMode::Editable
            && ! ($owner?->getIsRevision() ?? false);

        // Previews show their entries as a list of cards, which fits side by side and shows which ones changed.
        $viewMode = $context->ui->preview ? self::VIEW_MODE_CARDS : $this->viewMode;

        // Every nested entry's permission checks ask whether the owner has reached Max Entries, and nothing adds entries
        // while they render, so the owner's entries are counted once.
        $totalEntries = self::$renderingTotalEntries;
        self::$renderingTotalEntries ??= [];

        try {
            return $this->entryManager()->uiControl(
                $context->path,
                $owner,
                $viewMode,
                $this->nestedElementManagerConfig($context->value, $owner, ! $editable, $viewMode),
            );
        } finally {
            self::$renderingTotalEntries = $totalEntries;
        }
    }

    /**
     * @param  EntryQuery<Entry>|ElementCollection<int,Entry>|null  $value
     * @return array<string, mixed>
     */
    private function nestedElementManagerConfig(EntryQuery|ElementCollection|null $value, ?ElementInterface $owner, bool $static, string $viewMode): array
    {
        if (Event::hasListeners(EntryTypesForFieldResolving::class)) {
            if ($owner?->hasEagerLoadedElements($this->handle)) {
                $value = $owner->getEagerLoadedElements($this->handle);
            }

            if ($value instanceof ElementCollection) {
                $value = $value->all();
            } elseif ($value instanceof EntryQuery) {
                $value = $value->getResultOverride() ?? (clone $value)
                    ->status(null)
                    ->limit(null)
                    ->all();
            }

            /** @var Entry[]|null $value */
            $entryTypes = $this->getEntryTypesForField($value ?? [], $owner);
        } else {
            $entryTypes = $this->_entryTypes;
        }

        $config = [
            'showInGrid' => $viewMode === self::VIEW_MODE_CARDS_GRID,
            'nestedActionEvents' => true,
            'prevalidate' => false,
            'static' => $static,
        ];

        if (! $static) {
            $config += [
                'selectable' => true,
                'sortable' => true,
                'canCreate' => true,
                'canPaste' => true,
                // A pasted entry is only allowed when its entry type belongs to
                // this field. Expressed as data the client checks natively,
                // rather than predicate source code the client would eval().
                'pasteableData' => [
                    'attribute' => 'entryTypeId',
                    'values' => array_map(fn (EntryType $entryType): ?int => $entryType->id, $entryTypes),
                ],
                'createAttributes' => array_map(fn (EntryType $entryType): array => [
                    'group' => $entryType->group,
                    'icon' => $entryType->icon,
                    'color' => $entryType->color,
                    'label' => t($entryType->name, category: 'site'),
                    'attributes' => [
                        'typeId' => $entryType->id,
                    ],
                ], $entryTypes),
                'createButtonLabel' => $this->createButtonLabel(),
                'minElements' => $this->minEntries,
                'maxElements' => $this->maxEntries,
            ];

            if ($owner?->errors()->has($this->handle)) {
                $config['prevalidate'] = true;
            }
        }

        if ($viewMode !== self::VIEW_MODE_INDEX) {
            return $config;
        }

        return $config + [
            'allowedViewModes' => array_filter([
                ElementIndexViewMode::Cards,
                $this->includeTableView ? ElementIndexViewMode::Table : null,
            ]),
            'showHeaderColumn' => Collection::make($entryTypes)->contains(fn (EntryType $entryType): bool => (
                $entryType->hasTitleField ||
                $entryType->titleFormat ||
                ($entryType->uiLabelFormat && $entryType->uiLabelFormat !== '{title}')
            )),
            'pageSize' => $this->pageSize ?? 50,
            'storageKey' => sprintf('field:%s', $this->uid),
            'defaultViewMode' => $this->defaultIndexViewMode,
            'defaultTableColumns' => array_map(fn (string $attribute): array => [$attribute], $this->defaultTableColumns),
            // field layouts are needed in the read-only (static) mode
            // so that you can choose to show columns representing the custom fields when using index view mode with table view
            'fieldLayouts' => array_map(fn (EntryType $entryType): FieldLayout => $entryType->getFieldLayout(), $entryTypes),
        ];
    }

    private function createButtonLabel(): string
    {
        if (isset($this->createButtonLabel)) {
            return t($this->createButtonLabel, category: 'site');
        }

        return $this->defaultCreateButtonLabel();
    }

    private function defaultCreateButtonLabel(): string
    {
        return t('New {type}', [
            'type' => Entry::lowerDisplayName(),
        ]);
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        if (! $element->ruleset->inScenarios(ElementRules::SCENARIO_ESSENTIALS, ElementRules::SCENARIO_DEFAULT, ElementRules::SCENARIO_LIVE)) {
            return [];
        }

        return [
            fn (
                string $attribute,
                EntryQuery|ElementCollection $value,
                Closure $fail,
                Validator $validator,
            ) => $this->validateEntries($element, $attribute, $value, $fail, $validator->getDisplayableAttribute($attribute)),
        ];
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        /** @var EntryQuery<Entry>|ElementCollection<int,Entry> $value */
        return $value->count() === 0;
    }

    /** @param EntryQuery<Entry> $query */
    private function eagerLoadAlias(string $purpose, EntryQuery $query): string
    {
        return sprintf('%s:%s:%s:%s', $purpose, $this->id, $this->handle, implode(',', (array) $query->siteId));
    }

    /** @param EntryQuery<Entry>|ElementCollection<int,Entry> $value */
    private function validateEntries(ElementInterface $element, string $attribute, EntryQuery|ElementCollection $value, Closure $fail, string $label): void
    {
        $new = 0;

        if ($value instanceof EntryQuery) {
            $override = $value->getResultOverride();
            /** @var Entry[] $entries */
            $entries = $override ?? (clone $value)
                ->drafts(null)
                ->savedDraftsOnly()
                ->status(null)
                ->limit(null)
                ->eagerly($this->eagerLoadAlias('matrix-validation', $value))
                ->all();

            // A draft only checks the entries this save writes, as `NestedElementManager::saveNestedElements()` decides
            // them. The rest haven't changed since they were saved.
            if (
                $override !== null &&
                empty($element->newSiteIds) &&
                $element->ruleset->getScenario() === ElementRules::SCENARIO_ESSENTIALS &&
                ElementHelper::isDraft($element)
            ) {
                $entries = array_values(array_filter($entries, fn (Entry $entry): bool => ! $entry->id || $entry->forceSave));
            }

            $invalidEntryIds = [];
            $scenario = $element->ruleset->getScenario();

            foreach ($entries as $entry) {
                // A new owner’s other sites start with its entries, which keep their own owner so validating them
                // doesn’t give them another site’s URI
                if ($entry->siteId === $element->siteId) {
                    $entry->setOwner($element);
                }

                if (! $entry->enabled) {
                    $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
                } else {
                    $entry->ruleset->useScenario($scenario);
                }

                if (! $entry->validate()) {
                    // we only want to show the nested entries errors when the matrix field is in blocks view mode;
                    if ($this->viewMode === self::VIEW_MODE_BLOCKS) {
                        $key = $entry->uid ?? sprintf('new%s', ++$new);
                        $element->addModelErrors($entry, sprintf('%s[%s]', $this->handle, $key));
                    }
                    $invalidEntryIds[] = $entry->id;
                }
            }

            if (! empty($invalidEntryIds)) {
                // Just in case the entries weren't already cached
                $value->setResultOverride($value->getResultOverride() ?? $entries);
                $element->addInvalidNestedElementIds($invalidEntryIds);

                if ($this->viewMode !== self::VIEW_MODE_BLOCKS) {
                    // in card/index modes, we want to show a top level error to let users know
                    // that there are validation errors in the nested entries
                    $fail(t('Validation errors found in {count, plural, =1{one nested entry} other{{count, spellout} nested entries}} within the *{fieldName}* field; please fix them.', [
                        'count' => count($invalidEntryIds),
                        'fieldName' => $this->getUiLabel(),
                    ]));
                }
            }
        } else {
            $entries = $value->all();
        }

        if (
            $element->ruleset->inScenarios(ElementRules::SCENARIO_LIVE) &&
            ($this->minEntries || $this->maxEntries)
        ) {
            $rules = array_filter([
                $this->minEntries ? "min:$this->minEntries" : null,
                $this->maxEntries ? "max:$this->maxEntries" : null,
            ]);

            $messages = array_filter([
                "$attribute.min" => $this->minEntries ? t('{attribute} should contain at least {min, number} {min, plural, one{entry} other{entries}}.', [
                    'attribute' => $label,
                    'min' => $this->minEntries, // Need to pass this in now
                ]) : null,
                "$attribute.max" => $this->maxEntries ? t('{attribute} should contain at most {max, number} {max, plural, one{entry} other{entries}}.', [
                    'attribute' => $label,
                    'max' => $this->maxEntries, // Need to pass this in now
                ]) : null,
            ]);

            $v = ValidatorFacade::make(
                data: [$attribute => $entries],
                rules: [$attribute => $rules],
                messages: $messages
            );

            foreach ($v->errors()->get($attribute) as $error) {
                $fail($error);
            }
        }
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        return $this->entryManager()->getSearchKeywords($element);
    }

    /** @return array{elementType:class-string<Entry>,map:list<array{source:int,target:int}>,criteria:array{fieldId:int|string|null,allowOwnerDrafts:true,allowOwnerRevisions:true,revisions:bool},createElement:callable} */
    public function getEagerLoadingMap(array $sourceElements): array
    {
        // Get the source element IDs
        $sourceElementIds = [];

        foreach ($sourceElements as $sourceElement) {
            $sourceElementIds[] = $sourceElement->id;
        }

        // Return any relation data on these elements, defined with this field
        $map = DB::table(Table::ELEMENTS_OWNERS, 'elements_owners')
            ->select([
                'elements_owners.ownerId as source',
                'elements_owners.elementId as target',
            ])
            ->whereIn('elements_owners.ownerId', $sourceElementIds)
            ->whereExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from(Table::ENTRIES, 'entries')
                ->whereColumn('entries.id', 'elements_owners.elementId')
                ->where('entries.fieldId', $this->id))
            ->orderBy('elements_owners.sortOrder')
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();

        return [
            'elementType' => Entry::class,
            'map' => $map,
            'criteria' => [
                'fieldId' => $this->id,
                'allowOwnerDrafts' => true,
                'allowOwnerRevisions' => true,
                // only include revisions if any of the source elements is a revision
                // see https://github.com/craftcms/cms/issues/14448 and https://github.com/craftcms/cms/issues/17324
                'revisions' => Collection::make($sourceElements)
                    ->contains(fn ($sourceElement) => $sourceElement->getIsRevision()),
            ],
            'createElement' => fn (EntryQuery $query, array $result, ElementInterface $sourceElement): ElementInterface => $query
                ->owner($sourceElement)
                ->createElement($result),
        ];
    }

    #[Override]
    public function canMergeFrom(FieldInterface $outgoingField, ?string &$reason): bool
    {
        if (! $outgoingField instanceof self) {
            $reason = 'Matrix fields can only be merged into other Matrix fields.';

            return false;
        }

        // Make sure this field has all the entry types the outgoing field has
        $outgoingEntryTypeIds = array_map(fn (EntryType $entryType): ?int => $entryType->id, $outgoingField->getEntryTypes());
        $persistentEntryTypeIds = array_map(fn (EntryType $entryType): ?int => $entryType->id, $this->_entryTypes);
        $missingEntryTypeIds = array_diff($outgoingEntryTypeIds, $persistentEntryTypeIds);
        if (! empty($missingEntryTypeIds)) {
            $reason = "$this->name doesn’t have all of the entry types that $outgoingField->name does.";

            return false;
        }

        return true;
    }

    #[Override]
    public function afterMergeFrom(FieldInterface $outgoingField): void
    {
        DB::table(Table::ENTRIES)
            ->where('fieldId', $outgoingField->id)
            ->update([
                'fieldId' => $this->id,
                'dateUpdated' => Query::prepareDateForDb(now()),
            ]);

        parent::afterMergeFrom($outgoingField);
    }

    /** @return array{name:string|null,type:Type,args:array<string,Type|ArgumentConfig>,resolve:string,complexity:callable} */
    #[Override]
    public function getContentGqlType(): array
    {
        $typeArray = EntryTypeGenerator::generateTypes($this);
        $typeName = $this->handle.'_MatrixField';

        $arguments = EntryArguments::getArguments();

        foreach ($this->_entryTypes as $entryType) {
            $arguments += Gql::getFieldLayoutArguments($entryType->getFieldLayout());
        }

        $unionType = GqlHelper::getUnionType($typeName, $typeArray);

        return [
            'name' => $this->handle,
            'type' => Type::nonNull(Type::listOf($unionType)),
            'args' => $arguments,
            'resolve' => EntryResolver::class.'::resolve',
            'complexity' => GqlHelper::eagerLoadComplexity(),
        ];
    }

    /** @return array{withProvisionalDrafts:bool} */
    #[Override]
    public function getEagerLoadingGqlConditions(): array
    {
        return [
            'withProvisionalDrafts' => request()->isPreview(),
        ];
    }

    #[Override]
    public function getContentGqlMutationArgumentType(): Type
    {
        return MatrixInputType::getType($this);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function getGqlFragmentEntityByName(string $fragmentName): GqlInlineFragmentInterface
    {
        $entryType = Collection::make($this->_entryTypes)
            ->first(fn (EntryType $entryType): bool => Entry::gqlTypeName($entryType) === $fragmentName);

        if (! $entryType) {
            throw new InvalidArgumentException('Invalid fragment name: '.$fragmentName);
        }

        // GraphQL types and eager-loading prefixes use the entry type's own handle, not the field's override
        return $entryType->original ?? $entryType;
    }

    // Events
    // -------------------------------------------------------------------------

    #[Override]
    public function afterSave(bool $isNew): void
    {
        // If the propagation method or an entry URI format just changed, resave all the entries
        if (isset($this->oldSettings)) {
            $oldPropagationMethod = PropagationMethod::tryFrom($this->oldSettings['propagationMethod'] ?? '')
                ?? PropagationMethod::All;
            $oldPropagationKeyFormat = $this->oldSettings['propagationKeyFormat'] ?? null;
            if ($this->propagationMethod !== $oldPropagationMethod || $this->propagationKeyFormat !== $oldPropagationKeyFormat) {
                dispatch(new ApplyNewPropagationMethod(
                    elementType: Entry::class,
                    criteria: [
                        'fieldId' => $this->id,
                    ],
                    description: I18N::prep('Applying new propagation method to {name} entries', [
                        'name' => $this->name,
                    ]),
                ));
            } else {
                $resaveSiteIds = [];

                foreach (Sites::getAllSites(true) as $site) {
                    $oldUriFormat = $this->oldSettings['siteSettings'][$site->uid]['uriFormat'] ?? null;
                    $newUriFormat = $this->siteSettings[$site->uid]['uriFormat'] ?? null;
                    if ($oldUriFormat !== $newUriFormat) {
                        $resaveSiteIds[] = $site->id;
                    }
                }

                if (! empty($resaveSiteIds)) {
                    dispatch(new ResaveElements(
                        elementType: Entry::class,
                        criteria: [
                            'fieldId' => $this->id,
                            'siteId' => $resaveSiteIds,
                            'unique' => true,
                            'status' => null,
                            'drafts' => null,
                            'provisionalDrafts' => null,
                            'revisions' => null,
                        ],
                        description: I18N::prep('Resaving {name} entries', [
                            'name' => $this->name,
                        ]),
                    ));
                }
            }
        }

        parent::afterSave($isNew);
    }

    #[Override]
    public function afterElementPropagate(ElementInterface $element, bool $isNew): void
    {
        $this->entryManager()->maintainNestedElements($element, $isNew);
        parent::afterElementPropagate($element, $isNew);
    }

    #[Override]
    public function canKeepMissingNestedElements(): bool
    {
        return true;
    }

    #[Override]
    public function setKeepMissingNestedElements(bool $keep): void
    {
        $this->entryManager()->keepOtherNestedElements = $keep;
    }

    #[Override]
    public function beforeElementDelete(ElementInterface $element): bool
    {
        if (! parent::beforeElementDelete($element)) {
            return false;
        }

        // Delete any entries that primarily belong to this element
        $this->entryManager()->deleteNestedElements($element, $element->hardDelete);

        return true;
    }

    #[Override]
    public function beforeElementDeleteForSite(ElementInterface $element): bool
    {
        /** @var Entry[] $entries */
        $entries = Entry::find()
            ->primaryOwner($element)
            ->status(null)
            ->all();

        Elements::deleteElementsForSite($entries);

        return true;
    }

    #[Override]
    public function afterElementRestore(ElementInterface $element): void
    {
        // Also restore any entries for this element
        $this->entryManager()->restoreNestedElements($element);

        parent::afterElementRestore($element);
    }

    /**
     * Creates an array of entries based on the given serialized data.
     *
     * @param  ElementInterface  $element  The element the field is associated with
     * @param  bool  $fromRequest  Whether the data came from the request post data
     *
     * @phpstan-param SerializedEntries|array{entries?:SerializedEntries,blocks?:SerializedEntries,sortOrder?:list<int|string>} $value The raw field value
     *
     * @return Entry[]
     */
    private function _createEntriesFromSerializedData(array $value, ElementInterface $element, bool $fromRequest): array
    {
        // Get the possible entry types for this field
        /** @var EntryType[] $entryTypes */
        $entryTypes = Arr::keyBy($this->_entryTypes, 'handle');

        // Were the entries posted by UUID or ID, and with which `uid:` prefixes?
        ['delta' => $delta, 'uids' => $uids, 'entries' => $postedEntries, 'sortOrder' => $postedSortOrder] =
            ElementHelper::nestedElementDelta($value);

        // Get the old entries
        if ($element->id) {
            /** @var Entry[] $oldEntriesById */
            $oldEntriesById = Entry::find()
                ->fieldId($this->id)
                ->owner($element)
                ->drafts(null)
                ->status(null)
                ->get()
                ->keyBy($uids ? 'uid' : 'id')
                ->all();
        } else {
            $oldEntriesById = [];
        }

        // Map the canonical entries’ identities to their derivatives’, in case the data was posted with them
        $derivativeIdentityMap = [];
        $canonicalIdentityMap = [];
        $derivatives = Collection::make($oldEntriesById)
            ->filter(fn (Entry $entry): bool => $entry->getIsDerivative())
            ->keyBy(fn (Entry $entry): ?int => $entry->getCanonicalId());

        if ($derivatives->isNotEmpty()) {
            $canonicalIdentities = $uids
                ? DB::table(Table::ELEMENTS)
                    ->select(['id', 'uid'])
                    ->whereIn('id', $derivatives->keys())
                    ->pluck('uid', 'id')
                : $derivatives->keys()->combine($derivatives->keys());

            foreach ($canonicalIdentities as $canonicalId => $canonicalIdentity) {
                $derivative = $derivatives->get($canonicalId);
                $derivativeIdentity = $uids ? $derivative->uid : $derivative->id;
                $derivativeIdentityMap[$canonicalIdentity] = $derivativeIdentity;
                $canonicalIdentityMap[$derivativeIdentity] = $canonicalIdentity;
            }
        }

        // Should we ignore disabled entries?
        $request = request();
        $hideDisabledEntries = ! app()->runningInConsole() && (
            $request->getToken() !== null ||
            $request->isPreview()
        );

        $entries = [];
        $prevEntry = null;

        $fieldNamespace = $element->getFieldParamNamespace();
        $baseEntryFieldNamespace = $fieldNamespace ? "$fieldNamespace.$this->handle" : null;

        $newEntryData = $postedEntries;
        $newSortOrder = $postedSortOrder ?? array_keys($delta ? $oldEntriesById : $postedEntries);

        if ($delta && $baseEntryFieldNamespace) {
            $baseEntryFieldNamespace .= '.entries';
        }

        foreach ($newSortOrder as $entryId) {
            // Where the entry's data was posted, which uploads are read from too
            $postedEntryId = $entryId;

            if (isset($newEntryData[$entryId])) {
                $entryData = $newEntryData[$entryId];
            } elseif (
                isset($canonicalIdentityMap[$entryId]) &&
                isset($newEntryData[$canonicalIdentityMap[$entryId]])
            ) {
                // $entryId identifies a draft entry, but the data was sent with the canonical entry’s identity
                $postedEntryId = $canonicalIdentityMap[$entryId];
                $entryData = $newEntryData[$postedEntryId];
            } else {
                $entryData = [];
            }

            // If this is a preexisting entry but we don't have a record of it,
            // check to see if it was recently duplicated.
            if (
                ! isset($oldEntriesById[$entryId]) &&
                isset($derivativeIdentityMap[$entryId]) &&
                isset($oldEntriesById[$derivativeIdentityMap[$entryId]])
            ) {
                $entryId = $derivativeIdentityMap[$entryId];
            }

            // Existing entry?
            if (isset($oldEntriesById[$entryId])) {
                $entry = $oldEntriesById[$entryId];
                $forceSave = ! empty($entryData);

                // Is this a derivative element, and does the entry primarily belong to the canonical?
                if (
                    $forceSave &&
                    $element->getIsDerivative() &&
                    // A block that's already a draft is already the derivative
                    // copy this would make — a new one, minted against the owner
                    // before the owner itself became a draft, among them.
                    ! $entry->getIsDraft() &&
                    ElementHelper::belongsToCanonicalOwner($entry, $element) &&
                    // this is so that extra drafts don't get created for matrix in matrix scenario
                    // where both are set to inline-editable blocks view mode
                    (
                        app()->runningInConsole() ||
                        request()->actionSegments() !== ['elements', 'update-field-layout']
                    )
                ) {
                    // Duplicate it as a draft. (We'll drop its draft status from NestedElementManager::saveNestedElements().)
                    $entry = app(Drafts::class)->createDraft($entry, craftAuth()->id(), null, null, [
                        'canonicalId' => $entry->id,
                        'primaryOwnerId' => $element->id,
                        'owner' => $element,
                        'siteId' => $element->siteId,
                        'propagating' => false,
                        'markAsSaved' => false,
                    ]);
                }

                $entry->forceSave = $forceSave;
            } else {
                // Make sure it's a valid entry type
                if (! isset($entryData['type'])) {
                    continue;
                }
                if (! isset($entryTypes[$entryData['type']])) {
                    continue;
                }
                $entry = new Entry;
                $entry->fieldId = $this->id;
                $entry->typeId = $entryTypes[$entryData['type']]->id;
                $entry->setPrimaryOwner($element);
                $entry->setOwner($element);
                $entry->siteId = $element->siteId;
                // Keeps the entry flagged once the save gives it an ID, so `uiControl()` builds its UI for the response.
                $entry->forceSave = true;

                // Use the provided UUID, so the block can persist across future autosaves
                if ($uids) {
                    $entry->uid = $entryId;
                }
            }

            // `collapsed` has no column — it only lives for the request. Echoing the
            // posted value back keeps a collapsed block collapsed across an autosave
            // instead of springing open on the UI the response returns.
            if (array_key_exists('collapsed', $entryData)) {
                $entry->collapsed = ! empty($entryData['collapsed']);
            }

            if (isset($entryData['enabled'])) {
                $entry->enabled = (bool) $entryData['enabled'];
            }

            if (isset($entryData['enabledForSite'])) {
                $entry->setEnabledForSite((bool) $entryData['enabledForSite']);
            }

            if (isset($entryData['fresh'])) {
                $entry->setIsFresh();
                $entry->propagateAll = true;
            }

            if (array_key_exists('title', $entryData) && $entry->getType()->hasTitleField) {
                $entry->title = $entryData['title'];
            }

            if (array_key_exists('slug', $entryData) && $entry->getType()->showSlugField) {
                $entry->slug = $entryData['slug'];
            }

            // Allow setting the UID for the entry
            if (array_key_exists('uid', $entryData)) {
                $entry->uid = $entryData['uid'];
            }

            // Skip disabled entries on Live Preview requests
            if ($hideDisabledEntries && (! $entry->enabled || ! $entry->getEnabledForSite())) {
                continue;
            }

            $entry->setOwner($element);

            // Set the content post location on the entry if we can
            if ($baseEntryFieldNamespace) {
                if ($uids) {
                    $entry->setFieldParamNamespace("$baseEntryFieldNamespace.uid:$postedEntryId.fields");
                } else {
                    $entry->setFieldParamNamespace("$baseEntryFieldNamespace.$postedEntryId.fields");
                }
            }

            if (isset($entryData['fields'])) {
                if ($fromRequest) {
                    // Respect field layout conditions
                    ElementHelper::setNestedFieldValuesFromRequest($entry, $entryData['fields']);
                } else {
                    foreach ($entryData['fields'] as $fieldHandle => $fieldValue) {
                        try {
                            $entry->setFieldValue($fieldHandle, $fieldValue);
                        } catch (InvalidFieldException) {
                        }
                    }
                }
            }

            // Set the prev/next entries
            if ($prevEntry) {
                /** @var ElementInterface $prevEntry */
                $prevEntry->setNext($entry);
                /** @var ElementInterface $entry */
                $entry->setPrev($prevEntry);
            }
            $prevEntry = $entry;

            $entries[] = $entry;
        }

        /** @var Entry[] $entries */
        return $entries;
    }

    /**
     * Normalizes value so that it can be imported into a Matrix-type field.
     *
     * The value has to be an array; there are 2 options for this:
     *   option 1:
     *     each item in the array represents a nested entry (matrix "block");
     *     in this case the sort order will follow the order of items this array
     *   option 2:
     *     it can contain 'sortOrder' and 'entries' keys (as per https://craftcms.com/docs/5.x/reference/field-types/matrix.html#saving-matrix-fields)
     *
     * In either case, each item represents a nested entry:
     *   - must contain the "type" key, with a value containing the handle of the entry type it uses,
     *   - should have the custom field values nested under a "fields" key
     * (just as per the first paragraph here: https://craftcms.com/docs/5.x/reference/field-types/matrix.html#entry-data).
     *
     * If you want to update existing nested entries, you can find them via an optional "matchCriteria" key.
     *
     * Returned should be an array containing 'sortOrder' and 'entries' keys.
     * The 'entries' array should be keyed by the entry ID if we're updating an existing entry,
     * or by "new:X" key where X is an incremented integer
     *
     * @return array{sortOrder?: list<int|string>, entries?: array<int|string, array<string, mixed>>}
     */
    #[Override]
    public function normalizeValueForImport(mixed $value, BaseImporter $importer, ?ElementInterface $rootOwner = null, array $importSettings = []): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalizedValue = [
            'sortOrder' => [],
            'entries' => [],
        ];
        $allowedEntryTypes = Arr::keyBy($this->getEntryTypes(), 'handle');

        $delta = ElementHelper::nestedElementDelta($value);
        $entries = $delta['entries'];
        $arrayIsList = array_is_list($entries);
        $keyMap = [];
        $i = 0;

        foreach ($entries as $originalKey => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            // skip this node if everything other than the reserved keys (matchCriteria, type) is empty
            if (ImportHelper::isEmptyImportEntryData(Arr::except($entry, ['matchCriteria', 'type']))) {
                continue;
            }

            $entryElement = null;

            // if there's no type or type is not allowed - bail
            if (! isset($entry['type'], $allowedEntryTypes[$entry['type']])) {
                continue;
            }

            $entryType = $allowedEntryTypes[$entry['type']];

            // try to match existing matrix entries,
            // but only if owner already has an ID; no point trying to match nested entry for a new owner element
            if (($rootOwner?->id)) {
                $criteria = [];

                if (! empty($entry['matchCriteria'])) {
                    $criteria = $entry['matchCriteria'];
                }

                if (! empty($criteria)) {
                    // try to find an existing entry
                    $query = Entry::find()
                        ->type($entry['type'])
                        ->fieldId($this->id)
                        ->ownerId($rootOwner->id)
                        ->siteId($rootOwner->siteId);

                    Typecast::configure($query, $criteria);
                    $entryElement = $query->one();
                }
            }

            // use the matched entry's ID, or generate a new key
            $newKey = $entryElement->id ?? 'new:'.++$i;

            Arr::forget($entry, ['matchCriteria']);

            $keyMap[$originalKey] = $newKey;
            $normalizedValue['sortOrder'][] = $newKey;
            $normalizedValue['entries'][$newKey] = $this->normalizeNestedEntryForImport($entry, $importer, $entryType->getFieldLayout(), $entryElement, $importSettings[$entryType->handle]['fields'] ?? []);
        }

        // if we have a predefined sort order and entries were not a list - use that predefined sortOrder,
        // translated to the keys the entries were re-keyed to
        if (! empty($delta['sortOrder']) && ! $arrayIsList) {
            $normalizedValue['sortOrder'] = [];

            foreach ($delta['sortOrder'] as $key) {
                if (isset($keyMap[$key])) {
                    $normalizedValue['sortOrder'][] = $keyMap[$key];
                }
            }
        }

        return $normalizedValue;
    }

    /**
     * Matrix fields can have multiple field layout providers (multiple entry types),
     * so the prefix needs to account for that.
     */
    #[Override]
    public function getMappingUiPrefix(FieldLayout $fieldLayout, mixed $provider = null, ?string $prefix = null): string
    {
        // use the entry type’s uid, because its handle can be overridden in each Matrix field
        return ($prefix ?? '').($provider ? "[$provider->uid]" : '');
    }

    /**
     * In a Matrix field’s mapping, each entry type is keyed by its uid. This replaces each uid with the
     * entry type’s handle in this field, then does the same for the custom fields in that entry type.
     *
     * @param  array<mixed>  $tree
     * @return array<mixed>
     */
    #[Override]
    public function resolveMappingKeys(array $tree): array
    {
        $entryTypes = Arr::keyBy($this->getEntryTypes(), 'uid');
        $resolved = [];

        foreach ($tree as $key => $value) {
            $entryType = $entryTypes[$key] ?? null;

            if (! $entryType || ! is_array($value)) {
                $resolved[$key] = $value;

                continue;
            }

            if (is_array($value['fields'] ?? null)) {
                $value['fields'] = ImportHelper::resolveMappingKeys($value['fields'], $entryType->getFieldLayout());
            }

            $resolved[$entryType->handle] = $value;
        }

        return $resolved;
    }

    /**
     * The reverse of {@see resolveMappingKeys()}: keys each entry type by its uid, and its custom fields by
     * theirs. Where both an entry type's handle and its uid are used, the uid's entry wins.
     *
     * @param  array<mixed>  $tree
     * @return array<mixed>
     */
    #[Override]
    public function uidMappingKeys(array $tree): array
    {
        $byUid = [];
        $byHandle = [];
        foreach ($this->getEntryTypes() as $entryType) {
            $byUid[$entryType->uid] = $entryType;
            $byHandle[$entryType->handle] = $entryType;
        }

        $converted = [];

        foreach ($tree as $key => $value) {
            $entryType = $byUid[$key] ?? $byHandle[$key] ?? null;

            if (! $entryType || ! is_array($value)) {
                $converted[$key] = $value;

                continue;
            }

            if ($key !== $entryType->uid && array_key_exists($entryType->uid, $tree)) {
                continue;
            }

            if (is_array($value['fields'] ?? null)) {
                $value['fields'] = ImportHelper::uidMappingKeys($value['fields'], $entryType->getFieldLayout());
            }

            $converted[$entryType->uid] = $value;
        }

        return $converted;
    }

    #[Override]
    public function validateMapping(mixed $value, string $attribute, Closure $fail, Validator $validator, array $params = []): bool
    {
        if (! is_array($value)) {
            return true;
        }

        // entry types are keyed by uid from the mapping screen, or by handle in hand-written maps
        $entryTypes = [];
        foreach ($this->getEntryTypes() as $entryType) {
            $entryTypes[$entryType->uid] = $entryType;
            $entryTypes[$entryType->handle] = $entryType;
        }

        if (array_diff_key($value, $entryTypes)) {
            $fail($attribute, t('The map contains mapping for entry types that aren’t allowed for this field.'));

            return false;
        }

        foreach ($value as $key => $branch) {
            if (is_array($branch['fields'] ?? null)) {
                ImportHelper::validateMappingTree($branch['fields'], $entryTypes[$key]->getFieldLayout(), "$attribute.$key.fields", $fail, $validator);
            }
        }

        return true;
    }
}
