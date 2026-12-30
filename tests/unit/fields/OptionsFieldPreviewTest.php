<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use craft\elements\Entry;
use craft\fields\BaseOptionsField;
use craft\fields\Checkboxes;
use craft\fields\Dropdown;
use craft\fields\MultiSelect;
use craft\fields\RadioButtons;
use craft\test\TestCase;
use DOMDocument;
use DOMXPath;

/**
 * Unit tests for options fields’ previews.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class OptionsFieldPreviewTest extends TestCase
{
    #[DataProvider('previewDataProvider')]
    public function testPreviewShowsLabelsAndValuesAsText(BaseOptionsField $field, mixed $value): void
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<body>' . $field->getPreviewHtml($field->normalizeValue($value, null), new Entry()) . '</body>', LIBXML_NOERROR);
        $body = $doc->getElementsByTagName('body')->item(0);

        self::assertSame(0, (new DOMXPath($doc))->query('//body//i')->length);
        self::assertSame('<i>x</i>', $body->textContent);
    }

    public static function previewDataProvider(): array
    {
        $options = [['label' => 'A', 'value' => 'a', 'default' => false]];
        $htmlLabelOptions = [['label' => '<i>x</i>', 'value' => 'a', 'default' => false]];

        return [
            'custom Checkboxes value' => [new Checkboxes(['customOptions' => true, 'options' => $options]), ['<i>x</i>']],
            'custom Radio Buttons value' => [new RadioButtons(['customOptions' => true, 'options' => $options]), '<i>x</i>'],
            'Dropdown value that’s no longer an option' => [new Dropdown(['options' => $options]), '<i>x</i>'],
            'Dropdown option label' => [new Dropdown(['options' => $htmlLabelOptions]), 'a'],
            'Multi-select option label' => [new MultiSelect(['options' => $htmlLabelOptions]), ['a']],
        ];
    }
}
