<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Formats;

use CraftCms\Cms\Support\File;
use Override;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

use function CraftCms\Cms\t;

/**
 * Writes rows as an Excel workbook.
 *
 * PhpSpreadsheet holds the whole workbook in memory until it's written, so exports streamed in a web response, such
 * as an element index's, refuse more than `ROW_LIMIT` rows. The writer itself has no limit, so the command line can
 * write larger workbooks.
 *
 * @since 6.0.0
 */
class Xlsx implements ExportFormatInterface
{
    /**
     * The most rows an XLSX export streamed in a web response may hold.
     */
    public const int ROW_LIMIT = 10000;

    #[Override]
    public static function displayName(): string
    {
        return t('XLSX');
    }

    #[Override]
    public static function extension(): string
    {
        return 'xlsx';
    }

    #[Override]
    public static function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    #[Override]
    public static function settingsUi(array $settings): array
    {
        return [];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [];
    }

    /**
     * Returns the message for an export with more rows than `ROW_LIMIT`.
     */
    public static function rowLimitMessage(): string
    {
        return t('XLSX exports are limited to {limit} rows. Export to CSV instead.', [
            'limit' => number_format(self::ROW_LIMIT),
        ]);
    }

    #[Override]
    public static function write(iterable $rows, array $headers, $stream, array $settings = []): void
    {
        $spreadsheet = new Spreadsheet;
        $worksheet = $spreadsheet->getActiveSheet();

        if ($headers !== []) {
            $worksheet->fromArray([array_values($headers)]);
            $worksheet->getStyle('1')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '000000']],
            ]);

            $rowNumber = 1;

            foreach ($rows as $row) {
                $cells = [];

                foreach (array_keys($headers) as $key) {
                    $cells[] = Csv::cell($row[$key] ?? null, $settings);
                }

                $worksheet->fromArray([$cells], startCell: 'A'.++$rowNumber, strictNullComparison: true);
            }
        }

        // the writer needs a seekable target, which a response's output stream isn't
        $path = tempnam(sys_get_temp_dir(), 'export');

        try {
            new XlsxWriter($spreadsheet)->save($path);
            $spreadsheet->disconnectWorksheets();
            $file = fopen($path, 'rb');
            stream_copy_to_stream($file, $stream);
            fclose($file);
        } finally {
            File::delete($path);
        }
    }
}
