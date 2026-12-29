<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\web;

use craft\test\TestCase;
use craft\web\CsvResponseFormatter;
use craft\web\Response;
use craft\web\XlsxResponseFormatter;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Unit tests for spreadsheet response formatters
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class SpreadsheetResponseFormatterTest extends TestCase
{
    public function testEmptyXlsxIsValidWorkbook(): void
    {
        $response = new Response();
        $response->data = [];
        (new XlsxResponseFormatter())->format($response);

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->content);

        try {
            $spreadsheet = IOFactory::createReader('Xlsx')->load($path);
        } finally {
            unlink($path);
        }

        self::assertSame(1, $spreadsheet->getSheetCount());
        self::assertNull($spreadsheet->getActiveSheet()->getCell('A1')->getValue());
    }

    public function testEmptyCsvIsEmpty(): void
    {
        $response = new Response();
        $response->data = [];
        (new CsvResponseFormatter())->format($response);

        self::assertSame('', $response->content);
    }
}
