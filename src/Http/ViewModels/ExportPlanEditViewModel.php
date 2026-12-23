<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use CraftCms\Cms\Export\Data\ExportColumnSetting;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Http\Controllers\Export\ExportPlansController;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Controls\Checkbox;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ExportColumns;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Scope;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Ui\UiResolver;

use function CraftCms\Cms\t;

/**
 * The export plan edit screen: name and handle, the source and its settings, the columns, the transformer, and the
 * format.
 *
 * @since 6.0.0
 */
class ExportPlanEditViewModel extends ViewModel
{
    /** How many of the plan's latest runs its Activity panel lists. */
    private const int RUNS_SHOWN = 4;

    public function __construct(
        private readonly ExportPlan $plan,
        private readonly UiResolver $uiResolver,
        private readonly bool $readOnly = false,
        private readonly bool $canExportSensitiveData = false,
        private readonly bool $canRun = false,
    ) {}

    public function ui(): UiPayload
    {
        $step = $this->plan->step;
        $source = $step?->source;
        $handle = Handle::make('handle');

        if ($this->plan->uid === null) {
            $handle->source('name');
        }

        $nodes = [
            HiddenField::make('uid'),
            Field::make(t('Name'), Text::make('name')->autofocus())->required(),
            Field::make(t('Handle'), $handle)
                ->instructions(t('How you’ll refer to this export plan in the code and on the command line.'))
                ->required(),
            Field::make(t('Description'), Textarea::make('description')),
            Field::make(t('Source'), Choice::make('type')
                ->options($this->sourceOptions())
                ->placeholder(t('Choose a source'))
                ->reactive())
                ->instructions(t('What the plan exports.'))
                ->required(),
        ];

        if ($source !== null) {
            $nodes[] = Scope::make('settings', $source->settingsUi());
            $nodes[] = Field::make(t('Columns'), Checkbox::make('allColumns')->label(t('Export all columns'))->reactive())
                ->instructions(t('Includes the columns of fields added later. Uncheck it to choose which columns to export.'));
            $nodes[] = Field::make(t('Column settings'), $this->columnsControl('columns', $source->columns(), $step->columnMode === ExportColumnMode::Chosen, []))
                ->labelSrOnly()
                ->instructions(t('Columns are exported in the order listed here. Leave a header label blank to use the column’s name. Sensitive data is masked as its field’s Export Method says, or removed, unless you choose another way to mask it. Use “Choose fields” to choose which fields of nested elements, such as a Matrix field’s entries, to export, and how.'));

            $nodes[] = Field::make(t('Transformer'), Text::make('transformer')->placeholder('App\\Export\\MyTransformer')->monospace())
                ->instructions(t('The class name of a transformer that reshapes each row, if any.'));
            $nodes[] = Field::make(t('Batch Size'), Number::make('batchSize')->min(1)->size(5)->placeholder((string) ExportStep::DEFAULT_BATCH_SIZE))
                ->instructions(t('How many items each queue job exports.'));
        }

        $formatClass = app(ExportFormats::class)->get($this->plan->format);
        $nodes[] = Field::make(t('Format'), Choice::make('format')
            ->options(app(ExportFormats::class)->types()
                ->map(fn (string $format): array => ['label' => $format::displayName(), 'value' => $format::extension()])
                ->values()
                ->all())
            ->withoutPlaceholder()
            ->reactive())
            ->required();

        if ($formatClass !== null) {
            $nodes[] = Scope::make('formatSettings', $formatClass::settingsUi($this->plan->formatSettings));
        }

        return $this->uiResolver->resolve(Ui::make($nodes), new UiContext(
            values: $this->values(),
            errors: $this->plan->errors()->getMessages(),
            mode: $this->readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
            refreshable: ! $this->readOnly,
        ));
    }

    /** Why the page only shows the plan, for a plan registered in code. */
    public function readOnlyNotice(): ?string
    {
        return $this->plan->isEditable() || $this->plan->uid === null && $this->plan->handle === null
            ? null
            : t('This export plan is registered in code, so it can’t be edited here.');
    }

    /**
     * What running the plan from its page posts: a saved plan's UID, or a code-registered plan's handle. Missing when
     * the plan isn't saved yet, or the user can't run export plans.
     *
     * @return array{uid: string}|array{handle: string}|null
     */
    public function runTarget(): ?array
    {
        return match (true) {
            ! $this->canRun => null,
            $this->plan->isEditable() => $this->plan->uid !== null ? ['uid' => $this->plan->uid] : null,
            default => $this->plan->handle !== null ? ['handle' => $this->plan->handle] : null,
        };
    }

    /**
     * The plan's latest runs, newest first, with how many it has kept and where they're all listed, for its Activity
     * panel. Missing until the plan is saved.
     *
     * @return array{latest: list<array<string, mixed>>, count: int, url: string}|null
     */
    public function runs(): ?array
    {
        if ($this->plan->isEditable() ? $this->plan->uid === null : $this->plan->handle === null) {
            return null;
        }

        $exportRuns = app(ExportRuns::class);

        return [
            'latest' => $exportRuns->latest($this->plan, self::RUNS_SHOWN, request()->craftUser()),
            'count' => $exportRuns->forPlan($this->plan)->count(),
            'url' => route('craft.cp.export.activity', ['plan' => $this->plan->handle]),
        ];
    }

    /** @return array{method: 'post', url: string}|null */
    public function submit(): ?array
    {
        return $this->readOnly ? null : ['method' => 'post', 'url' => action([ExportPlansController::class, 'store'])];
    }

    public function refreshUrl(): ?string
    {
        return $this->readOnly ? null : action([ExportPlansController::class, 'renderUi']);
    }

    /**
     * Returns the form's values for a plan.
     *
     * @return array<string, mixed>
     */
    private function values(): array
    {
        $step = $this->plan->step;

        return [
            'uid' => $this->plan->uid,
            'name' => $this->plan->name,
            'handle' => $this->plan->handle,
            'description' => $this->plan->description,
            // `?->` doesn't reach `::class`, so a new plan, which has no step, needs the check
            'type' => $step !== null ? $step->source::class : null,
            'settings' => $step?->source->settings() ?? [],
            'allColumns' => $step === null || $step->columnMode === ExportColumnMode::All,
            'columns' => $step !== null
                ? self::columnRows($step->source->columns(), $step->columnMode, $step->columns, $this->canExportSensitiveData)
                : [],
            'transformer' => $step?->transformer instanceof BaseExportTransformer
                ? $step->transformer::class
                : $step?->transformer,
            'batchSize' => $step?->batchSize,
            'format' => $this->plan->format,
            'formatSettings' => $this->plan->formatSettings,
        ];
    }

    /**
     * Returns the slideout for the fields of a column's nested elements, such as a Matrix field's entries: for each of
     * their field layouts, whether to export all its fields, and a table of them.
     *
     * @param  list<string>  $path  The column's path: its key, and for a column of nested elements within another,
     *                              the UID of the field layout it's in and its key, for each level.
     * @param  array<string, mixed>  $nested  How the column exports its nested fields, as `ExportColumn::NESTED`
     *                                        describes.
     */
    public function nestedUi(ExportColumn $column, array $path, array $nested): UiPayload
    {
        $nodes = [];
        $values = [];

        foreach ($column->nestedLayouts as $uid => ['label' => $label, 'layout' => $layout]) {
            $mode = ($nested[$uid]['columnMode'] ?? null) === ExportColumnMode::Chosen->value ? ExportColumnMode::Chosen : ExportColumnMode::All;
            $columns = ElementExportSource::layoutColumns($layout);
            $values['nested'][$uid] = [
                'all' => $mode === ExportColumnMode::All,
                'columns' => self::columnRows($columns, $mode, is_array($nested[$uid]['columns'] ?? null) ? $nested[$uid]['columns'] : [], $this->canExportSensitiveData, nested: true),
            ];

            if (count($column->nestedLayouts) > 1) {
                $nodes[] = Heading::make("layout-$uid", $label)->level(3);
            }

            $nodes[] = Field::make(null, Checkbox::make(['nested', $uid, 'all'])->label(t('Export all fields'))->reactive())
                ->instructions(t('Includes fields added later. Uncheck it to choose which fields to export.'));
            $nodes[] = Field::make(t('{name} fields', ['name' => $label]), $this->columnsControl(['nested', $uid, 'columns'], $columns, $mode === ExportColumnMode::Chosen, [...$path, $uid], $column->masksNested))
                ->labelSrOnly()
                ->instructions($column->masksNested
                    ? t('Sensitive data is masked as its field’s Export Method says, or removed, unless you choose another way to mask it. These masks apply while the {column} column is set to “{mask}”.', [
                        'column' => $column->label,
                        'mask' => ExportMask::EachField->label(),
                    ])
                    : null);
        }

        return $this->uiResolver->resolve(Ui::make($nodes), new UiContext(
            values: $values,
            mode: $this->readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
            refreshable: ! $this->readOnly,
        ));
    }

    /**
     * Returns the column at a path, as `nestedUi()` takes it, or null if there's none.
     *
     * @param  list<string>  $path
     */
    public static function columnAt(ExportSource $source, array $path): ?ExportColumn
    {
        $path = array_values($path);
        $columns = $source->columns();

        for ($i = 0; isset($path[$i]); $i += 2) {
            $column = array_find($columns, fn (ExportColumn $column): bool => $column->key === $path[$i]);

            if ($column === null || ! isset($path[$i + 1])) {
                return $column;
            }

            $layout = $column->nestedLayouts[$path[$i + 1]]['layout'] ?? null;

            if ($layout === null) {
                return null;
            }

            $columns = ElementExportSource::layoutColumns($layout);
        }

        return null;
    }

    /**
     * Returns a row for each column, keyed by column key: the listed columns first, in order, then the rest, or for
     * `$nested` fields, which have no order of their own, in their field layout's order.
     *
     * Each row holds the column's name, whether it's included, its header label (unless they're `$nested` fields), its
     * `exportAs` setting, how it's masked, and for a column of nested elements, how it exports their fields. Sensitive
     * columns start on their default mask: Remove, the field’s Export Method, or Use each field’s setting for a column
     * of nested elements. In `ExportColumnMode::All`, every column is included.
     *
     * @param  list<ExportColumn>  $columns
     * @param  list<array<string, mixed>>  $listed  The listed columns, as `ExportStep::$columns`.
     * @return array<string, array{column: string, include: bool, label?: string, exportAs: string|null, mask: string, nested?: array<string, mixed>}>
     */
    public static function columnRows(array $columns, ExportColumnMode $mode, array $listed, bool $allowUnmasked = true, bool $nested = false): array
    {
        $listed = array_column($listed, null, 'key');
        $rows = [];

        foreach ([...($nested ? [] : array_keys($listed)), ...array_map(fn (ExportColumn $column): string => $column->key, $columns)] as $key) {
            $column = array_find($columns, fn (ExportColumn $column): bool => $column->matches((string) $key));

            if ($column === null || isset($rows[$column->key])) {
                continue;
            }

            $settings = $listed[$key] ?? [];
            $rows[$column->key] = [
                'column' => match (true) {
                    $column->masksNested => t('{label} (contains sensitive data)', ['label' => $column->label]),
                    $column->sensitive => t('{label} (sensitive data)', ['label' => $column->label]),
                    default => $column->label,
                },
                'include' => $mode === ExportColumnMode::All || isset($listed[$key]),
                ...($nested ? [] : ['label' => (string) ($settings['label'] ?? '')]),
                // a column that field layouts offer sets these per layout, in `layouts`
                'exportAs' => $column->layouts === [] ? self::exportAsValue($column, $settings['settings']['exportAs'] ?? null) : null,
                'mask' => $column->layouts === [] ? self::maskFor($column, $settings['mask'] ?? null, $allowUnmasked) : null,
                ...($column->nestedLayouts !== [] ? ['nested' => is_array($settings['nested'] ?? null) ? $settings['nested'] : []] : []),
                ...($column->layouts !== [] ? ['layouts' => self::layoutValues($column, $settings, $allowUnmasked)] : []),
            ];
        }

        return $rows;
    }

    /**
     * Returns the Export As setting and mask of each field layout's column of a column that field layouts offer,
     * keyed by layout UID: what the plan sets for the layout, or else what a plan saved before columns had `layouts`
     * set for the whole column, or else the layout's own default.
     *
     * @param  array<string, mixed>  $settings  The column, as `ExportStep::$columns` lists it.
     * @return array<string, array{exportAs: string|null, mask: string}>
     */
    public static function layoutValues(ExportColumn $column, array $settings, bool $allowUnmasked = true): array
    {
        $values = [];

        foreach ($column->layouts as $uid => $layoutColumn) {
            $layout = is_array($settings['layouts'][$uid] ?? null) ? $settings['layouts'][$uid] : [];
            $values[$uid] = [
                'exportAs' => self::exportAsValue($layoutColumn, $layout['settings']['exportAs'] ?? $settings['settings']['exportAs'] ?? null),
                'mask' => self::maskFor($layoutColumn, $layout['mask'] ?? $settings['mask'] ?? null, $allowUnmasked),
            ];
        }

        return $values;
    }

    /**
     * Returns a column's Export As setting: the value given, if the column offers it, or else its default. Null when
     * the column has no Export As setting.
     */
    private static function exportAsValue(ExportColumn $column, mixed $value): ?string
    {
        $setting = self::exportAsSetting($column);

        if ($setting === null) {
            return null;
        }

        $options = array_map(fn (array $option): string => (string) $option['value'], $setting->options);

        return is_scalar($value) && in_array((string) $value, $options, true) ? (string) $value : $setting->default;
    }

    /**
     * Returns how a column is masked when it's given a mask, as `ExportMask::resolve()` decides.
     */
    private static function maskFor(ExportColumn $column, mixed $mask, bool $allowUnmasked): string
    {
        $resolved = ExportMask::resolve([$column], is_string($mask) ? [$column->key => $mask] : [], $allowUnmasked)[$column->key];

        return self::maskValue(is_array($resolved) ? reset($resolved) : $resolved);
    }

    /**
     * Returns a slideout that sets a column's Export As setting or mask for each of the field layouts that offer it,
     * with a section for each layout.
     *
     * @param  'exportAs'|'mask'  $setting
     * @param  array<string, mixed>  $layouts  The column's current `layouts` value, as `layoutValues()` returns it.
     */
    public function layoutSettingsUi(ExportColumn $column, string $setting, array $layouts): UiPayload
    {
        $source = $this->plan->step?->source;
        $names = $source instanceof ElementExportSource ? $source->layoutNames() : [];
        $nodes = [];
        $values = [];

        foreach ($column->layouts as $uid => $layoutColumn) {
            $name = $names[$uid] ?? (string) $layoutColumn->layout?->uid;
            $nodes[] = Heading::make("layout-$uid", $name)->level(3);
            $options = $setting === 'mask' ? $this->maskOptions($layoutColumn) : self::exportAsOptions($layoutColumn);

            if ($options === null) {
                $nodes[] = MarkdownContent::make("layout-$uid-none", t('{column} has no {setting} setting in {layout}.', [
                    'column' => $column->label,
                    'setting' => t('Export As'),
                    'layout' => $name,
                ]));

                continue;
            }

            $values['layouts'][$uid][$setting] = $setting === 'mask'
                ? self::maskFor($layoutColumn, $layouts[$uid]['mask'] ?? null, $this->canExportSensitiveData)
                : self::exportAsValue($layoutColumn, $layouts[$uid]['exportAs'] ?? null);
            $nodes[] = Field::make($setting === 'mask' ? t('Mask') : t('Export As'), Choice::make(['layouts', $uid, $setting])
                ->options($options)
                ->withoutPlaceholder())
                ->instructions($setting === 'mask' && $layoutColumn->sensitive
                    ? t('{column} holds sensitive data in {layout}.', ['column' => $column->label, 'layout' => $name])
                    : null);
        }

        $nodes[] = MarkdownContent::make('layouts-added-later', t('{layouts} added later start from their own defaults until you change them here.', [
            'layouts' => $source instanceof ElementExportSource ? Str::ucfirst($source::pluralLayoutOwnerName()) : t('Field layouts'),
        ]));

        return $this->uiResolver->resolve(Ui::make($nodes), new UiContext(
            values: $values,
            mode: $this->readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
            refreshable: false,
        ));
    }

    /**
     * Returns the columns the posted rows of a columns table list, in order: the included ones, or with `$all`, every
     * one, or with `$all` and not `$listAll`, those that set anything.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<array{key: string, label?: string, settings?: array<string, mixed>, mask?: string, nested?: array<string, mixed>}>
     */
    public static function chosenColumns(array $rows, bool $all = false, bool $listAll = true): array
    {
        $columns = [];

        foreach ($rows as $key => $row) {
            if (! is_array($row) || (! $all && ! filter_var($row['include'] ?? false, FILTER_VALIDATE_BOOLEAN))) {
                continue;
            }

            $column = ['key' => (string) $key];

            if (is_string($row['label'] ?? null) && trim($row['label']) !== '') {
                $column['label'] = trim($row['label']);
            }

            if (is_string($row['exportAs'] ?? null) && $row['exportAs'] !== '') {
                $column['settings'] = ['exportAs' => $row['exportAs']];
            }

            // masks a column doesn't offer fall back to its default when the plan runs
            if (is_string($row['mask'] ?? null) && $row['mask'] !== '') {
                $column['mask'] = $row['mask'];
            }

            if (is_array($row['nested'] ?? null) && $row['nested'] !== []) {
                $column['nested'] = $row['nested'];
            }

            foreach (is_array($row['layouts'] ?? null) ? $row['layouts'] : [] as $uid => $layout) {
                $layoutColumn = [
                    ...(is_string($layout['exportAs'] ?? null) && $layout['exportAs'] !== '' ? ['settings' => ['exportAs' => $layout['exportAs']]] : []),
                    ...(is_string($layout['mask'] ?? null) && $layout['mask'] !== '' ? ['mask' => $layout['mask']] : []),
                ];

                if ($layoutColumn !== []) {
                    $column['layouts'][(string) $uid] = $layoutColumn;
                }
            }

            if ($all && ! $listAll && count($column) === 1) {
                continue;
            }

            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * Returns how a column exports its nested fields, as `ExportColumn::NESTED` describes, from the posted values of
     * its slideout. A field layout that exports all its fields with their defaults is left out.
     *
     * @param  array<array-key, mixed>  $layouts  The posted `nested` values, keyed by field layout UID.
     * @return array<string, array{columnMode: string, columns: list<array<string, mixed>>}>
     */
    public static function nestedColumns(array $layouts): array
    {
        $nested = [];

        foreach ($layouts as $uid => $layout) {
            if (! is_array($layout)) {
                continue;
            }

            $all = filter_var($layout['all'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $columns = self::chosenColumns(is_array($layout['columns'] ?? null) ? $layout['columns'] : [], $all, listAll: false);

            if (! $all || $columns !== []) {
                $nested[(string) $uid] = [
                    'columnMode' => ($all ? ExportColumnMode::All : ExportColumnMode::Chosen)->value,
                    'columns' => $columns,
                ];
            }
        }

        return $nested;
    }

    /**
     * Returns the table of a step's columns, or of the fields in a nested field layout.
     *
     * @param  string|list<string>  $name
     * @param  list<ExportColumn>  $columns
     * @param  list<string>  $path  The path of the column whose nested fields these are, followed by their field
     *                              layout's UID, or empty for a step's columns.
     * @param  bool  $masks  Whether the columns can be given masks. Nested fields can't when their column doesn't
     *                       mask them.
     */
    private function columnsControl(string|array $name, array $columns, bool $chosen, array $path, bool $masks = true): ExportColumns
    {
        $nested = $path !== [];
        $cellOptions = [];
        $nestedRows = [];
        $layoutRows = [];
        $source = $this->plan->step?->source;
        $layoutNames = ! $nested && $source instanceof ElementExportSource ? $source->layoutNames() : [];

        foreach ($columns as $column) {
            if ($column->layouts !== []) {
                // set per layout, by the control itself
                $cellOptions[$column->key]['exportAs'] = ['type' => 'heading'];
                $cellOptions[$column->key]['mask'] = ['type' => 'heading'];
                $usedIn = array_values(array_intersect(array_keys($layoutNames), array_keys($column->layouts)));
                $layoutRows[$column->key] = [
                    'layouts' => $usedIn,
                    // columns every element has don't say so
                    'usedIn' => count($usedIn) < count($layoutNames)
                        ? t('Used in: {layouts}', ['layouts' => implode(', ', array_map(fn (string $uid): string => $layoutNames[$uid], $usedIn))])
                        : null,
                    'exportAs' => array_filter(array_map(self::exportAsOptions(...), $column->layouts), fn (?array $options): bool => $options !== null) ?: null,
                    'mask' => array_map($this->maskOptions(...), $column->layouts),
                ];
            } else {
                // a column with nothing to choose shows an empty cell
                $cellOptions[$column->key]['exportAs'] = ($options = self::exportAsOptions($column)) !== null
                    ? ['options' => $options]
                    : ['type' => 'heading'];
                $cellOptions[$column->key]['mask'] = ['options' => $this->maskOptions($column)];
            }

            if ($column->nestedLayouts !== []) {
                $nestedRows[$column->key] = t('{name} fields', ['name' => $column->label]);
            }
        }

        $tableColumns = ['column' => ['heading' => $nested ? t('Field') : t('Column'), 'type' => 'heading']];

        if ($chosen) {
            $tableColumns['include'] = ['heading' => t('Include'), 'type' => 'checkbox', 'class' => 'thin', 'toggle' => $nested ? ['exportAs', 'mask'] : ['label', 'exportAs', 'mask']];
        }

        if (! $nested) {
            $tableColumns['label'] = ['heading' => t('Header Label'), 'type' => 'singleline'];
        }

        $tableColumns['exportAs'] = ['heading' => t('Export As'), 'type' => 'select', 'options' => [], 'width' => '10rem'];

        if ($masks) {
            $tableColumns['mask'] = ['heading' => t('Mask'), 'type' => 'select', 'options' => [], 'width' => '13rem'];
        }

        return ExportColumns::make($name)
            ->keyed()
            ->allowReorder(! $nested)
            ->columns($tableColumns)
            ->cellOptions($cellOptions)
            ->nestedRows($nestedRows)
            ->nestedUrl(action([ExportPlansController::class, 'nestedColumns']), [
                'type' => $this->plan->step?->source::class,
                'settings' => $this->plan->step?->source->settings() ?? [],
                'path' => $path,
                'readOnly' => $this->readOnly,
            ])
            ->layouts(
                $layoutRows,
                $source instanceof ElementExportSource && count($layoutNames) > 1 ? [
                    'names' => array_map(fn (string $uid, string $name): array => ['value' => $uid, 'label' => $name], array_keys($layoutNames), $layoutNames),
                    'owner' => $source::layoutOwnerName(),
                    'allLabel' => t('All {layouts}', ['layouts' => $source::pluralLayoutOwnerName()]),
                    'help' => t('Each row is one column in the file, with one header for every {layout}. To give a field different headers in different {layouts}, create an export plan for each {layout}.', [
                        'layout' => $source::layoutOwnerName(),
                        'layouts' => $source::pluralLayoutOwnerName(),
                    ]),
                    'varies' => t('Varies by {layout}', ['layout' => $source::layoutOwnerName()]),
                ] : null,
                action([ExportPlansController::class, 'layoutSettings']),
            );
    }

    /**
     * Returns the options of a column's Export As setting, or null if it has none.
     *
     * @return list<array{label: string, value: string}>|null
     */
    private static function exportAsOptions(ExportColumn $column): ?array
    {
        $setting = self::exportAsSetting($column);

        return $setting !== null
            ? array_map(fn (array $option): array => ['label' => $option['label'], 'value' => (string) $option['value']], $setting->options)
            : null;
    }

    /**
     * Returns the masks a column can be given, the default first. Only people who can export sensitive data can leave
     * a sensitive column unmasked.
     *
     * @return list<array{label: string, value: string}>
     */
    private function maskOptions(ExportColumn $column): array
    {
        $masks = $column->masks ?? array_map(
            fn (ExportMask $mask): array => ['label' => $mask->label(), 'value' => $mask->value],
            [ExportMask::Remove, ExportMask::Redact, ExportMask::Hash],
        );
        $none = ['label' => ExportMask::None->label(), 'value' => ExportMask::None->value];

        if (! $column->sensitive) {
            return [$none, ...$masks];
        }

        usort($masks, fn (array $a, array $b): int => ($b['value'] === $column->defaultMask) <=> ($a['value'] === $column->defaultMask));

        return [...$masks, ...($this->canExportSensitiveData ? [$none] : [])];
    }

    private static function maskValue(ExportMask|string $mask): string
    {
        return $mask instanceof ExportMask ? $mask->value : $mask;
    }

    private static function exportAsSetting(ExportColumn $column): ?ExportColumnSetting
    {
        foreach ($column->settings as $setting) {
            if ($setting->name === 'exportAs') {
                return $setting;
            }
        }

        return null;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function sourceOptions(): array
    {
        $types = app(ExportSourceTypes::class)->types()->all();
        $current = $this->plan->step !== null ? $this->plan->step->source::class : null;

        // a plan registered in code can export a source that isn't registered, such as a query
        if ($current !== null && ! in_array($current, $types, true)) {
            $types[] = $current;
        }

        return array_map(fn (string $type): array => ['label' => $type::displayName(), 'value' => $type], array_values($types));
    }
}
