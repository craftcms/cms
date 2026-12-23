<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Element\Contracts\ElementExporterInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Exporters\ElementExporter;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\Export;
use CraftCms\Cms\Export\ExportSourceTypes;
use CraftCms\Cms\Export\Formats\Craft;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class ElementExporters
{
    private const array FORMATTABLE_FORMATS = ['csv', 'xlsx', 'json', 'xml', 'yaml'];

    /**
     * The export type that exports an element index's visible columns through the export pipeline.
     */
    public const string VISIBLE_COLUMNS = 'visible';

    /**
     * The export type that exports every column an element index's export source offers.
     */
    public const string ALL_COLUMNS = 'all';

    public function __construct(
        private readonly Export $export,
        private readonly ExportFormats $exportFormats,
        private readonly ExportSourceTypes $exportSourceTypes,
    ) {}

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @return ElementExporterInterface[]
     */
    public function availableExporters(string $elementType, string $sourceKey): array
    {
        $exporters = $elementType::exporters($sourceKey);

        foreach ($exporters as $index => $exporter) {
            $exporters[$index] = $this->createExporter($exporter, $elementType);
        }

        return array_values($exporters);
    }

    /**
     * @param  ElementExporterInterface|class-string<ElementExporterInterface>|array{type:class-string<ElementExporterInterface>}  $exporter
     * @param  class-string<ElementInterface>  $elementType
     */
    public function createExporter(mixed $exporter, string $elementType): ElementExporterInterface
    {
        if ($exporter instanceof ElementExporterInterface) {
            $exporter->setElementType($elementType);

            return $exporter;
        }

        if (is_string($exporter)) {
            $exporter = ['type' => $exporter];
        }

        $exporter['elementType'] = $elementType;

        /** @var ElementExporterInterface */
        return ComponentHelper::createComponent($exporter, ElementExporterInterface::class);
    }

    /**
     * @param  iterable<ElementExporterInterface>  $exporters
     */
    /**
     * @param  iterable<array-key,ElementExporterInterface>  $exporters
     * @return array<array-key,mixed>
     */
    public function serializeExporters(iterable $exporters): array
    {
        $data = [];

        foreach ($exporters as $exporter) {
            $data[] = [
                'type' => $exporter::class,
                'name' => $exporter::displayName(),
                'formattable' => $exporter::isFormattable(),
            ];
        }

        return $data;
    }

    /**
     * Serializes the choices an element index's export menu offers: its visible columns and all columns, then the
     * exporters, each with the formats it can be written as. Visible and all columns can be written as any registered
     * format; formattable exporters as the formats they've always supported; other exporters write their own file, so
     * they list none.
     *
     * Given the index's element type and source, a format that can't export the source's elements, such as the Craft
     * format for a section with several entry types, is listed with why, as `disabledReason`.
     *
     * @param  iterable<array-key,ElementExporterInterface>  $exporters
     * @param  class-string<ElementInterface>|null  $elementType
     * @return array<array-key,mixed>
     */
    public function serializeIndexExporters(iterable $exporters, ?string $elementType = null, ?string $sourceKey = null): array
    {
        // exports of the index read the source's field layouts, as ExportElementIndexController does
        $source = $elementType !== null && $sourceKey !== null
            ? ElementExportSource::forQuery(
                $elementType::find(),
                $this->exportSourceTypes->forElementType($elementType) ?? ElementExportSource::class,
                app(ElementSources::class)->getFieldLayoutsForSource($elementType, $sourceKey)->values()->all(),
            )
            : null;
        $formats = $this->exportFormats->types()
            ->map(fn (string $format): array => [
                'extension' => $format::extension(),
                'name' => $format::displayName(),
                ...($source !== null && is_a($format, Craft::class, true) && ($reason = Craft::sourceError($source)) !== null
                    ? ['disabledReason' => $reason]
                    : []),
            ])
            ->all();
        $exporterFormats = array_values(array_filter(
            $formats,
            fn (array $format): bool => in_array($format['extension'], self::FORMATTABLE_FORMATS, true),
        ));

        // every export removes sensitive data, unless someone who can export it asks for it
        $canIncludeSensitiveData = (bool) currentUser()?->can('exportSensitiveData');

        return [
            ['type' => self::VISIBLE_COLUMNS, 'name' => t('Visible columns'), 'formattable' => true, 'formats' => $formats, 'canIncludeSensitiveData' => $canIncludeSensitiveData],
            ['type' => self::ALL_COLUMNS, 'name' => t('All columns'), 'formattable' => true, 'formats' => $formats, 'canIncludeSensitiveData' => $canIncludeSensitiveData],
            ...array_map(
                fn (array $exporter): array => [...$exporter, 'formats' => $exporter['formattable'] ? $exporterFormats : [], 'canIncludeSensitiveData' => $canIncludeSensitiveData],
                $this->serializeExporters($exporters),
            ),
        ];
    }

    /**
     * @param  iterable<ElementExporterInterface>  $exporters
     */
    public function resolveExporter(iterable $exporters, string $exporterClass): ?ElementExporterInterface
    {
        class_exists($exporterClass);

        foreach ($exporters as $availableExporter) {
            if (
                $availableExporter::class === $exporterClass ||
                is_a($availableExporter, $exporterClass)
            ) {
                return clone $availableExporter;
            }
        }

        return null;
    }

    /**
     * Exports an exporter's rows. Sensitive data is removed from them unless `$includeSensitiveData` is set and the
     * user can export sensitive data: formattable exporters' rows by Craft, and rows an exporter writes to its own
     * file by the exporter, through `ElementExporter::removeSensitiveData()`.
     *
     * @param  list<FieldLayout>|null  $fieldLayouts  The field layouts that decide which fields hold sensitive data, or
     *                                                null for all of the element type's.
     * @param  string|null  $filename  The file's name, without its extension, for formattable exporters, or null for
     *                                 the exporter's own.
     */
    public function export(
        ElementExporterInterface $exporter,
        ElementQueryInterface $query,
        string $format = 'csv',
        bool $includeSensitiveData = false,
        ?array $fieldLayouts = null,
        ?string $filename = null,
    ): Response {
        $exporterFilename = $exporter->getFilename();
        // sensitive data is removed unless the user asked for it and can export it
        $source = $includeSensitiveData && currentUser()?->can('exportSensitiveData')
            ? null
            : ElementExportSource::forQuery(
                clone $query,
                $this->exportSourceTypes->forElementType($query->elementType) ?? ElementExportSource::class,
                $fieldLayouts,
            );
        $sensitiveDataKeys = $source?->sensitiveDataKeys() ?? [];

        if ($exporter instanceof ElementExporter) {
            $exporter->setSensitiveDataKeys($sensitiveDataKeys, $source?->nestedSensitiveDataKeys() ?? []);
        }

        $export = $exporter->export($query);
        // an exporter can change the keys it removes as it exports, such as Expanded, which masks nested elements
        $removeSensitiveData = $exporter instanceof ElementExporter
            ? $exporter->removeSensitiveData(...)
            : fn (array $row): array => self::removeSensitiveData($row, $sensitiveDataKeys);

        if ($exporter::isFormattable()) {
            $format = $this->normalizeFormat($format);

            if (is_callable($export)) {
                $export = $export();
            }

            if (! is_iterable($export)) {
                throw new UnexpectedValueException($exporter::class.'::export() must return an array or generator function since isFormattable() returns true.');
            }

            // exporters' rows can have different keys, so the header row needs them all first
            $rows = array_map($removeSensitiveData, $this->normalizeRows($export));
            $headers = [];

            foreach ($rows as $row) {
                foreach (array_keys($row) as $key) {
                    $headers[(string) $key] = (string) $key;
                }
            }

            if ($format === Xlsx::extension() && count($rows) > Xlsx::ROW_LIMIT) {
                throw new OverflowException(Xlsx::rowLimitMessage());
            }

            $formatClass = $this->export->format($format);
            $rootTag = Str::camel($query->elementType::pluralLowerDisplayName());

            return $this->export->downloadResponse(
                $format,
                $filename ?? $exporterFilename,
                fn ($stream) => $formatClass::write($rows, $headers, $stream, ['rootTag' => $rootTag]),
            );
        }

        return $this->rawResponse($export, $exporterFilename);
    }

    /**
     * Empties the values of a row held under sensitive data keys, keeping the keys, including custom field values
     * that raw rows hold in `content`, keyed by field layout element UID.
     *
     * @param  array<array-key, mixed>  $row
     * @param  list<string>  $keys  Keys from `ElementExportSource::sensitiveDataKeys()`.
     * @return array<array-key, mixed>
     */
    public static function removeSensitiveData(array $row, array $keys): array
    {
        if ($keys === []) {
            return $row;
        }

        $keys = array_flip($keys);

        foreach (array_intersect_key($row, $keys) as $key => $value) {
            $row[$key] = null;
        }

        $content = $row['content'] ?? null;
        $decoded = is_string($content) ? Json::decodeIfJson($content) : $content;

        if (is_array($decoded)) {
            foreach ($decoded as $uid => $value) {
                if (isset($keys["fieldInstance:$uid"])) {
                    $decoded[$uid] = null;
                }
            }

            $row['content'] = is_string($content) ? Json::encode($decoded) : $decoded;
        }

        return $row;
    }

    private function normalizeFormat(string $format): string
    {
        if (in_array($format, self::FORMATTABLE_FORMATS, true)) {
            return $format;
        }

        throw new InvalidArgumentException("Unsupported export format: $format");
    }

    /**
     * @param  iterable<mixed>  $data
     */
    /**
     * @param  iterable<array-key,mixed>  $data
     * @return array<int,array<array-key,mixed>>
     */
    private function normalizeRows(iterable $data): array
    {
        $rows = [];

        foreach ($data as $row) {
            $rows[] = is_array($row) ? $row : (array) $row;
        }

        return $rows;
    }

    private function rawResponse(mixed $export, string $filename): Response
    {
        if (
            is_callable($export) ||
            is_resource($export) ||
            (is_array($export) && isset($export[0]) && is_resource($export[0]))
        ) {
            return $this->streamResponse($export, $filename);
        }

        return $this->binaryResponse(
            content: is_string($export) ? $export : (string) $export,
            filename: $filename,
            contentType: 'application/octet-stream',
        );
    }

    private function binaryResponse(string|false $content, string $filename, string $contentType): Response
    {
        return new Response(
            content: $content ?: '',
            status: 200,
            headers: [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
                'Content-Type' => $contentType,
            ],
        );
    }

    private function streamResponse(mixed $stream, string $filename): StreamedResponse
    {
        return new StreamedResponse(
            function () use ($stream): void {
                if (is_callable($stream)) {
                    foreach ($stream() as $chunk) {
                        echo $chunk;
                    }

                    return;
                }

                $chunkSize = 8 * 1024 * 1024;

                if (is_array($stream)) {
                    [$handle, $begin, $end] = $stream;

                    if (stream_get_meta_data($handle)['seekable']) {
                        fseek($handle, $begin);
                    }

                    while (! feof($handle) && ($position = ftell($handle)) <= $end) {
                        if ($position + $chunkSize > $end) {
                            $chunkSize = $end - $position + 1;
                        }

                        echo fread($handle, $chunkSize);
                    }

                    fclose($handle);

                    return;
                }

                while (! feof($stream)) {
                    echo fread($stream, $chunkSize);
                }

                fclose($stream);
            },
            200,
            [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
                'Content-Type' => 'application/octet-stream',
            ],
        );
    }
}
