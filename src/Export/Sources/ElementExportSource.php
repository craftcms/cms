<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Sources;

use Closure;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Link;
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
     * @var list<FieldLayout>|null The field layouts to offer columns for; all of the element type's by default.
     */
    protected ?array $fieldLayouts = null;

    private ?ElementQueryInterface $query = null;

    /**
     * @param  array<string, mixed>  $settings
     * @param  class-string<ElementInterface>|null  $elementType  The element type, for this class itself; subclasses
     *                                                            name theirs in `targetClass()`.
     */
    public function __construct(array $settings = [], ?string $elementType = null)
    {
        $elementType ??= static::targetClass();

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
        return ['site', 'condition', 'status', 'orderBy', 'offset', 'limit', 'includeDrafts'];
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

        $fieldLayouts = Fields::getLayoutsByType($this->elementType)->values()->all();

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
            $batchQuery = (clone $query)->offset(null)->limit(null)->whereIn('elements.id', $ids);

            foreach ($with as $path) {
                $batchQuery->andWith($path);
            }

            $elements = [];

            foreach ($batchQuery->all() as $element) {
                $elements[$element->id] ??= $element;
            }

            foreach ($ids as $id) {
                if (isset($elements[$id])) {
                    yield $elements[$id];
                }
            }
        }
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
            ExportColumn::make('uid', t('UID')),
        ];

        if ($elementType::hasTitles()) {
            $columns[] = ExportColumn::make('title', t('Title'));
        }

        if ($elementType::hasUris()) {
            $columns[] = ExportColumn::make('slug', t('Slug'));
            $columns[] = ExportColumn::make('uri', t('URI'));
            $columns[] = ExportColumn::make('url', t('URL'), fn (ElementInterface $element): ?string => $element->getUrl())
                ->aliases('link');
        }

        $columns[] = ExportColumn::make('status', t('Status'), fn (ElementInterface $element): ?string => $element->getStatus());
        $columns[] = ExportColumn::make('enabled', t('Enabled'));

        if ($this->includeDrafts && $elementType::hasDrafts()) {
            $columns[] = ExportColumn::make('draft', t('Draft'), fn (ElementInterface $element): bool => $element->getIsDraft());
        }

        $columns[] = ExportColumn::make('dateCreated', t('Date Created'));
        $columns[] = ExportColumn::make('dateUpdated', t('Date Updated'));

        if ($elementType::isLocalized()) {
            $columns[] = ExportColumn::make('siteHandle', t('Site'), fn (ElementInterface $element): string => $element->getSite()->handle);
        }

        return [...$columns, ...$this->typeColumns(), ...$this->fieldLayoutColumns()];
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
            foreach ($fieldLayout->getTabs() as $tab) {
                foreach ($tab->getElements() as $layoutElement) {
                    if (! $layoutElement instanceof BaseField) {
                        continue;
                    }

                    array_push($columns, ...$this->layoutElementColumns($layoutElement));
                }
            }
        }

        return $columns;
    }

    /**
     * @return list<ExportColumn>
     */
    private function layoutElementColumns(BaseField $layoutElement): array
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
            fn (string $attribute, string $label): ExportColumn => ExportColumn::make($attribute, $label),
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
            fn (ElementInterface $element, array $settings): mixed => $element->getFieldLayout()?->getFieldByHandle($handle) !== null
                ? $field->serializeValueForExport($element->getFieldValue($handle), $element, $settings)
                : null,
        )
            ->aliases("field:$field->uid", "fieldInstance:$layoutElement->uid")
            ->settings($field->exportColumnSettings());

        // Link fields export their values, not their linked elements
        if ($field instanceof EagerLoadingFieldInterface && ! $field instanceof Link) {
            $column->with([['path' => $handle, 'criteria' => ['status' => null]]]);
        }

        return $column;
    }

    /**
     * Returns the values of an element's custom fields, keyed by handle, as `serializeValueForExport()` gives them
     * with each field's default export settings. Container fields export their nested elements' values with this.
     *
     * @return array<string, mixed>
     */
    public static function fieldValues(ElementInterface $element): array
    {
        $values = [];

        foreach ($element->getFieldLayout()?->getCustomFieldElements() ?? [] as $layoutElement) {
            try {
                $field = $layoutElement->getField();
            } catch (Throwable) {
                continue;
            }

            $column = self::customFieldColumn($field, $layoutElement);
            $values[$column->key] = $column->value($element, $column->resolveSettings([]));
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
}
