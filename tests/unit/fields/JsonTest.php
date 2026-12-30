<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use craft\elements\Entry;
use craft\fields\Json;
use craft\test\TestCase;
use DOMDocument;
use DOMXPath;

/**
 * Unit tests for the JSON field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class JsonTest extends TestCase
{
    #[DataProvider('previewDataProvider')]
    public function testPreviewShowsJsonAsText(string $value): void
    {
        $field = new Json();
        $doc = new DOMDocument();
        $doc->loadHTML('<body>' . $field->getPreviewHtml($field->normalizeValueFromRequest($value, null), new Entry()) . '</body>', LIBXML_NOERROR);
        $xpath = new DOMXPath($doc);

        self::assertSame(0, $xpath->query('//body//img')->length);
        self::assertSame($value, $xpath->query('//body/code')->item(0)?->textContent);
    }

    public static function previewDataProvider(): array
    {
        return [
            'valid JSON' => ['{"a":"<img src=x onerror=alert(1)>"}'],
            'invalid JSON' => ['{"a": <img src=x onerror=alert(1)>'],
        ];
    }
}
