<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use Closure;
use CraftCms\Cms\Activity\EventTypes\ExportPlanRan;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Export\Events\ExportDispatched;
use CraftCms\Cms\Export\Events\ExportDispatching;
use CraftCms\Cms\Export\Formats\Craft;
use CraftCms\Cms\Export\Formats\ExportFormatInterface;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Jobs\StartExport;
use CraftCms\Cms\Export\Models\ExportRun;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use CraftCms\Cms\Support\Facades\Activities;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Generator;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Exports a source's items: reads them, builds a row of the chosen columns for each, lets a transformer reshape it,
 * and writes the rows in a format as they're built.
 *
 * ```php
 * Export::write(new EntryExportSource(['section' => 'news']), 'csv', fopen('news.csv', 'wb'), columns: ['title', 'postDate']);
 * ```
 *
 * @since 6.0.0
 */
#[Singleton]
class Export
{
    /**
     * The most elements an element index exports within the request. Larger exports are queued.
     */
    public const int DIRECT_EXPORT_LIMIT = 1000;

    public function __construct(
        private readonly ExportFormats $formats,
    ) {}

    /**
     * Writes an export to a stream.
     *
     * @param  string  $format  The extension of a registered format, such as `csv`.
     * @param  resource  $stream
     * @param  list<string>|null  $columns  The keys of the columns to export, in order, or null for all of them.
     * @param  array<string, string>  $labels  Header labels to use instead of the columns', keyed by column key.
     * @param  array<string, array<string, mixed>>  $columnSettings  Column settings, such as `exportAs`, keyed by
     *                                                               column key.
     * @param  array<string, mixed>  $formatSettings  The format's settings, such as a CSV delimiter.
     * @param  array<string, ExportMask|string|array<string, ExportMask|string>>  $masks  How to mask columns, keyed by
     *                                                                                    column key, and for a column
     *                                                                                    that field layouts offer,
     *                                                                                    optionally by layout UID.
     *                                                                                    Columns marked as sensitive
     *                                                                                    data are removed unless this
     *                                                                                    says otherwise.
     * @param  bool  $allowUnmasked  Whether sensitive data can be exported unmasked.
     */
    public function write(
        ExportSource $source,
        string $format,
        $stream,
        ?array $columns = null,
        array $labels = [],
        array $columnSettings = [],
        array $formatSettings = [],
        ?BaseExportTransformer $transformer = null,
        array $masks = [],
        bool $allowUnmasked = true,
    ): void {
        $formatClass = $this->format($format);
        $exportColumns = $source->columns($columns);
        $masks = ExportMask::resolve($exportColumns, $masks, $allowUnmasked);

        if (! $allowUnmasked) {
            foreach ($columnSettings as $key => $settings) {
                if (is_array($settings[ExportColumn::NESTED] ?? null)) {
                    $columnSettings[$key][ExportColumn::NESTED] = ExportColumn::withoutUnmaskedNested($settings[ExportColumn::NESTED]);
                }
            }
        }

        $rows = $this->rows($source, $source->items($this->with($exportColumns, $transformer)), $exportColumns, $columnSettings, $transformer, $masks, $this->isCraftFormat($format));
        // a transformer decides the rows' keys, so the headers follow its first row
        $headers = $this->headers($exportColumns, $labels, $transformer !== null ? $rows->current() : null, $masks);

        $formatClass::write($rows, $headers, $stream, $this->formatSettings($source, $format, $exportColumns, $formatSettings));
    }

    /**
     * Returns whether a format is the Craft format, whose values Import reads, or a subclass of it.
     */
    public function isCraftFormat(string $format): bool
    {
        return is_a($this->format($format), Craft::class, true);
    }

    /**
     * Returns the settings to write a source's columns with: the format's own, with the source's root tag and, for the
     * Craft format, its header.
     *
     * @param  list<ExportColumn>  $columns
     * @param  array<string, mixed>  $formatSettings
     * @return array<string, mixed>
     */
    public function formatSettings(ExportSource $source, string $format, array $columns, array $formatSettings = []): array
    {
        return [
            'rootTag' => $source->rootTag(),
            ...($this->isCraftFormat($format) ? Craft::settings($source, $columns) : []),
            ...$formatSettings,
        ];
    }

    /**
     * Writes an export plan's file to a stream, in this process.
     *
     * @param  resource  $stream
     */
    public function writePlan(ExportPlan $plan, $stream): void
    {
        $step = $plan->step ?? throw new InvalidArgumentException($plan->stepError ?? 'The export plan has no source.');

        $this->write(
            $step->source,
            $plan->format,
            $stream,
            $step->columnKeys(),
            $step->labels(),
            $step->columnSettings(),
            $plan->formatSettings,
            $step->transformerInstance(),
            $step->masks(),
            $step->allowUnmasked,
        );
    }

    /**
     * Queues a run of an export plan, which writes its file to the export disk and tells the user who started it
     * when it's ready to download. Returns the run, or null if an `ExportDispatching` listener canceled it.
     *
     * @param  int|null  $userId  The user who started the run, who's told when it finishes.
     * @param  string|null  $connection  The queue connection to run it on, such as `sync` to run it in this process.
     * @param  string|null  $filename  The file's name, without its extension, or null for the plan's handle and today's
     *                                 date, such as `news-export-2026-03-04`.
     */
    public function dispatchExport(
        ExportPlan $plan,
        ?ExportRunTrigger $trigger = null,
        ?int $userId = null,
        ?string $connection = null,
        ?string $filename = null,
    ): ?ExportRun {
        if ($plan->step === null) {
            throw new InvalidArgumentException($plan->stepError ?? 'The export plan has no source.');
        }

        if ($this->isCraftFormat($plan->format) && ($error = Craft::sourceError($plan->step->source)) !== null) {
            throw new InvalidArgumentException($error);
        }

        $user = $userId !== null ? User::find()->id($userId)->status(null)->one() : null;

        // sensitive data chosen to be exported unmasked is removed when someone who can't export it runs the plan
        if ($userId !== null && ! $user?->can('exportSensitiveData')) {
            $plan = clone $plan;
            $plan->step = clone $plan->step;
            $plan->step->allowUnmasked = false;
        }

        $runId = (string) Str::uuid();
        $runs = app(ExportRuns::class);

        // before the run is queued, as a synchronous queue runs it all within the dispatch
        $runs->start($plan, $runId, $userId, $trigger, $filename);

        event($event = new ExportDispatching($plan, $runId));

        if (! $event->isValid) {
            $runs->discard($runId);

            return null;
        }

        $job = new StartExport($event->exportPlan, $runId);

        if ($connection !== null) {
            $job->onConnection($connection);
        }

        try {
            dispatch($job);
        } catch (Throwable $e) {
            $runs->discard($runId);

            throw $e;
        }

        // a plan's runs are recorded as its activity; an element index's export has no plan to record them against
        if (($plan->uid ?? $plan->handle) !== null && (string) $plan->name !== '') {
            Activities::record(new ExportPlanRan($plan, $user));
        }

        event(new ExportDispatched($event->exportPlan, $runId));

        return $runs->find($runId);
    }

    /**
     * Returns a download response that writes an export as it's sent.
     *
     * Parameters are as for `write()`.
     *
     * @param  list<string>|null  $columns
     * @param  array<string, string>  $labels
     * @param  array<string, array<string, mixed>>  $columnSettings
     * @param  array<string, mixed>  $formatSettings
     * @param  array<string, ExportMask|string|array<string, ExportMask|string>>  $masks
     * @param  string|null  $filename  The file's name, without its extension, or null for the source's.
     *
     * @throws OverflowException if the format can't hold as many rows as the source exports.
     * @throws InvalidArgumentException if the source can't be written in the format.
     */
    public function response(
        ExportSource $source,
        string $format,
        ?array $columns = null,
        array $labels = [],
        array $columnSettings = [],
        array $formatSettings = [],
        ?BaseExportTransformer $transformer = null,
        array $masks = [],
        bool $allowUnmasked = true,
        ?string $filename = null,
    ): StreamedResponse {
        $formatClass = $this->format($format);

        // check before the response starts, as an error can't be sent once it has
        if (is_a($formatClass, Xlsx::class, true) && ($source->count() ?? 0) > Xlsx::ROW_LIMIT) {
            throw new OverflowException(Xlsx::rowLimitMessage());
        }

        if ($this->isCraftFormat($format) && ($error = Craft::sourceError($source)) !== null) {
            throw new InvalidArgumentException($error);
        }

        return $this->downloadResponse(
            $format,
            $filename ?? $source->filename(),
            fn ($stream) => $this->write($source, $format, $stream, $columns, $labels, $columnSettings, $formatSettings, $transformer, $masks, $allowUnmasked),
        );
    }

    /**
     * Returns a download response for a file in a format, which a callback writes as it's sent.
     *
     * @param  string  $filename  The file's name, without its extension.
     * @param  Closure(resource): void  $write  Writes the file to the stream it's given.
     */
    public function downloadResponse(string $format, string $filename, Closure $write): StreamedResponse
    {
        $formatClass = $this->format($format);
        $mimeType = $formatClass::mimeType();

        if (str_starts_with($mimeType, 'text/') || in_array($mimeType, ['application/json', 'application/xml', 'application/x-yaml'], true)) {
            $mimeType .= '; charset=UTF-8';
        }

        return new StreamedResponse(
            function () use ($write): void {
                $stream = fopen('php://output', 'wb');
                $write($stream);
                fclose($stream);
            },
            200,
            [
                'Content-Disposition' => HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    $filename.'.'.$formatClass::extension(),
                ),
                'Content-Type' => $mimeType,
            ],
        );
    }

    /**
     * Returns the format registered for an extension.
     *
     * @return class-string<ExportFormatInterface>
     *
     * @throws InvalidArgumentException if no format is.
     */
    public function format(string $format): string
    {
        return $this->formats->get($format) ?? throw new InvalidArgumentException("Unsupported export format: $format");
    }

    /**
     * Returns the header labels for the columns, keyed by column key: the labels given, or else the columns' own.
     * Removed columns have none. Rows a transformer reshaped have the keys of its first row, so the headers follow
     * them.
     *
     * @param  list<ExportColumn>  $columns
     * @param  array<string, string>  $labels  Labels to use instead of the columns', keyed by column key.
     * @param  array<array-key, mixed>|null  $firstRow  A transformer's first row, if rows are transformed.
     * @param  array<string, ExportMask|string|array<string, ExportMask|string>>  $masks  How each column is masked, from `ExportMask::resolve()`.
     * @return array<string, string>
     */
    public function headers(array $columns, array $labels = [], ?array $firstRow = null, array $masks = []): array
    {
        $headers = [];

        foreach ($columns as $column) {
            $headers[$column->key] = $labels[$column->key] ?? $column->label;
        }

        if ($firstRow === null) {
            return $headers;
        }

        return array_combine(
            array_map(strval(...), array_keys($firstRow)),
            array_map(fn (string|int $key): string => $headers[$key] ?? (string) $key, array_keys($firstRow)),
        );
    }

    /**
     * Returns the eager-loading paths the columns and the transformer read.
     *
     * @param  list<ExportColumn>  $columns
     * @return list<string|array<string, mixed>>
     */
    public function with(array $columns, ?BaseExportTransformer $transformer = null): array
    {
        $with = $transformer?->with() ?? [];

        foreach ($columns as $column) {
            array_push($with, ...$column->with);
        }

        return $with;
    }

    /**
     * Builds a row of the columns for each item, masks it, then reshapes it with the transformer if there is one.
     *
     * Masking comes first, as a transformer can rename keys. A transformer that reads `$item` itself can still read
     * what was masked.
     *
     * @param  iterable<mixed>  $items  Items the source read.
     * @param  list<ExportColumn>  $columns
     * @param  array<string, array<string, mixed>>  $columnSettings
     * @param  array<string, ExportMask|string|array<string, ExportMask|string>>  $masks  How each column is masked, from `ExportMask::resolve()`.
     * @param  bool  $craftFormat  Whether the rows are for the Craft format, which writes references Import reads.
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(ExportSource $source, iterable $items, array $columns, array $columnSettings = [], ?BaseExportTransformer $transformer = null, array $masks = [], bool $craftFormat = false): Generator
    {
        /** @var array<string, array<string, array{0: array<string, mixed>, 1: ExportMask|string|null}>> $prepared */
        $prepared = [];

        foreach ($items as $item) {
            $row = [];

            foreach ($columns as $column) {
                // a column that several field layouts offer reads each element's value from its own layout's column
                $valueColumn = $column->forItem($item);

                if ($valueColumn === null) {
                    $row[$column->key] = null;

                    continue;
                }

                $uid = $column->layouts !== [] ? (string) $valueColumn->layout?->uid : '';
                [$settings, $mask] = $prepared[$column->key][$uid] ??= self::prepareColumn(
                    $valueColumn,
                    $uid !== '' ? ExportColumn::layoutSettings($columnSettings[$column->key] ?? [], $uid) : $columnSettings[$column->key] ?? [],
                    is_array($masks[$column->key] ?? null) ? $masks[$column->key][$uid] ?? null : $masks[$column->key] ?? null,
                    $craftFormat,
                );
                $value = $valueColumn->value($item, $settings);
                $row[$column->key] = $mask instanceof ExportMask && ! $valueColumn->appliesMask($mask) ? $valueColumn->mask($value, $mask, $item) : $value;
            }

            yield $transformer?->transform($row, $item, $source) ?? $row;
        }
    }

    /**
     * Returns the settings a column's value is built with, and how it's masked.
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: array<string, mixed>, 1: ExportMask|string|null}
     */
    private static function prepareColumn(ExportColumn $column, array $settings, ExportMask|string|null $mask, bool $craftFormat): array
    {
        $settings = $column->resolveSettings($settings);
        $settings[ExportColumn::CRAFT_FORMAT] = $craftFormat;

        // nested elements' sensitive fields are masked by their own settings as the values are built, unless the
        // export leaves a column of them unmasked. A sensitive column of them that's left unmasked still masks them.
        $settings[ExportColumn::MASK_SENSITIVE_DATA] = ! ($column->masksNested && $mask === ExportMask::None);

        // a field type's own mask, and Redact and Hash for columns that mask their own values, are applied as the value is built
        if ($column->appliesMask($mask)) {
            $settings[ExportColumn::FIELD_MASK] = $mask instanceof ExportMask ? $mask->value : $mask;
        }

        return [$settings, $mask];
    }
}
