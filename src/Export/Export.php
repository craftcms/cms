<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export;

use Closure;
use CraftCms\Cms\Export\Formats\ExportFormatInterface;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Sources\ExportSource;
use CraftCms\Cms\Export\Transformers\BaseExportTransformer;
use Generator;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
    ): void {
        $formatClass = $this->format($format);
        $exportColumns = $source->columns($columns);
        $headers = [];

        foreach ($exportColumns as $column) {
            $headers[$column->key] = $labels[$column->key] ?? $column->label;
        }

        $rows = $this->rows($source, $exportColumns, $columnSettings, $transformer);

        if ($transformer !== null) {
            // the transformer decides the row's keys, so the headers follow its first row
            $first = $rows->current();
            $headers = $first === null ? $headers : array_combine(
                array_map(strval(...), array_keys($first)),
                array_map(fn (string|int $key): string => $headers[$key] ?? (string) $key, array_keys($first)),
            );
        }

        $formatClass::write($rows, $headers, $stream, ['rootTag' => $source->rootTag(), ...$formatSettings]);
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
     *
     * @throws OverflowException if the format can't hold as many rows as the source exports.
     */
    public function response(
        ExportSource $source,
        string $format,
        ?array $columns = null,
        array $labels = [],
        array $columnSettings = [],
        array $formatSettings = [],
        ?BaseExportTransformer $transformer = null,
    ): StreamedResponse {
        $formatClass = $this->format($format);

        // check before the response starts, as an error can't be sent once it has
        if (is_a($formatClass, Xlsx::class, true) && ($source->count() ?? 0) > Xlsx::ROW_LIMIT) {
            throw new OverflowException(Xlsx::rowLimitMessage());
        }

        return $this->downloadResponse(
            $format,
            $source->filename(),
            fn ($stream) => $this->write($source, $format, $stream, $columns, $labels, $columnSettings, $formatSettings, $transformer),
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
     * @param  list<ExportColumn>  $columns
     * @param  array<string, array<string, mixed>>  $columnSettings
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(ExportSource $source, array $columns, array $columnSettings, ?BaseExportTransformer $transformer): Generator
    {
        $settings = [];
        $with = $transformer?->with() ?? [];

        foreach ($columns as $column) {
            $settings[$column->key] = $column->resolveSettings($columnSettings[$column->key] ?? []);
            array_push($with, ...$column->with);
        }

        foreach ($source->items($with) as $item) {
            $row = [];

            foreach ($columns as $column) {
                $row[$column->key] = $column->value($item, $settings[$column->key]);
            }

            yield $transformer?->transform($row, $item, $source) ?? $row;
        }
    }
}
