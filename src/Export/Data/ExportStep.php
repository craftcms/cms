<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Data;

use CraftCms\Cms\Export\Enums\ExportColumnMode;
use CraftCms\Cms\Export\Enums\ExportMask;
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
     * `$columns` lists the chosen columns, in order, for `ExportColumnMode::Chosen`. Each can set a header label,
     * column settings, such as `exportAs`, and a mask (an `ExportMask` value). Columns marked as sensitive data are
     * removed unless their mask says otherwise, and in the other column modes.
     *
     * @param  list<array{key: string, label?: string|null, settings?: array<string, mixed>, mask?: string}>  $columns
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
        unset($settings['columnMode'], $settings['columns']);

        return new self(
            source: new $type($settings),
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
     * Returns the keys of the columns to export, in order, or null for all the source's columns.
     *
     * @return list<string>|null
     */
    public function columnKeys(): ?array
    {
        return match ($this->columnMode) {
            ExportColumnMode::All => null,
            ExportColumnMode::Index => $this->source instanceof ElementExportSource ? $this->source->indexColumnKeys() : null,
            ExportColumnMode::Chosen => array_map(fn (array $column): string => $column['key'], $this->columns),
        };
    }

    /**
     * Returns the header labels the chosen columns set, keyed by column key.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        if ($this->columnMode !== ExportColumnMode::Chosen) {
            return [];
        }

        $labels = [];

        foreach ($this->columns as $column) {
            if (is_string($column['label'] ?? null) && trim($column['label']) !== '') {
                $labels[$column['key']] = trim($column['label']);
            }
        }

        return $labels;
    }

    /**
     * Returns the settings the chosen columns set, keyed by column key.
     *
     * @return array<string, array<string, mixed>>
     */
    public function columnSettings(): array
    {
        if ($this->columnMode !== ExportColumnMode::Chosen) {
            return [];
        }

        $settings = [];

        foreach ($this->columns as $column) {
            if (is_array($column['settings'] ?? null)) {
                $settings[$column['key']] = $column['settings'];
            }
        }

        return $settings;
    }

    /**
     * Returns the masks the chosen columns set, keyed by column key.
     *
     * @return array<string, string>
     */
    public function masks(): array
    {
        if ($this->columnMode !== ExportColumnMode::Chosen) {
            return [];
        }

        $masks = [];

        foreach ($this->columns as $column) {
            if (is_string($column['mask'] ?? null)) {
                $masks[$column['key']] = $column['mask'];
            }
        }

        return $masks;
    }

    /**
     * Returns how each of the step's columns is masked, keyed by column key.
     *
     * @return array<string, ExportMask|string>
     */
    public function resolvedMasks(): array
    {
        return ExportMask::resolve($this->source->columns($this->columnKeys()), $this->masks(), $this->allowUnmasked);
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
