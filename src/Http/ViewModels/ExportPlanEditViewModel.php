<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use CraftCms\Cms\Export\Data\ExportColumnSetting;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Data\ExportStep;
use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Http\Controllers\Export\ExportPlansController;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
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
    public function __construct(
        private readonly ExportPlan $plan,
        private readonly UiResolver $uiResolver,
        private readonly bool $readOnly = false,
        private readonly bool $canExportSensitiveData = false,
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
            $nodes[] = Field::make(t('Columns'), Choice::make('columnMode')
                ->options($this->columnModeOptions($source))
                ->presentation(ChoicePresentation::Radios)
                ->reactive());

            if ($step->columnMode === ExportColumnMode::Chosen) {
                $nodes[] = Field::make(t('Chosen Columns'), $this->columnsTable($step))
                    ->instructions(t('Choose the columns to export, and the order to export them in. Leave a header label blank to use the column’s name. Sensitive data is masked the way its field’s “On export” setting says, or removed, unless you choose another way to mask it. In a column of nested elements, such as a Matrix field, the mask applies to each nested element’s sensitive data.'));
            }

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
            'columnMode' => $step?->columnMode->value ?? ExportColumnMode::All->value,
            'columns' => $step !== null ? self::columnRows($step, $this->canExportSensitiveData) : [],
            'transformer' => $step?->transformer instanceof BaseExportTransformer
                ? $step->transformer::class
                : $step?->transformer,
            'batchSize' => $step?->batchSize,
            'format' => $this->plan->format,
            'formatSettings' => $this->plan->formatSettings,
        ];
    }

    /**
     * Returns a row for each column the source offers, keyed by column key: the chosen columns first, in order, then
     * the rest.
     *
     * Each row holds the column's name, whether it's included, its header label, its `exportAs` setting and how it's
     * masked. Sensitive columns start on their default mask: Remove, the field’s “On export” choice, or Use each
     * field’s setting for a column of nested elements.
     *
     * @return array<string, array{column: string, include: bool, label: string, exportAs: string|null, mask: string}>
     */
    public static function columnRows(ExportStep $step, bool $allowUnmasked = true): array
    {
        $chosen = $step->columnMode === ExportColumnMode::Chosen
            ? array_column($step->columns, null, 'key')
            : [];
        $rows = [];

        foreach ([...array_keys($chosen), ...array_map(fn (ExportColumn $column): string => $column->key, $step->source->columns())] as $key) {
            if (isset($rows[$key])) {
                continue;
            }

            $column = $step->source->columns([$key])[0] ?? null;

            if ($column === null) {
                continue;
            }

            $exportAs = self::exportAsSetting($column);
            $rows[$key] = [
                'column' => match (true) {
                    $column->masksNested => t('{label} (contains sensitive data)', ['label' => $column->label]),
                    $column->sensitive => t('{label} (sensitive data)', ['label' => $column->label]),
                    default => $column->label,
                },
                'include' => isset($chosen[$key]),
                'label' => (string) ($chosen[$key]['label'] ?? ''),
                'exportAs' => $exportAs !== null
                    ? (string) ($chosen[$key]['settings']['exportAs'] ?? $exportAs->default)
                    : null,
                'mask' => self::maskValue(ExportMask::resolve([$column], isset($chosen[$key]['mask']) ? [$key => $chosen[$key]['mask']] : [], $allowUnmasked)[$key]),
            ];
        }

        return $rows;
    }

    /**
     * Returns the chosen columns the posted rows of the columns table name, in order.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<array{key: string, label?: string, settings?: array<string, mixed>}>
     */
    public static function chosenColumns(array $rows): array
    {
        $columns = [];

        foreach ($rows as $key => $row) {
            if (! is_array($row) || ! filter_var($row['include'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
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

            $columns[] = $column;
        }

        return $columns;
    }

    private function columnsTable(ExportStep $step): Table
    {
        $cellOptions = [];

        foreach ($step->source->columns() as $column) {
            $exportAs = self::exportAsSetting($column);

            // a column with nothing to choose shows an empty cell
            $cellOptions[$column->key]['exportAs'] = $exportAs !== null
                ? ['options' => array_map(fn (array $option): array => ['label' => $option['label'], 'value' => (string) $option['value']], $exportAs->options)]
                : ['type' => 'heading'];
            $cellOptions[$column->key]['mask'] = ['options' => $this->maskOptions($column)];
        }

        return Table::make('columns')
            ->keyed()
            ->allowReorder()
            ->columns([
                'column' => ['heading' => t('Column'), 'type' => 'heading'],
                'include' => ['heading' => t('Include'), 'type' => 'checkbox', 'class' => 'thin', 'toggle' => ['label', 'exportAs', 'mask']],
                'label' => ['heading' => t('Header Label'), 'type' => 'singleline'],
                'exportAs' => ['heading' => t('Export As'), 'type' => 'select', 'options' => []],
                'mask' => ['heading' => t('Mask'), 'type' => 'select', 'options' => [], 'width' => '13rem'],
            ])
            ->cellOptions($cellOptions);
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

    /**
     * @return list<array{label: string, value: string}>
     */
    private function columnModeOptions(ExportSource $source): array
    {
        $options = [['label' => t('All columns'), 'value' => ExportColumnMode::All->value]];

        if ($source instanceof ElementExportSource) {
            $options[] = ['label' => t('The element index source’s table columns'), 'value' => ExportColumnMode::Index->value];
        }

        $options[] = ['label' => t('Chosen columns'), 'value' => ExportColumnMode::Chosen->value];

        return $options;
    }
}
