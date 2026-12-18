<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Element\Contracts\ElementExporterInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Export\Export;
use CraftCms\Cms\Export\Formats\ExportFormats;
use CraftCms\Cms\Export\Formats\Xlsx;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;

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
     * @param  iterable<array-key,ElementExporterInterface>  $exporters
     * @return array<array-key,mixed>
     */
    public function serializeIndexExporters(iterable $exporters): array
    {
        $formats = $this->exportFormats->types()
            ->map(fn (string $format): array => ['extension' => $format::extension(), 'name' => $format::displayName()])
            ->all();
        $exporterFormats = array_values(array_filter(
            $formats,
            fn (array $format): bool => in_array($format['extension'], self::FORMATTABLE_FORMATS, true),
        ));

        return [
            ['type' => self::VISIBLE_COLUMNS, 'name' => t('Visible columns'), 'formattable' => true, 'formats' => $formats],
            ['type' => self::ALL_COLUMNS, 'name' => t('All columns'), 'formattable' => true, 'formats' => $formats],
            ...array_map(
                fn (array $exporter): array => [...$exporter, 'formats' => $exporter['formattable'] ? $exporterFormats : []],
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

    public function export(
        ElementExporterInterface $exporter,
        ElementQueryInterface $query,
        string $format = 'csv',
    ): Response {
        $filename = $exporter->getFilename();
        $export = $exporter->export($query);

        if ($exporter::isFormattable()) {
            $format = $this->normalizeFormat($format);

            if (is_callable($export)) {
                $export = $export();
            }

            if (! is_iterable($export)) {
                throw new UnexpectedValueException($exporter::class.'::export() must return an array or generator function since isFormattable() returns true.');
            }

            // exporters' rows can have different keys, so the header row needs them all first
            $rows = $this->normalizeRows($export);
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
                $filename,
                fn ($stream) => $formatClass::write($rows, $headers, $stream, ['rootTag' => $rootTag]),
            );
        }

        return $this->rawResponse($export, $filename);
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
