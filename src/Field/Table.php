<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\Contracts\DefaultableFieldInterface;
use CraftCms\Cms\Field\Contracts\ElementAwareTableCellInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\RelationalFieldInterface;
use CraftCms\Cms\Field\Contracts\TableCellInterface;
use CraftCms\Cms\Field\Contracts\TracksReferencesFieldInterface;
use CraftCms\Cms\Field\Data\ColorData;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\LinkElementLoader;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\TableCells\BaseRelationCell;
use CraftCms\Cms\Field\TableCells\MissingTableCell;
use CraftCms\Cms\Field\TableCells\TableCellContext;
use CraftCms\Cms\Gql\GqlEntityRegistry;
use CraftCms\Cms\Gql\GqlInputSchema;
use CraftCms\Cms\Gql\Types\Generators\TableRowType;
use CraftCms\Cms\Gql\Types\TableRow;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\TableColumns;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Rules\HandleRule;
use DateTimeInterface;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;
use Override;

use function CraftCms\Cms\t;

/**
 * Table represents a Table field.
 *
 * @phpstan-type TableColumnType string
 * @phpstan-type TableOption array{label: string, value: string, default?: bool}
 * @phpstan-type TableColumn array{heading: string, handle?: string|null, type: TableColumnType, width?: int|string, options?: list<TableOption>, settings?: array<string, mixed>}
 * @phpstan-type TableCellValue bool|float|int|string|DateTimeInterface|ColorData|LinkData|ElementQueryInterface|array<string, mixed>|null
 * @phpstan-type TableRowData array<string, TableCellValue>
 *
 * @since 6.0.0
 */
class Table extends Field implements DefaultableFieldInterface, InputSchemaFieldInterface, RelationalFieldInterface, TracksReferencesFieldInterface
{
    /** @var array<string, array<string, true>> */
    private array $columnErrors = [];

    #[Override]
    public static function displayName(): string
    {
        return t('Table');
    }

    #[Override]
    public static function icon(): string
    {
        return 'table';
    }

    #[Override]
    public static function phpType(): string
    {
        return 'array|null';
    }

    /** @return array<string, string> */
    private static function typeOptions(): array
    {
        $options = [];
        foreach (app(TableCellTypes::class)->selectableTypes() as $identity => $type) {
            $options[$identity] = $type::displayName();
        }
        asort($options);

        return $options;
    }

    /** @param array<string, mixed> $column */
    public function cellType(array $column): TableCellInterface
    {
        return app(TableCellTypes::class)->create($column);
    }

    public function hasMissingCellTypes(): bool
    {
        return array_any($this->columns, fn (array $column): bool => $this->cellType($column) instanceof MissingTableCell);
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_JSON;
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $columns = $this->controlColumns($context->element?->getLanguage(), element: $context->element);
        $missing = $this->hasMissingCellTypes();
        $value = $this->controlValues(is_array($context->value) ? $context->value : [], false);

        // Each column draws its cells’ elements from one query, rather than one per cell
        foreach ($columns as $colId => $column) {
            if ($column['control'] instanceof ElementSelect) {
                $column['control']->loadElements(array_column($value, $colId));
            }
        }

        $control = TableControl::make($context->path)
            ->columns($columns)
            ->defaultValues($this->controlValues([$this->defaultRowValues])[0])
            ->allowAdd(! $this->staticRows)
            ->allowDelete(! $this->staticRows)
            ->allowReorder(! $this->staticRows)
            ->addRowLabel(t($this->addRowLabel, category: 'site'))
            ->includeRowId($this->staticRows)
            ->minRows($this->minRows)
            ->maxRows($this->maxRows)
            // Static rows are this field's own, and links and relations to elements are limited to the elements its
            // columns can select, so its values only fit it.
            ->valueScope($this->staticRows || $this->linksToElements($columns) ? ($this->uid ?? static::class) : null)
            ->value($value);

        return $missing ? $control->mode(ControlMode::ReadOnly) : $control;
    }

    /** @param array<string, array<string, mixed>> $columns */
    private function linksToElements(array $columns): bool
    {
        return array_any($columns, fn (array $column): bool => $column['control'] instanceof ElementSelect || array_any(
            $column['control']->props()['types'] ?? [],
            fn (mixed $type): bool => ($type['kind'] ?? null) === 'element',
        ));
    }

    /**
     * @param  array<array<string, mixed>>  $rows
     * @return array<array<string, mixed>>
     */
    private function controlValues(array $rows, bool $normalize = true): array
    {
        if ($this->hasMissingCellTypes()) {
            return $rows;
        }

        if (! $normalize) {
            $this->loadRelationCellIds($rows);
        }

        $cells = array_map($this->cellType(...), $this->columns);
        foreach ($rows as &$row) {
            foreach ($cells as $id => $cell) {
                if (! array_key_exists($id, $row)) {
                    continue;
                }
                $value = $normalize ? $cell->normalizeValue($row[$id]) : $row[$id];
                $row[$id] = $cell->uiControl(new TableCellContext([$id], $value))->getValue();
            }
        }

        return $rows;
    }

    /** @return array<string, array<string, mixed>> */
    private function controlColumns(?string $locale = null, bool $editableHeadings = false, ?ElementInterface $element = null): array
    {
        $columns = [];
        foreach ($this->columns as $id => $column) {
            if ($editableHeadings && $column['type'] === 'heading') {
                $column['type'] = 'singleline';
            }
            $column['heading'] = t($column['heading'] ?? '', category: 'site', locale: $locale);
            $column['control'] = $this->cellType($column)->uiControl(new TableCellContext('value', locale: $locale, element: $element));
            $columns[$id] = $column;
        }

        return $columns;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $columnUis = [];
        $types = [];
        foreach (self::typeOptions() as $identity => $label) {
            $types[] = ['value' => $identity, 'label' => $label];
        }
        foreach ($this->columns as $id => $column) {
            $ui = $this->cellType($column)->settingsUi(new UiContext(values: $column));
            if ($ui !== null) {
                $columnUis[$id] = $ui;
            }
        }
        $defaultColumns = $this->controlColumns(editableHeadings: true);
        $columnsControl = TableColumns::make('columns')
            ->cellTypes($types)
            ->columnUis($columnUis)
            ->errors($this->columnErrors)
            ->value($this->columns)
            ->reactive();
        if ($this->hasMissingCellTypes()) {
            $columnsControl->mode(ControlMode::ReadOnly);
        }

        return Ui::make([
            UiField::make(t('Columns'))
                ->instructions(t('Define the columns your table should have.'))
                ->control($columnsControl),
            Group::make('table-default-values', [
                UiField::make(t('Default Values'))
                    ->instructions(t('Define the default values for the field.'))
                    ->control(TableControl::make('defaults')
                        ->columns($defaultColumns)
                        ->allowAdd()
                        ->allowDelete()
                        ->allowReorder()
                        ->includeRowId($this->staticRows)
                        ->value($this->controlValues($this->defaults ?? []))
                        ->mode($this->hasMissingCellTypes() ? ControlMode::ReadOnly : ControlMode::Editable)),
                UiField::make(t('Default Row Values'))
                    ->instructions(t('Define the default values for new rows.'))
                    ->control(TableControl::make('defaultRowValues')
                        ->columns($defaultColumns)
                        ->minRows(1)
                        ->maxRows(1)
                        ->value($this->controlValues([$this->defaultRowValues]))
                        ->mode($this->hasMissingCellTypes() ? ControlMode::ReadOnly : ControlMode::Editable)),
            ])->dependsOn('settings.columns'),
            UiField::make(t('Static Rows'))
                ->instructions(t('Whether the table rows should be restricted to those defined by the “Default Values” setting.'))
                ->control(Lightswitch::make('staticRows')->value($this->staticRows)),
            UiField::make(t('Min Rows'))
                ->instructions(t('The minimum number of rows the field is allowed to have.'))
                ->control(Number::make('minRows')->min(0)->value($this->minRows)),
            UiField::make(t('Max Rows'))
                ->instructions(t('The maximum number of rows the field is allowed to have.'))
                ->control(Number::make('maxRows')->min(0)->value($this->maxRows)),
            UiField::make(t('Add Row Label'))
                ->instructions(t('Insert the button label for adding a new row to the table.'))
                ->control(Text::make('addRowLabel')->value($this->addRowLabel)),
        ]);
    }

    /**
     * @var bool Whether the rows should be static.
     */
    public bool $staticRows = false;

    /**
     * @var string|null Custom add row button label
     */
    public ?string $addRowLabel = null;

    /**
     * @var int|null Maximum number of Rows allowed
     */
    public ?int $maxRows = null;

    /**
     * @var int|null Minimum number of Rows allowed
     */
    public ?int $minRows = null;

    /** @var array<string, TableColumn> The columns that should be shown in the table */
    public array $columns = [
        'col1' => [
            'heading' => '',
            'handle' => '',
            'type' => 'singleline',
        ],
    ];

    /** @var list<TableRowData>|null The default row values that new elements should have */
    public ?array $defaults = [[]];

    /** @var TableRowData The default values for newly added rows */
    public array $defaultRowValues = [];

    public function __construct($config = [])
    {
        // Config normalization
        if (array_key_exists('columns', $config)) {
            if (! is_array($config['columns'])) {
                unset($config['columns']);
            } else {
                foreach ($config['columns'] as $colId => &$column) {
                    // If the column doesn't specify a type, then it probably wasn't meant to be submitted
                    if (! isset($column['type'])) {
                        unset($config['columns'][$colId]);

                        continue;
                    }

                    if ($column['type'] === 'select') {
                        if (! isset($column['options'])) {
                            $column['options'] = [];
                        } elseif (is_string($column['options'])) {
                            $column['options'] = Json::decode($column['options']);
                        }
                    }
                }
                unset($column);
            }
        }

        if (isset($config['defaults'])) {
            if (! is_array($config['defaults'])) {
                $config['defaults'] = (! empty($config['id']) || $config['defaults'] === '') ? [] : [[]];
            } else {
                // Make sure the array is non-associative and with incrementing keys
                $config['defaults'] = array_values($config['defaults']);
            }
        }

        if (isset($config['defaultRowValues'])) {
            $defaultRowValues = $config['defaultRowValues'];

            $config['defaultRowValues'] = match (true) {
                ! is_array($defaultRowValues) => [],
                count($defaultRowValues) === 1
                    && is_array($defaultRowValues[0] ?? null) => $defaultRowValues[0],
                default => $defaultRowValues,
            };
        }

        // handle some default cell values
        if (! empty($config['columns'])) {
            foreach ($config['columns'] as $colId => $col) {
                // Convert default date cell values to ISO8601 strings, assuming submitted ones are local to the site
                if (in_array($col['type'], ['date', 'time'], true)) {
                    if (isset($config['defaults'])) {
                        foreach ($config['defaults'] as &$row) {
                            if (isset($row[$colId])) {
                                $row[$colId] = DateTimeHelper::toIso8601(DateTimeHelper::toDateTime($row[$colId], true)) ?: null;
                            }
                        }
                        unset($row);
                    }
                    if (isset($config['defaultRowValues'][$colId])) {
                        $config['defaultRowValues'][$colId] = DateTimeHelper::toIso8601(DateTimeHelper::toDateTime($config['defaultRowValues'][$colId], true)) ?: null;
                    }
                }
            }
        }

        // remove unused settings
        unset($config['columnType']);

        parent::__construct($config);

        $this->addRowLabel ??= t('Add a row');

        if ($this->staticRows) {
            $this->minRows = null;
            $this->maxRows = null;
        }
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'minRows' => ['nullable', Rule::when(fn ($input): bool => $input->maxRows > 0, ['lte:maxRows']), 'integer', 'min:0'],
            'maxRows' => ['nullable', Rule::when(fn ($input): bool => $input->minRows > 0, ['gte:minRows']), 'integer', 'min:0'],
        ]);
    }

    public function afterValidate(?Validator $validator = null): void
    {
        $this->columnErrors = [];
        $typeOptions = self::typeOptions();

        $persistedColumns = null;
        foreach ($this->columns as $colId => &$col) {
            if (! isset($typeOptions[$col['type']])) {
                $persistedColumns ??= $this->id !== null
                    ? (FieldModel::query()->whereKey($this->id)->value('settings')['columns'] ?? [])
                    : [];
                if (($persistedColumns[$colId] ?? null) === $col) {
                    continue;
                }
                $this->columnErrors[$colId]['type'] = true;
                $validator?->errors()->add('columns', t('The selected table cell type is unavailable.'));
            } else {
                $cell = $this->cellType($col);
                if (! $cell->validate()) {
                    foreach ($cell->errors()->getMessages() as $attribute => $messages) {
                        $setting = explode('.', $attribute)[0];
                        $prefix = ! array_key_exists($setting, $col) && array_key_exists($setting, $col['settings'] ?? [])
                            ? "columns.{$colId}.settings"
                            : "columns.{$colId}";
                        $this->columnErrors[$colId][$attribute] = true;

                        foreach ($messages as $message) {
                            $validator?->errors()->add("{$prefix}.{$attribute}", $message);
                        }
                    }
                }
            }

            if (empty($col['handle'])) {
                continue;
            }

            $error = null;

            if (! preg_match('/^'.HandleRule::$handlePattern.'$/', (string) $col['handle'])) {
                $error = t('“{handle}” isn’t a valid handle.', [
                    'handle' => $col['handle'],
                ]);
            } elseif (preg_match('/^col\d+$/', (string) $col['handle'])) {
                $error = t('Column handles can’t be in the format “{format}”.', [
                    'format' => 'colX',
                ]);
            }

            if ($error) {
                $this->columnErrors[$colId]['handle'] = true;
                $validator?->errors()->add('columns', $error);
            }
        }
    }

    /**
     * @return bool whether minRows was set
     */
    public function hasMinRows(): bool
    {
        return (bool) $this->minRows;
    }

    /**
     * @return bool whether maxRows was set
     */
    public function hasMaxRows(): bool
    {
        return (bool) $this->maxRows;
    }

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if (! parent::beforeSave($isNew)) {
            return false;
        }

        if ($this->staticRows && ! empty($this->defaults)) {
            // make sure the default rows have IDs assigned
            foreach ($this->defaults as &$row) {
                $row['rowId'] ??= Str::uuid()->toString();
            }
        }

        return true;
    }

    #[Override]
    public function useFieldset(): bool
    {
        return true;
    }

    /** @return list<TableRowData>|null */
    public function getDefaultValue(): ?array
    {
        return $this->defaults;
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            fn (
                string $attribute,
                mixed $value,
                Closure $fail,
            ) => $this->validateTableData($value, $fail, $attribute),
        ];
    }

    public function validateTableData(mixed $value, Closure $fail, ?string $attribute = null): void
    {
        if (empty($value)) {
            return;
        }

        if ($this->columns === [] || $this->hasMissingCellTypes()) {
            return;
        }

        $this->loadRelationCellIds($value);

        $invalid = false;
        foreach ($value as $rowIndex => &$row) {
            foreach ($this->columns as $colId => $col) {
                if (is_string($row[$colId] ?? null)) {
                    // Trim the value before validating
                    $row[$colId] = trim($row[$colId]);
                }

                foreach ($this->cellErrors($col, $row[$colId] ?? null) as $message) {
                    $invalid = true;
                    if ($attribute === null) {
                        $fail($message);
                    } else {
                        $fail("$attribute.$rowIndex.$colId", $message);
                    }
                }
            }
        }

        if ($invalid && $attribute !== null) {
            $fail($attribute, t('One or more table cells contain invalid values.'));
        }
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->_normalizeValueInternal($value, $element, false);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->hasMissingCellTypes()) {
            return $element?->getFieldValue($this->handle);
        }

        return $this->_normalizeValueInternal($value, $element, true);
    }

    /** @return list<TableRowData>|null */
    private function _normalizeValueInternal(mixed $value, ?ElementInterface $element, bool $fromRequest): ?array
    {
        if ($this->columns === []) {
            return null;
        }

        if ($this->hasMissingCellTypes()) {
            $value = is_string($value) ? Json::decodeIfJson($value) : $value;

            return is_array($value) ? $value : null;
        }

        $defaults = $this->defaults ?? [];

        // Apply static translations
        foreach ($defaults as &$row) {
            foreach ($this->columns as $colId => $col) {
                if ($col['type'] === 'heading' && isset($row[$colId])) {
                    $row[$colId] = t($row[$colId], category: 'site', locale: $element?->getLanguage());
                }
            }
        }

        if (is_string($value) && ! empty($value)) {
            $value = Json::decodeIfJson($value);
        } elseif ($value === null && ($this->isFresh($element) || $this->staticRows)) {
            $value = $defaults;
        }

        if (! is_array($value)) {
            $value = [];
        }

        // Normalize the values and make them accessible from both the col IDs and the handles
        $value = array_values(array_filter($value, is_array(...)));

        if ($this->staticRows) {
            // get the order of the default rows
            $order = Arr::pluck($this->defaults ?? [], 'rowId');
            $missingValueRowIds = null;

            if (! empty($order)) {
                // if there's no rowIds, add them
                if (Arr::containsRecursive($value, 'rowId') === false) {
                    $value = array_slice($value, 0, count($order));
                    foreach ($value as $key => &$row) {
                        $row['rowId'] = $order[$key];
                    }
                }

                // the rowIds present in the $value array
                $usedValueRowIds = Arr::pluck($value, 'rowId');

                // if the field has a set order
                $missingValueRowIds = array_values(array_diff($order, $usedValueRowIds));
                $leftoverValueRowIds = array_diff($usedValueRowIds, $order);

                // if the rowId is missing from the defaults - remove it from the $value array
                foreach ($leftoverValueRowIds as $key => $rowId) {
                    unset($value[$key]);
                }
            }

            $valueRows = count($value);
            $totalRows = count($defaults);

            // if we have too few rows
            if ($valueRows < $totalRows) {
                if ($missingValueRowIds === null) {
                    $value = array_pad($value, $totalRows, []);
                } else {
                    // if we have the missing value rowIds - add them in places where settings rowId doesn't exist in the $value array
                    while (count($value) < $totalRows) {
                        $value[] = ['rowId' => reset($missingValueRowIds)];
                        array_shift($missingValueRowIds);
                    }
                }
            }

            if (! empty($order)) {
                // sort as per the field's settings
                usort($value, function (array $a, array $b) use ($order) {
                    $posA = array_search($a['rowId'], $order);
                    $posB = array_search($b['rowId'], $order);

                    return $posA - $posB;
                });
            }

            // now that we've sorted the rows, if we have too many rows - splice
            if ($valueRows > $totalRows) {
                array_splice($value, $totalRows);
            }
        }

        // If the value is still empty, return null
        if (empty($value)) {
            return null;
        }

        $cells = array_map($this->cellType(...), $this->columns);
        $cellValues = [];

        foreach ($value as $rowIndex => &$row) {
            foreach ($this->columns as $colId => $col) {
                if ($col['type'] === 'heading') {
                    $cellValue = $defaults[$rowIndex][$colId] ?? '';
                } elseif (array_key_exists($colId, $row)) {
                    $cellValue = $row[$colId];
                } elseif (! empty($col['handle']) && array_key_exists((string) $col['handle'], $row)) {
                    $cellValue = $row[$col['handle']];
                } else {
                    $cellValue = null;
                }
                $row[$colId] = $cellValues[] = $cells[$colId]->normalizeValue($cellValue, $fromRequest);
            }
        }
        unset($row);

        // Before localizing, which loads the linked elements
        LinkElementLoader::attach($cellValues);

        // Query related elements in the element’s site, as relation fields do. Values propagated
        // from another site share their queries with it, so those are cloned before they’re changed.
        if ($element !== null && $element::isLocalized()) {
            foreach ($value as &$row) {
                foreach ($cells as $colId => $cell) {
                    if ($cell instanceof BaseRelationCell && $row[$colId] instanceof ElementQueryInterface && $row[$colId]->siteId !== $element->siteId) {
                        $row[$colId] = $cell->inSite($row[$colId], $element->siteId);
                    }
                }
            }
            unset($row);
        }

        if ($element && $this->isPropagatingAcrossTranslations($element)) {
            foreach ($cells as $colId => $cell) {
                if ($cell instanceof ElementAwareTableCellInterface) {
                    $localized = $cell->localizeValues(array_column($value, $colId), $element);
                    foreach ($value as $rowIndex => &$row) {
                        $row[$colId] = $localized[$rowIndex];
                    }
                    unset($row);
                }
            }
        }

        foreach ($value as &$row) {
            foreach ($this->columns as $colId => $col) {
                if (! empty($col['handle'])) {
                    $row[$col['handle']] = $row[$colId];
                }
            }
        }
        unset($row);

        return $value;
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if (! is_array($value) || $this->columns === []) {
            return null;
        }

        if ($this->hasMissingCellTypes()) {
            return $value;
        }

        $this->loadRelationCellIds($value);

        $serialized = [];
        $supportsMb4 = DB::supportsMb4();

        foreach ($value as $row) {
            $serializedRow = [];
            foreach ($this->columns as $colId => $column) {
                if ($column['type'] === 'heading') {
                    continue;
                }

                $value = $row[$colId] ?? null;

                if (is_string($value)) {
                    $value = Str::escapeShortcodes($value);
                    if (! $supportsMb4) {
                        $value = Str::emojiToShortcodes($value);
                    }
                }

                $serializedRow[$colId] = $this->cellType($column)->serializeValue($value);
            }
            $serialized[] = $serializedRow;
        }

        return $serialized;
    }

    #[Override]
    public function serializeValueForDb(mixed $value, ElementInterface $element): mixed
    {
        if (! is_array($value) || $this->columns === []) {
            return null;
        }

        if ($this->hasMissingCellTypes()) {
            return $value;
        }

        $this->loadRelationCellIds($value);

        $serialized = [];
        $supportsMb4 = DB::supportsMb4();

        foreach ($value as $row) {
            $serializedRow = [];
            foreach ($this->columns as $colId => $column) {
                if ($column['type'] === 'heading') {
                    continue;
                }

                $value = $row[$colId] ?? null;

                if (is_string($value) && ! $supportsMb4) {
                    $value = Str::emojiToShortcodes(Str::escapeShortcodes($value));
                }

                $serializedRow[$colId] = $this->cellType($column)->serializeValue($value, true);
            }

            // if the table has static rows, store the rowId too
            if ($this->staticRows) {
                if (isset($row['rowId'])) {
                    $serializedRow['rowId'] = $row['rowId'];
                }
            }

            $serialized[] = $serializedRow;
        }

        return $serialized;
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if (! is_array($value) || $this->columns === []) {
            return '';
        }

        $keywords = [];

        foreach ($value as $row) {
            foreach ($this->columns as $colId => $column) {
                if (! $this->cellType($column) instanceof MissingTableCell) {
                    $keywords[] = $this->cellType($column)->searchKeywords($row[$colId] ?? null);
                }
            }
        }

        return implode(' ', $keywords);
    }

    public function getReferenceTargetIds(ElementInterface $element): array
    {
        $value = $element->getFieldValue($this->handle);
        if (! is_array($value)) {
            return [];
        }

        $targetIds = [];
        foreach ($this->referenceCells() as $colId => $cell) {
            foreach ($value as $row) {
                array_push($targetIds, ...$cell->referenceTargetIds($row[$colId] ?? null));
            }
        }

        return array_values(array_unique($targetIds));
    }

    public function replaceReferences(ElementInterface $element, array $oldTargetIds, int $newTargetId): bool
    {
        return $this->replaceCellReferences($element, $this->referenceCells(), $oldTargetIds, $newTargetId);
    }

    /**
     * Relations in relation cells are stored per site, as field references are, so changing the field’s translation
     * method never leaves them with the wrong site.
     */
    public function localizeRelations(): bool
    {
        return true;
    }

    public function forceUpdateRelations(ElementInterface $element): bool
    {
        return false;
    }

    public function getRelationTargetIds(ElementInterface $element): array
    {
        $value = $element->getFieldValue($this->handle);
        if (! is_array($value)) {
            return [];
        }

        $targetIds = [];
        foreach ($this->relationCells() as $colId => $cell) {
            foreach ($value as $row) {
                array_push($targetIds, ...$cell->relationTargetIds($row[$colId] ?? null));
            }
        }

        return array_values(array_unique($targetIds));
    }

    /**
     * Replaces the given elements with a new one in the relation cells, as relation fields’ values are replaced when
     * elements are merged or deleted.
     *
     * @param  int[]  $oldTargetIds
     */
    public function replaceRelations(ElementInterface $element, array $oldTargetIds, int $newTargetId): bool
    {
        return $this->replaceCellReferences($element, $this->relationCells(), $oldTargetIds, $newTargetId);
    }

    /**
     * @param  array<string, ElementAwareTableCellInterface>  $cells
     * @param  int[]  $oldTargetIds
     */
    private function replaceCellReferences(ElementInterface $element, array $cells, array $oldTargetIds, int $newTargetId): bool
    {
        $value = $element->getFieldValue($this->handle);
        if (! is_array($value)) {
            return false;
        }

        $replaced = false;
        foreach ($cells as $colId => $cell) {
            $handle = $this->columns[$colId]['handle'] ?? null;

            foreach ($value as &$row) {
                $newCellValue = $cell->replaceReferences($row[$colId] ?? null, $oldTargetIds, $newTargetId);
                if ($newCellValue === null) {
                    continue;
                }

                $row[$colId] = $newCellValue;
                if ($handle) {
                    $row[$handle] = $newCellValue;
                }
                $replaced = true;
            }
            unset($row);
        }

        if ($replaced) {
            $element->setFieldValue($this->handle, $value);
        }

        return $replaced;
    }

    /**
     * Checks which related elements exist for each relation column’s cells at once, rather than cell by cell.
     *
     * @param  array<array-key, mixed>  $value
     */
    private function loadRelationCellIds(array $value): void
    {
        foreach ($this->relationCells() as $colId => $cell) {
            $cell->loadExistingIds(array_column($value, $colId));
        }
    }

    /** @return array<string, BaseRelationCell> */
    private function relationCells(): array
    {
        return array_filter(
            array_map($this->cellType(...), $this->columns),
            fn (TableCellInterface $cell): bool => $cell instanceof BaseRelationCell,
        );
    }

    /**
     * Returns the cells whose element references are tracked as field references. Relation cells are tracked as
     * relations instead, and replaced along with them.
     *
     * @return array<string, ElementAwareTableCellInterface>
     */
    private function referenceCells(): array
    {
        return array_filter(
            array_map($this->cellType(...), $this->columns),
            fn (TableCellInterface $cell): bool => $cell instanceof ElementAwareTableCellInterface && ! $cell instanceof BaseRelationCell,
        );
    }

    #[Override]
    public function getContentGqlType(): Type
    {
        $type = TableRowType::generateType($this);

        return Type::listOf($type);
    }

    #[Override]
    public function getContentGqlMutationArgumentType(): Type
    {
        $typeName = $this->handle.'_TableRowInput';

        $type = GqlEntityRegistry::getOrCreate($typeName, fn (): InputObjectType => new InputObjectType([
            'name' => $typeName,
            'description' => sprintf('Defines a row within the “%s” Table field’s data.', $this->name),
            'fields' => fn (): array => TableRow::prepareRowFieldDefinition($this->columns, input: true),
        ]));

        if (! $type instanceof InputObjectType) {
            throw new LogicException("The $typeName GraphQL entity must be an input object type.");
        }

        return Type::listOf($type);
    }

    /**
     * @param  array<string, mixed>  $column
     * @return list<string>
     */
    private function cellErrors(array $column, mixed $value): array
    {
        $cell = $this->cellType($column);
        $rules = $cell->getValueRules();
        if ($rules === []) {
            return [];
        }

        return ValidatorFacade::make(
            ['value' => $cell->serializeValue($value)],
            ['value' => $rules],
            attributes: ['value' => ($column['heading'] ?? '') !== '' ? $column['heading'] : t('Value')],
        )->errors()->get('value');
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        return GqlInputSchema::fromType($this->getContentGqlMutationArgumentType());
    }
}
