<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Sources;

use Closure;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Formats\Craft;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Field\Field as FieldType;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\AddressField;
use CraftCms\Cms\FieldLayout\LayoutElements\Addresses\LatLongField;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\FullNameField;
use CraftCms\Cms\FieldLayout\LayoutElements\Users\PhotoField;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use InvalidArgumentException;
use Override;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Exports elements of one type, from one site.
 *
 * Element types that offer exports register a subclass with `ExportSourceTypes`, which names the element type in
 * `targetClass()`, scopes the query, and adds the type's own columns. An element index of a type with no registered
 * source, such as an Addresses field's, exports through this class itself, with the columns every element has and
 * those of its field layouts.
 *
 * @since 6.0.0
 */
class ElementExportSource extends ExportSource
{
    /**
     * How many elements are loaded at a time.
     */
    public const int BATCH_SIZE = 100;

    /**
     * @var class-string<ElementInterface>
     */
    public protected(set) string $elementType;

    public protected(set) ?Site $site = null;

    /**
     * @var array<string, mixed>|null An element condition config the elements must match.
     */
    public protected(set) ?array $condition = null;

    /**
     * @var string|null The status the elements must have, `any` for every status, or null for the query's default.
     */
    public protected(set) ?string $status = null;

    /**
     * @var string|null The attribute to order the elements by, optionally followed by `asc` or `desc`.
     */
    public protected(set) ?string $orderBy = null;

    public protected(set) ?int $offset = null;

    public protected(set) ?int $limit = null;

    /**
     * Whether unpublished drafts are exported along with the elements. Drafts of published elements, provisional
     * drafts and revisions aren't.
     */
    public protected(set) bool $includeDrafts = false;

    /**
     * @var string|null The key of an element index source, such as `section:{uid}` or a custom source's key. The
     *                  elements must be listed by it.
     */
    public protected(set) ?string $indexSource = null;

    /**
     * @var list<FieldLayout>|null The field layouts to offer columns for; all of the element type's by default.
     */
    protected ?array $fieldLayouts = null;

    /**
     * @var array<string, string>|null
     */
    private ?array $layoutNames = null;

    /**
     * @var list<FieldLayout>|null The element type's field layouts, with their owners.
     */
    private ?array $typeLayouts = null;

    private ?ElementQueryInterface $query = null;

    /**
     * @param  array<string, mixed>  $settings
     * @param  class-string<ElementInterface>|null  $elementType  The element type, for this class itself; subclasses
     *                                                            name theirs in `targetClass()`.
     */
    public function __construct(array $settings = [], ?string $elementType = null)
    {
        $elementType ??= static::targetClass() ?? ($settings['elementType'] ?? null);

        if ($elementType === null || ! is_subclass_of($elementType, ElementInterface::class)) {
            throw new InvalidArgumentException('An element export source needs an element type.');
        }

        $this->elementType = $elementType;

        parent::__construct($settings);
    }

    /**
     * Returns a source that exports the elements a query finds, in its order, such as an element index's.
     *
     * @param  class-string<ElementExportSource>  $sourceClass  The source to export through, for its columns.
     * @param  list<FieldLayout>|null  $fieldLayouts  The field layouts to offer columns for.
     */
    public static function forQuery(ElementQueryInterface $query, string $sourceClass = self::class, ?array $fieldLayouts = null): static
    {
        /** @var static $source */
        $source = $sourceClass === self::class ? new self(elementType: $query->elementType) : new $sourceClass;
        $source->query = $query;
        $source->fieldLayouts = $fieldLayouts;

        return $source;
    }

    /**
     * A source made for a query, such as an element index's, is carried to queued jobs as the IDs the query finds,
     * in order, as the query itself can't be serialized.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function __serialize(): array
    {
        if ($this->query === null) {
            return parent::__serialize();
        }

        return [
            'elementType' => $this->elementType,
            'queryIds' => $this->query->ids(),
            'siteId' => $this->siteId(),
            'fieldLayoutIds' => $this->fieldLayouts === null ? null : array_values(array_filter(array_map(
                fn (FieldLayout $layout): ?int => $layout->id,
                $this->fieldLayouts,
            ))),
        ];
    }

    #[Override]
    public function __unserialize(array $data): void
    {
        if (! array_key_exists('queryIds', $data)) {
            parent::__unserialize($data);

            return;
        }

        $this->__construct(elementType: $data['elementType']);
        $this->query = $this->elementType::find()
            ->id($data['queryIds'] ?: false)
            ->fixedOrder()
            ->siteId($data['siteId'])
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->revisions(null);
        $this->fieldLayouts = $data['fieldLayoutIds'] === null ? null : array_values(array_filter(array_map(
            fn (int $id): ?FieldLayout => Fields::getLayoutById($id),
            $data['fieldLayoutIds'],
        )));
    }

    /**
     * Keeps only what reading elements by ID needs, so the jobs after a queued run's first don't carry its query's
     * IDs.
     */
    public function forgetQuery(): void
    {
        if ($this->query !== null) {
            $this->query = $this->elementType::find()->id(false)->siteId($this->siteId());
        }
    }

    /**
     * Returns the element type a subclass exports, or null for this class, which is given one.
     *
     * @return class-string<ElementInterface>|null
     */
    public static function targetClass(): ?string
    {
        return null;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Elements');
    }

    #[Override]
    protected static function settingNames(): array
    {
        return ['site', 'indexSource', 'condition', 'status', 'orderBy', 'offset', 'limit', 'includeDrafts'];
    }

    /**
     * Returns the settings with the site as its handle. This class itself, which exports whichever element type it's
     * given, adds the element type as `elementType`.
     */
    #[Override]
    public function settings(): array
    {
        $settings = ['site' => $this->site?->handle] + parent::settings();

        if (static::targetClass() === null) {
            $settings['elementType'] = $this->elementType;
        }

        return $settings;
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [
            'site' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) && ! is_int($value) || self::findSite($value) === null) {
                    $fail(t('No site found for “{site}”.', ['site' => is_scalar($value) ? (string) $value : get_debug_type($value)]));
                }
            }],
            'indexSource' => ['nullable', 'string'],
            'condition' => ['nullable', 'array'],
            'status' => ['nullable', 'string'],
            'orderBy' => ['nullable', 'string', 'regex:/^[\w.]+(\s+(asc|desc))?$/i'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1'],
            'includeDrafts' => ['nullable', 'boolean'],
        ];
    }

    public function site(string|int|Site|null $site): self
    {
        $this->site = $site === null || $site instanceof Site ? $site : (self::findSite($site) ?? throw new InvalidArgumentException("No site found for “{$site}”."));

        return $this;
    }

    public function indexSource(?string $indexSource): self
    {
        $this->indexSource = $indexSource === '' ? null : $indexSource;

        return $this;
    }

    /**
     * Finds a site by its ID, UID or handle.
     */
    private static function findSite(string|int $site): ?Site
    {
        return self::findModel(
            $site,
            fn (int $id): ?Site => Sites::getSiteById($id),
            fn (string $uid): ?Site => Sites::getAllSites()->firstWhere('uid', $uid),
            fn (string $handle): ?Site => Sites::getSiteByHandle($handle),
        );
    }

    /**
     * @param  array<string, mixed>|null  $condition
     */
    public function condition(?array $condition): self
    {
        $this->condition = $condition;

        return $this;
    }

    public function status(?string $status): self
    {
        $this->status = $status === '' ? null : $status;

        return $this;
    }

    public function orderBy(?string $orderBy): self
    {
        $this->orderBy = $orderBy === '' ? null : $orderBy;

        return $this;
    }

    public function offset(int|string|null $offset): self
    {
        $this->offset = $offset === null || $offset === '' ? null : (int) $offset;

        return $this;
    }

    public function limit(int|string|null $limit): self
    {
        $this->limit = $limit === null || $limit === '' ? null : (int) $limit;

        return $this;
    }

    public function includeDrafts(bool|int|string|null $includeDrafts): self
    {
        $this->includeDrafts = filter_var($includeDrafts, FILTER_VALIDATE_BOOLEAN);

        return $this;
    }

    /**
     * Returns the site, then the subclass's scope (from `scopeSettingsUi()`), the index source, the condition, and how
     * many elements to export in which order.
     */
    #[Override]
    public function settingsUi(): array
    {
        $elementType = $this->elementType;
        $nodes = [];

        if ($elementType::isLocalized() && Sites::isMultiSite()) {
            $nodes[] = Field::make(t('Site'), Choice::make('site')
                ->options(Sites::getAllSites()->map(fn (Site $site): array => ['label' => t($site->name, category: 'site'), 'value' => $site->handle])->values()->all())
                ->withoutPlaceholder())
                ->instructions(t('Elements are exported as they are in this site.'));
        }

        array_push($nodes, ...$this->scopeSettingsUi());

        $nodes[] = Field::make(t('Element Index Source'), Choice::make('indexSource')
            ->options(app(ElementSources::class)->getSources($elementType)
                ->reject(fn (array $source): bool => $source['type'] === ElementSources::TYPE_HEADING)
                ->map(fn (array $source): array => ['label' => (string) $source['label'], 'value' => (string) $source['key']])
                ->values()
                ->all())
            ->placeholder(t('None'))
            ->reactive())
            ->instructions(t('Export only what this source lists in the element index.'));

        $nodes[] = Field::make(t('{type} Criteria', ['type' => $elementType::displayName()]), ConditionBuilder::make('condition')
            ->conditionClass($elementType::createCondition()::class)
            ->elementType($elementType)
            ->queryParams(['site', 'status'])
            ->addRuleLabel(t('Add a filter')));

        if ($elementType::hasStatuses()) {
            $nodes[] = Field::make(t('Status'), Choice::make('status')
                ->options([
                    ['label' => t('Any'), 'value' => 'any'],
                    ...array_map(
                        fn (string $status, mixed $info): array => ['label' => (string) (is_array($info) ? $info['label'] : $info), 'value' => $status],
                        array_keys($elementType::statuses()),
                        $elementType::statuses(),
                    ),
                ])
                ->placeholder(t('Default')));
        }

        if ($elementType::hasDrafts()) {
            $nodes[] = Field::make(t('Include unpublished drafts'), Lightswitch::make('includeDrafts'))
                ->instructions(t('A Draft column says which rows are drafts.'));
        }

        $nodes[] = Field::make(t('Order By'), Text::make('orderBy')->placeholder('dateCreated desc'))
            ->instructions(t('An attribute to order the elements by, optionally followed by `asc` or `desc`.'));
        $nodes[] = Field::make(t('Offset'), Number::make('offset')->min(0)->size(5));
        $nodes[] = Field::make(t('Limit'), Number::make('limit')->min(1)->size(5));

        return $nodes;
    }

    /**
     * Returns the fields for the settings that narrow the elements to the subclass's own groups of them, such as an
     * entry's section.
     *
     * @return list<Node>
     */
    protected function scopeSettingsUi(): array
    {
        return [];
    }

    #[Override]
    public function filename(): string
    {
        return $this->elementType::pluralLowerDisplayName();
    }

    #[Override]
    public function rootTag(): string
    {
        return Str::camel($this->elementType::pluralLowerDisplayName());
    }

    /**
     * Returns the query for the elements to export.
     */
    public function query(): ElementQueryInterface
    {
        if ($this->query !== null) {
            return clone $this->query;
        }

        $query = $this->scopeQuery($this->elementType::find());
        $query->site($this->site->handle ?? Sites::getPrimarySite()->handle);

        if ($this->indexSource !== null) {
            $this->applyIndexSource($query);
        }

        if ($this->status !== null) {
            $query->status($this->status === 'any' ? null : $this->status);
        }

        if ($this->condition !== null) {
            $condition = Conditions::createCondition($this->condition);

            if ($condition instanceof ElementConditionInterface) {
                $condition->modifyQuery($query);
            }
        }

        if ($this->includeDrafts && $this->elementType::hasDrafts()) {
            $query->drafts(null)->draftOf(false);
        }

        if ($this->orderBy !== null) {
            $parts = preg_split('/\s+/', trim($this->orderBy));
            $query->orderBy($parts[0], strtolower($parts[1] ?? 'asc') === 'desc' ? 'desc' : 'asc');
        }

        return $query->offset($this->offset)->limit($this->limit);
    }

    /**
     * Returns the keys of the columns that match the index source's table columns, in their order, or null without an
     * index source. Table columns no export column matches, such as `icon`, are left out.
     *
     * @return list<string>|null
     */
    public function indexColumnKeys(): ?array
    {
        if ($this->indexSource === null) {
            return null;
        }

        $attributes = app(ElementSources::class)
            ->getTableAttributes($this->elementType, $this->indexSource)
            ->map(fn (array $attribute): string => (string) $attribute[0])
            ->all();

        return array_map(fn (ExportColumn $column): string => $column->key, $this->columns($attributes));
    }

    /**
     * Narrows the query to the elements the index source lists, as the element index does: by its condition for a
     * custom source, or else by its criteria. An index source that no longer exists matches no elements.
     */
    private function applyIndexSource(ElementQueryInterface $query): void
    {
        $source = app(ElementSources::class)->findSource($this->elementType, $this->indexSource, withDisabled: true);

        if ($source === null) {
            $query->id(false);

            return;
        }

        if ($source['type'] === ElementSources::TYPE_CUSTOM) {
            $condition = Conditions::createCondition($source['condition']);

            if ($condition instanceof ElementConditionInterface) {
                $condition->forQuery = true;
                $condition->modifyQuery($query);
            }

            return;
        }

        Typecast::configure($query, ElementHelper::cleanseQueryCriteria($source['criteria'] ?? []));
    }

    /**
     * Narrows the query to the elements the source's settings name, such as a section's entries.
     */
    protected function scopeQuery(ElementQueryInterface $query): ElementQueryInterface
    {
        return $query;
    }

    /**
     * Returns the field layouts the elements can have, to offer a column for each of their fields.
     *
     * @return list<FieldLayout>
     */
    protected function fieldLayouts(): array
    {
        if ($this->fieldLayouts !== null) {
            return $this->fieldLayouts;
        }

        if ($this->indexSource !== null) {
            return app(ElementSources::class)->getFieldLayoutsForSource($this->elementType, $this->indexSource)->values()->all();
        }

        // through the element type, which sets each layout's owner, such as its entry type
        $fieldLayouts = array_values($this->elementType::fieldLayouts(null));

        // an element type whose layout was never saved still has its default one
        return $fieldLayouts ?: [Fields::getLayoutByType($this->elementType)];
    }

    /**
     * Reads the query's IDs first, then loads the elements a batch at a time in that order, so every element is
     * exported once even when the query's order has ties.
     */
    #[Override]
    public function items(array $with = []): iterable
    {
        $query = $this->query();

        foreach (array_chunk($query->ids(), self::BATCH_SIZE) as $ids) {
            yield from self::inOrder($ids, (clone $query)->offset(null)->limit(null)->whereIn('elements.id', $ids), $with);
        }
    }

    #[Override]
    public function ids(): array
    {
        return $this->query()->ids();
    }

    #[Override]
    public function itemsForIds(array $ids, array $with = []): iterable
    {
        $query = $this->elementType::find()
            ->id($ids)
            ->siteId($this->siteId())
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->revisions(null)
            ->trashed(null);

        return self::inOrder($ids, $query, $with);
    }

    /**
     * Returns the ID of the site the elements are read from.
     */
    public function siteId(): int
    {
        $siteId = $this->query?->siteId;

        return is_int($siteId) ? $siteId : ($this->site->id ?? Sites::getPrimarySite()->id);
    }

    /**
     * Loads the elements a query finds, with the eager-loading paths, and returns them in the order of the IDs.
     *
     * @param  list<int|string>  $ids
     * @param  list<string|array<string, mixed>>  $with
     * @return list<ElementInterface>
     */
    private static function inOrder(array $ids, ElementQueryInterface $query, array $with): array
    {
        foreach ($with as $path) {
            $query->andWith($path);
        }

        $elements = [];

        foreach ($query->all() as $element) {
            $elements[$element->id] ??= $element;
        }

        return array_values(array_filter(array_map(fn (int|string $id): ?ElementInterface => $elements[$id] ?? null, $ids)));
    }

    #[Override]
    public function count(): ?int
    {
        return $this->query()->count();
    }

    /**
     * Returns the columns every element has, then the subclass's own (from `typeColumns()`), then a column for each
     * field in the field layouts.
     */
    #[Override]
    protected function defineColumns(): array
    {
        $elementType = $this->elementType;
        $columns = [
            ExportColumn::make('id', t('ID')),
            ExportColumn::make('uid', t('UID'))->importAs('uid'),
        ];

        if ($elementType::hasTitles()) {
            $columns[] = ExportColumn::make('title', t('Title'))->importAs('title');
        }

        if ($elementType::hasUris()) {
            $columns[] = ExportColumn::make('slug', t('Slug'))->importAs('slug');
            $columns[] = ExportColumn::make('uri', t('URI'));
            $columns[] = ExportColumn::make('url', t('URL'), fn (ElementInterface $element): ?string => $element->getUrl())
                ->aliases('link');
        }

        $columns[] = ExportColumn::make('status', t('Status'), fn (ElementInterface $element): ?string => $element->getStatus());
        $columns[] = ExportColumn::make('enabled', t('Enabled'))->importAs('enabled');

        if ($this->includeDrafts && $elementType::hasDrafts()) {
            $columns[] = ExportColumn::make('draft', t('Draft'), fn (ElementInterface $element): bool => $element->getIsDraft())
                ->importAs(Craft::SAVE_AS_DRAFT);
        }

        $columns[] = ExportColumn::make('dateCreated', t('Date Created'));
        $columns[] = ExportColumn::make('dateUpdated', t('Date Updated'));

        if ($elementType::isLocalized()) {
            $columns[] = ExportColumn::make('siteHandle', t('Site'), fn (ElementInterface $element): string => $element->getSite()->handle);
        }

        $layoutColumns = $this->fieldLayoutColumns();
        $columns = [...$columns, ...$this->typeColumns()];
        $native = [];

        foreach ($layoutColumns as $column) {
            if ($column->nativeField !== null) {
                $native[$column->key][$column->layout->uid ?? ''] = $column;
            }
        }

        // Keep the source's value callback even in layouts without an editor for this attribute.
        $layouts = $native === [] ? [] : $this->fieldLayouts();
        foreach ($columns as $i => $column) {
            if (! isset($native[$column->key])) {
                continue;
            }

            $variants = [];
            foreach ($layouts as $layout) {
                $variant = count($layouts) > 1 || $layout->provider !== null ? (clone $column)->layout($layout) : $column;
                $field = $native[$column->key][$layout->uid ?? ''] ?? null;
                if ($field?->nativeField !== null) {
                    $variant->sensitive($field->sensitive);
                    if ($variant->masks === null) {
                        $variant->nativeField($field->nativeField);
                    }
                }
                $variants[] = $variant;
            }
            $columns[$i] = count($variants) > 1 ? ExportColumn::merge($variants) : $variants[0];
        }

        return [...$columns, ...$layoutColumns];
    }

    /**
     * Returns the columns of the subclass's element type, such as an entry's authors.
     *
     * @return list<ExportColumn>
     */
    protected function typeColumns(): array
    {
        return [];
    }

    /**
     * Returns a column for each field in the field layouts: custom fields through their field, and native fields
     * through the attributes they edit. Address and name fields get a column for each part.
     *
     * @return list<ExportColumn>
     */
    protected function fieldLayoutColumns(): array
    {
        $columns = [];

        foreach ($this->fieldLayouts() as $fieldLayout) {
            foreach (self::layoutColumns($fieldLayout) as $column) {
                $columns[] = $column->layout($fieldLayout);
            }
        }

        return $columns;
    }

    /**
     * Returns whether the elements can have more than one field layout, such as a section's entries of several entry
     * types.
     */
    public function spansLayouts(): bool
    {
        return count($this->layoutNames()) > 1;
    }

    /**
     * Returns the names of the field layouts the elements can have, keyed by layout UID: each one's owner's UI label,
     * such as an entry type's or a volume's, or else its handle. Layouts nothing owns are named after the element type, numbered when
     * there are several.
     *
     * @return array<string, string>
     */
    public function layoutNames(): array
    {
        if ($this->layoutNames !== null) {
            return $this->layoutNames;
        }

        $names = [];

        foreach ($this->fieldLayouts() as $fieldLayout) {
            if ($fieldLayout->uid === null || isset($names[$fieldLayout->uid])) {
                continue;
            }

            $provider = $fieldLayout->provider ?? $this->layoutProvider($fieldLayout);
            // asset volumes have a UI label without being chippable
            $name = $provider !== null && method_exists($provider, 'getUiLabel') ? $provider->getUiLabel() : $provider?->getHandle();
            $names[$fieldLayout->uid] = is_string($name) && $name !== '' ? $name : null;
        }

        $unnamed = array_keys(array_filter($names, fn (?string $name): bool => $name === null));
        $elementType = $this->elementType;

        foreach ($unnamed as $i => $uid) {
            $names[$uid] = count($unnamed) === 1
                ? $elementType::displayName()
                : t('{type} {number}', ['type' => $elementType::displayName(), 'number' => $i + 1]);
        }

        /** @var array<string, string> $names */
        return $this->layoutNames = $names;
    }

    /**
     * Returns what owns a field layout, such as an entry type, from the layouts the element type sets owners on, for
     * a layout that was loaded without one.
     */
    private function layoutProvider(FieldLayout $fieldLayout): ?FieldLayoutProviderInterface
    {
        $this->typeLayouts ??= $this->elementType::fieldLayouts(null);

        foreach ($this->typeLayouts as $typeLayout) {
            if ($typeLayout->uid === $fieldLayout->uid) {
                return $typeLayout->provider;
            }
        }

        return null;
    }

    /**
     * Returns what the owners of the elements' field layouts are called, such as “entry type”, for sentences such as
     * “Varies by entry type”.
     */
    public static function layoutOwnerName(): string
    {
        return t('field layout');
    }

    /**
     * Returns what the owners of the elements' field layouts are called in the plural, such as “entry types”.
     */
    public static function pluralLayoutOwnerName(): string
    {
        return t('field layouts');
    }

    /**
     * Returns a column for each field in a field layout, as `fieldLayoutColumns()` does for the source's layouts.
     * Columns of nested elements offer these for each of their `$nestedLayouts`.
     *
     * @return list<ExportColumn>
     */
    public static function layoutColumns(FieldLayout $fieldLayout): array
    {
        $columns = [];

        foreach ($fieldLayout->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if ($layoutElement instanceof BaseField) {
                    array_push($columns, ...self::layoutElementColumns($layoutElement));
                }
            }
        }

        return $columns;
    }

    /**
     * @return list<ExportColumn>
     */
    private static function layoutElementColumns(BaseField $layoutElement): array
    {
        if ($layoutElement instanceof CustomField) {
            try {
                $field = $layoutElement->getField();
            } catch (Throwable) {
                return [];
            }

            return [self::customFieldColumn($field, $layoutElement)];
        }

        $parts = match (true) {
            $layoutElement instanceof AddressField => [
                'addressLine1' => t('Address Line 1'),
                'addressLine2' => t('Address Line 2'),
                'addressLine3' => t('Address Line 3'),
                'administrativeArea' => t('Administrative Area'),
                'locality' => t('Locality'),
                'dependentLocality' => t('Dependent Locality'),
                'postalCode' => t('Postal Code'),
                'sortingCode' => t('Sorting Code'),
            ],
            $layoutElement instanceof LatLongField => ['latitude' => t('Latitude'), 'longitude' => t('Longitude')],
            $layoutElement instanceof FullNameField => [
                'fullName' => (string) $layoutElement->label(),
                'firstName' => t('First Name'),
                'lastName' => t('Last Name'),
            ],
            // photos are assets, exported as their own source
            $layoutElement instanceof PhotoField => [],
            default => [$layoutElement->attribute() => (string) $layoutElement->label()],
        };

        return array_map(
            fn (string $attribute, string $label): ExportColumn => ExportColumn::make($attribute, $label)
                ->importAs($attribute)
                ->nativeField($layoutElement)
                ->sensitive($layoutElement->isSensitive()),
            array_keys($parts),
            $parts,
        );
    }

    private static function customFieldColumn(FieldInterface $field, CustomField $layoutElement): ExportColumn
    {
        $handle = $layoutElement->attribute();
        $column = ExportColumn::make(
            $handle,
            (string) $layoutElement->label(),
            function (ElementInterface $element, array $settings) use ($field, $handle): mixed {
                if ($element->getFieldLayout()?->getFieldByHandle($handle) === null) {
                    return null;
                }

                $value = $element->getFieldValue($handle);

                // fields that can redact and hash their values do it themselves, so the values still fit the field
                if ($field instanceof MaskableFieldInterface) {
                    $mask = ExportColumn::fieldMask($settings);

                    if ($mask === ExportMask::Redact->value) {
                        return $field->redactValue($value, $element);
                    }

                    if ($mask === ExportMask::Hash->value) {
                        return $field->hashValue($value, $element);
                    }
                }

                return $field->serializeValueForExport($value, $element, $settings);
            },
        )
            ->aliases("field:$field->uid", "fieldInstance:$layoutElement->uid")
            ->field($field)
            ->settings($field->exportColumnSettings())
            ->sensitive($layoutElement->isSensitive());

        if ($field instanceof ElementContainerFieldInterface) {
            $column->nestedLayouts(array_map(fn (FieldLayoutProviderInterface $provider): array => [
                'label' => $provider instanceof Chippable ? $provider->getUiLabel() : (string) $layoutElement->label(),
                'layout' => $provider->getFieldLayout(),
            ], array_values($field->getFieldLayoutProviders())));
        }

        // nested elements' sensitive data is marked in their own layouts, and masked within each of them
        if (! $layoutElement->isSensitive() && $field instanceof ElementContainerFieldInterface && self::containerHasSensitiveData($field)) {
            $column->masksNested();
        } elseif ($field instanceof FieldType) {
            $column->masks($layoutElement->exportMasks(), $layoutElement->exportMask());
        }

        // Link fields export their values, not their linked elements
        if ($field instanceof EagerLoadingFieldInterface && ! $field instanceof Link) {
            $column->with([['path' => $handle, 'criteria' => ['status' => null]]]);
        }

        return $column;
    }

    /**
     * Returns the keys rows can hold sensitive data under: the keys and aliases of the columns marked as sensitive
     * data, such as `email` and `fieldInstance:{uid}`. Element exporters that shape their own rows remove these.
     *
     * @return list<string>
     */
    public function sensitiveDataKeys(): array
    {
        $keys = [];

        foreach ($this->columns() as $column) {
            if ($column->sensitive) {
                array_push($keys, $column->key, ...$column->aliases);
            }
        }

        return $keys;
    }

    /**
     * Returns the keys of the columns whose nested elements hold sensitive data, such as a Matrix field whose entry
     * types mark fields as sensitive. `sensitiveDataKeys()` includes them too, so an exporter that can't mask nested
     * elements removes them; an exporter that can, such as Expanded, masks them instead.
     *
     * @return list<string>
     */
    public function nestedSensitiveDataKeys(): array
    {
        $keys = [];

        foreach ($this->columns() as $column) {
            if ($column->masksNested) {
                array_push($keys, $column->key, ...$column->aliases);
            }
        }

        return $keys;
    }

    /**
     * Returns whether a field layout marks any of its fields as sensitive data, including the fields of elements
     * nested in it, such as a Matrix field's entries.
     *
     * @param  array<string, true>  $seen  The layouts already checked, keyed by UID, as nested layouts can recur.
     */
    public static function layoutHasSensitiveData(FieldLayout $fieldLayout, array &$seen = []): bool
    {
        foreach ($fieldLayout->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if (! $layoutElement instanceof BaseField) {
                    continue;
                }

                if ($layoutElement->isSensitive()) {
                    return true;
                }

                if (! $layoutElement instanceof CustomField) {
                    continue;
                }

                try {
                    $field = $layoutElement->getField();
                } catch (Throwable) {
                    continue;
                }

                if ($field instanceof ElementContainerFieldInterface && self::containerHasSensitiveData($field, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private static function containerHasSensitiveData(ElementContainerFieldInterface $field, array &$seen = []): bool
    {
        foreach ($field->getFieldLayoutProviders() as $provider) {
            $fieldLayout = $provider->getFieldLayout();
            $key = $fieldLayout->uid ?? (string) spl_object_id($fieldLayout);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if (self::layoutHasSensitiveData($fieldLayout, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the values of an element's custom fields, keyed by handle, as `serializeValueForExport()` gives them
     * with each field's default export settings, or those `$columns` gives it. Container fields export their nested
     * elements' values with this.
     *
     * With `$maskSensitiveData`, the values of the fields the element's layout marks as sensitive data are masked as
     * each field's own settings say (the layout's Export Method, or else the field's own, or Remove), or as
     * `$columns` says, and container fields mask the sensitive data of the elements nested in them the same way.
     *
     * With `$craftFormat`, the values are for the Craft format, as `ExportColumn::CRAFT_FORMAT` describes.
     *
     * @param  array{columnMode?: string, columns?: list<array<string, mixed>>}|null  $columns  Which fields to export,
     *                                                                                          and how, from
     *                                                                                          `ExportColumn::nestedColumns()`.
     * @return array<string, mixed>
     */
    public static function fieldValues(ElementInterface $element, bool $maskSensitiveData = false, bool $craftFormat = false, ?array $columns = null): array
    {
        $values = [];

        foreach ($element->getFieldLayout()?->getCustomFieldElements() ?? [] as $layoutElement) {
            try {
                $field = $layoutElement->getField();
            } catch (Throwable) {
                continue;
            }

            $column = self::customFieldColumn($field, $layoutElement);
            $chosen = ExportColumn::nestedColumn($columns, $column->key);

            if ($chosen === null) {
                continue;
            }

            // nothing is inherited from the column the element is nested in: each field gets its own default mask
            $mask = $maskSensitiveData
                ? ExportMask::resolve([$column], isset($chosen['mask']) ? [$column->key => $chosen['mask']] : [])[$column->key]
                : ExportMask::None;
            $value = $column->value($element, [
                ...$column->resolveSettings(is_array($chosen['settings'] ?? null) ? $chosen['settings'] : []),
                ExportColumn::MASK_SENSITIVE_DATA => $maskSensitiveData && ! ($column->masksNested && $mask === ExportMask::None),
                ExportColumn::CRAFT_FORMAT => $craftFormat,
                ExportColumn::NESTED => is_array($chosen['nested'] ?? null) ? $chosen['nested'] : [],
                ...($column->appliesMask($mask) ? [ExportColumn::FIELD_MASK => $mask instanceof ExportMask ? $mask->value : $mask] : []),
            ]);

            $values[$column->key] = $mask instanceof ExportMask && ! $column->appliesMask($mask) ? $column->mask($value, $mask, $element) : $value;
        }

        return $values;
    }

    /**
     * Masks the attributes of a nested element's exported values that its field layout marks as sensitive data, such
     * as an address's lines or a Matrix entry's title, as each native field's own settings say, or as `$columns`
     * says, and leaves out the attributes of native fields `$columns` leaves out. Custom field values are masked by
     * `fieldValues()`.
     *
     * @param  array<string, mixed>  $values  The element's exported values, keyed by attribute.
     * @param  array{columnMode?: string, columns?: list<array<string, mixed>>}|null  $columns  Which fields to export,
     *                                                                                          and how, from
     *                                                                                          `ExportColumn::nestedColumns()`.
     * @return array<string, mixed>
     */
    public static function maskAttributes(ElementInterface $element, array $values, bool $maskSensitiveData, ?array $columns = null): array
    {
        if (! $maskSensitiveData && $columns === null) {
            return $values;
        }

        foreach ($element->getFieldLayout()?->getTabs() ?? [] as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                if (! $layoutElement instanceof BaseField || $layoutElement instanceof CustomField) {
                    continue;
                }

                foreach (self::layoutElementColumns($layoutElement) as $column) {
                    if (! array_key_exists($column->key, $values)) {
                        continue;
                    }

                    $chosen = ExportColumn::nestedColumn($columns, $column->key);

                    if ($chosen === null) {
                        unset($values[$column->key]);

                        continue;
                    }

                    if (! $maskSensitiveData) {
                        continue;
                    }

                    $mask = ExportMask::resolve([$column], isset($chosen['mask']) ? [$column->key => $chosen['mask']] : [])[$column->key];

                    if ($mask instanceof ExportMask) {
                        $values[$column->key] = $column->mask($values[$column->key], $mask, $element);
                    }
                }
            }
        }

        return $values;
    }

    /**
     * Returns an attribute of each related element, such as the IDs or usernames of an entry's authors.
     *
     * @param  iterable<ElementInterface>  $elements
     * @return list<mixed>
     */
    public static function relatedValues(iterable $elements, string $attribute): array
    {
        $values = [];

        foreach ($elements as $element) {
            $values[] = ExportColumn::normalize(data_get($element, $attribute));
        }

        return $values;
    }

    /**
     * Returns each related element as a reference for the Craft format: its UID, then a readable attribute that Import
     * can match it by when the environments' UIDs differ, such as `['uid' => '…', 'username' => 'jo']`.
     *
     * @param  iterable<ElementInterface>  $elements
     * @return list<array<string, mixed>>
     */
    public static function references(iterable $elements, string $readableAttribute): array
    {
        $references = [];

        foreach ($elements as $element) {
            $references[] = [
                'uid' => $element->uid,
                $readableAttribute => ExportColumn::normalize(data_get($element, $readableAttribute)),
            ];
        }

        return $references;
    }

    /**
     * Returns the handles of what the source is narrowed to, such as an entry's section and entry type, for the
     * Craft format's header.
     *
     * @return array<string, string|null>
     */
    public function scope(): array
    {
        return [];
    }
}
