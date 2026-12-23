<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Data;

use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Support\Str;
use InvalidArgumentException;

/**
 * An export plan's source, the columns it exports from it, and how it's run.
 *
 * Plans store it in the shape of an import step, `{uid, type, transformer, batchSize, enabled, settings}`, with the
 * source's class as `type` and its settings, `columnMode` and `columns` in `settings`, so plans can gain steps later.
 *
 * @since 6.0.0
 */
class ExportStep
{
    /**
     * How many items each queued job exports, when a step doesn't say.
     */
    public const int DEFAULT_BATCH_SIZE = 100;

    /**
     * Whether sensitive data can be exported unmasked. A run started by someone without the `exportSensitiveData`
     * permission turns it off, so the columns the plan exports unmasked are removed. It isn't stored.
     */
    public bool $allowUnmasked = true;

    /**
     * `$columns` lists the columns to export, in order, for `ExportColumnMode::Chosen`. For `ExportColumnMode::All`,
     * it lists the columns to export first, and the rest follow. Each can set a header label, column settings, such
     * as `exportAs`, a mask (an `ExportMask` value), and, for a column of nested elements, how their fields are
     * exported (see `ExportColumn::NESTED`). Columns marked as sensitive data are removed unless their mask says
     * otherwise.
     *
     * A column of a field that's in the source's field layouts sets its settings and mask per layout instead, as
     * `layouts`, keyed by layout UID, as each layout's field can differ. A layout lists only what differs from its own
     * defaults, so layouts added later start from theirs. Plans saved before columns had `layouts` set them for the
     * whole column, which still applies to each layout that doesn't set its own.
     *
     * @param  list<array{key: string, label?: string|null, settings?: array<string, mixed>, mask?: string, nested?: array<string, mixed>, layouts?: array<string, array{settings?: array<string, mixed>, mask?: string}>}>  $columns
     * @param  class-string<BaseExportTransformer>|BaseExportTransformer|null  $transformer
     */
    public function __construct(
        public ExportSource $source,
        public ExportColumnMode $columnMode = ExportColumnMode::All,
        public array $columns = [],
        public string|BaseExportTransformer|null $transformer = null,
        public ?int $batchSize = null,
        public bool $enabled = true,
        public ?string $uid = null,
    ) {
        $this->uid ??= Str::uuid7()->toString();
    }

    /**
     * Creates a step from its stored shape.
     *
     * @param  array<string, mixed>  $step
     *
     * @throws InvalidArgumentException if its type isn't an export source, or its settings name something that
     *                                  doesn't exist.
     */
    public static function fromArray(array $step): self
    {
        $type = $step['type'] ?? null;

        if (! is_string($type) || ! is_subclass_of($type, ExportSource::class)) {
            throw new InvalidArgumentException('An export step’s type must be an export source class.');
        }

        $settings = is_array($step['settings'] ?? null) ? $step['settings'] : [];
        $columnMode = ExportColumnMode::tryFrom((string) ($settings['columnMode'] ?? '')) ?? ExportColumnMode::All;
        $columns = array_values(array_filter(
            is_array($settings['columns'] ?? null) ? $settings['columns'] : [],
            fn (mixed $column): bool => is_array($column) && is_string($column['key'] ?? null) && $column['key'] !== '',
        ));
        $source = new $type(array_diff_key($settings, ['columnMode' => true, 'columns' => true]));

        // plans could once export their element index source's table columns, which they now choose
        if (($settings['columnMode'] ?? null) === 'index') {
            $keys = $source instanceof ElementExportSource ? $source->indexColumnKeys() : null;
            $columnMode = $keys !== null ? ExportColumnMode::Chosen : ExportColumnMode::All;
            $columns = array_map(fn (string $key): array => ['key' => $key], $keys ?? []);
        }

        return new self(
            source: $source,
            columnMode: $columnMode,
            columns: $columns,
            transformer: is_string($step['transformer'] ?? null) && $step['transformer'] !== '' ? $step['transformer'] : null,
            batchSize: isset($step['batchSize']) && $step['batchSize'] !== '' ? (int) $step['batchSize'] : null,
            enabled: (bool) ($step['enabled'] ?? true),
            uid: is_string($step['uid'] ?? null) && $step['uid'] !== '' ? $step['uid'] : null,
        );
    }

    /**
     * Returns the step in its stored shape.
     *
     * @return array{uid: string|null, type: class-string<ExportSource>, transformer: string|null, batchSize: int|null, enabled: bool, settings: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'uid' => $this->uid,
            'type' => $this->source::class,
            'transformer' => $this->transformer instanceof BaseExportTransformer ? $this->transformer::class : $this->transformer,
            'batchSize' => $this->batchSize,
            'enabled' => $this->enabled,
            'settings' => [
                ...$this->source->settings(),
                'columnMode' => $this->columnMode->value,
                'columns' => $this->columns,
            ],
        ];
    }

    /**
     * Returns the keys of the columns to export, in order, or null for all the source's columns in their own order.
     *
     * @return list<string>|null
     */
    public function columnKeys(): ?array
    {
        $keys = array_map(fn (array $column): string => $column['key'], $this->columns);

        if ($this->columnMode === ExportColumnMode::Chosen) {
            return $keys;
        }

        if ($keys === []) {
            return null;
        }

        // the plan's columns first, then the rest, such as those of fields added since
        $listed = array_map(fn (ExportColumn $column): string => $column->key, $this->source->columns($keys));
        $all = array_map(fn (ExportColumn $column): string => $column->key, $this->source->columns());

        return [...$listed, ...array_values(array_diff($all, $listed))];
    }

    /**
     * Returns the header labels the plan's columns set, keyed by column key.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        $labels = [];

        foreach ($this->columns as $column) {
            if (is_string($column['label'] ?? null) && trim($column['label']) !== '') {
                $labels[$column['key']] = trim($column['label']);
            }
        }

        return $labels;
    }

    /**
     * Returns the settings the plan's columns set, keyed by column key, with how the fields of nested elements are
     * exported as `ExportColumn::NESTED`, and each field layout's own settings as `ExportColumn::LAYOUTS`. Nested
     * fields left unmasked get their default masks unless the step allows unmasked data.
     *
     * @return array<string, array<string, mixed>>
     */
    public function columnSettings(): array
    {
        $settings = [];

        foreach ($this->columns as $column) {
            if (is_array($column['settings'] ?? null)) {
                $settings[$column['key']] = $column['settings'];
            }

            foreach (is_array($column['layouts'] ?? null) ? $column['layouts'] : [] as $uid => $layout) {
                if (is_array($layout['settings'] ?? null)) {
                    $settings[$column['key']][ExportColumn::LAYOUTS][(string) $uid] = $layout['settings'];
                }
            }

            if (is_array($column['nested'] ?? null)) {
                $settings[$column['key']][ExportColumn::NESTED] = $this->allowUnmasked
                    ? $column['nested']
                    : ExportColumn::withoutUnmaskedNested($column['nested']);
            }
        }

        return $settings;
    }

    /**
     * Returns the masks the plan's columns set, keyed by column key: one mask, or for a column that sets them per
     * field layout, those layouts' masks, keyed by layout UID.
     *
     * @return array<string, string|array<string, string>>
     */
    public function masks(): array
    {
        $masks = [];

        foreach ($this->columns as $column) {
            $layoutMasks = [];

            foreach (is_array($column['layouts'] ?? null) ? $column['layouts'] : [] as $uid => $layout) {
                if (is_string($layout['mask'] ?? null)) {
                    $layoutMasks[(string) $uid] = $layout['mask'];
                }
            }

            if ($layoutMasks !== []) {
                $masks[$column['key']] = $layoutMasks;
            } elseif (is_string($column['mask'] ?? null)) {
                $masks[$column['key']] = $column['mask'];
            }
        }

        return $masks;
    }

    /**
     * Returns how each of the step's columns is masked, keyed by column key, and by layout UID for the columns that
     * field layouts offer.
     *
     * @return array<string, ExportMask|string|array<string, ExportMask|string>>
     */
    public function resolvedMasks(): array
    {
        return ExportMask::resolve($this->source->columns($this->columnKeys()), $this->masks(), $this->allowUnmasked);
    }

    /**
     * Returns whether the step exports any sensitive data unmasked: a sensitive column, or a nested field in one,
     * that's set to Don't mask, while unmasked data is allowed.
     */
    public function exportsUnmaskedSensitiveData(): bool
    {
        if (! $this->allowUnmasked) {
            return false;
        }

        $masks = $this->resolvedMasks();

        foreach ($this->source->columns($this->columnKeys()) as $column) {
            $layoutColumns = $column->layouts !== [] ? $column->layouts : [$column];

            foreach ($layoutColumns as $uid => $layoutColumn) {
                $mask = $column->layouts !== [] ? $masks[$column->key][$uid] : $masks[$column->key];

                if ($layoutColumn->sensitive && $mask === ExportMask::None) {
                    return true;
                }
            }
        }

        foreach ($this->columns as $column) {
            if (is_array($column['nested'] ?? null) && $column['nested'] !== ExportColumn::withoutUnmaskedNested($column['nested'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the transformer to reshape rows with, if the step has one.
     */
    public function transformerInstance(): ?BaseExportTransformer
    {
        if ($this->transformer === null || $this->transformer instanceof BaseExportTransformer) {
            return $this->transformer;
        }

        if (! is_subclass_of($this->transformer, BaseExportTransformer::class)) {
            throw new InvalidArgumentException("“{$this->transformer}” isn’t an export transformer class.");
        }

        return app($this->transformer);
    }

    public function batchSize(): int
    {
        return $this->batchSize !== null && $this->batchSize > 0 ? $this->batchSize : self::DEFAULT_BATCH_SIZE;
    }
}
