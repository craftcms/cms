<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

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
    public function testPreviewPlaceholderHtmlWithNegativeStep(): void
    {
        $field = new Range(['min' => 0, 'max' => 3, 'step' => -1]);

        for ($i = 0; $i < 20; $i++) {
            self::assertContains($field->previewPlaceholderHtml(null, null), ['0', '1', '2', '3']);
        }
    }
}
