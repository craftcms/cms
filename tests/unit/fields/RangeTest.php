<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use craft\elements\Entry;
use craft\fields\Range;
use craft\test\TestCase;

/**
 * Unit tests for the Range field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class RangeTest extends TestCase
{
    public function testValuesSavedByNumberFieldsThatShowedAUnitKeepTheirNumber(): void
    {
        self::assertSame(42, (new Range())->normalizeValue(['value' => 42, 'unit' => 'meter'], null));
    }

    public function testPreviewHtmlShowsSuffixAsText(): void
    {
        $field = new Range(['suffix' => '<i>s</i>']);

        self::assertSame('5&lt;i&gt;s&lt;/i&gt;', $field->getPreviewHtml(5, new Entry()));
    }

    public function testPreviewPlaceholderHtmlWithNegativeStep(): void
    {
        $field = new Range(['min' => 0, 'max' => 3, 'step' => -1]);

        for ($i = 0; $i < 20; $i++) {
            self::assertContains($field->previewPlaceholderHtml(null, null), ['0', '1', '2', '3']);
        }
    }

    public function testPreviewPlaceholderHtmlWithMoreStepsThanPhpIntMax(): void
    {
        $field = new Range(['min' => -5, 'max' => 5, 'step' => 1e-18]);

        for ($i = 0; $i < 20; $i++) {
            $sample = (float)str_replace(',', '', $field->previewPlaceholderHtml(null, null));
            self::assertGreaterThanOrEqual(-5, $sample);
            self::assertLessThanOrEqual(5, $sample);
        }
    }
}
