<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use craft\elements\Entry;
use craft\fields\Number;
use craft\test\TestCase;

/**
 * Unit tests for the Number field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class NumberTest extends TestCase
{
    public function testBoundsOutsideIntegerRange(): void
    {
        $field = new Number(['max' => 1.5e25, 'step' => PHP_INT_MAX]);

        self::assertSame(1.5e25, $field->max);
        self::assertSame(PHP_INT_MAX, $field->step);
    }

    public function testWholeNumbersOutsideIntegerRange(): void
    {
        $field = new Number(['min' => null, 'previewFormat' => Number::FORMAT_CURRENCY, 'previewCurrency' => 'USD']);

        self::assertSame(-2.0e25, $field->serializeValue($field->normalizeValue('-20000000000000000000000000', null), null));
        self::assertSame('$10,000,000,000,000,000,000,000,000', $field->getPreviewHtml(1e25, new Entry()));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('previewPlaceholderHtmlDataProvider')]
    public function testPreviewPlaceholderHtml(array $config): void
    {
        $field = new Number($config + ['previewFormat' => Number::FORMAT_NONE]);

        for ($i = 0; $i < 20; $i++) {
            $sample = $field->previewPlaceholderHtml(null, null);

            self::assertIsNumeric($sample);
            self::assertGreaterThanOrEqual($config['min'], (float)$sample);
            self::assertLessThanOrEqual($config['max'], (float)$sample);
            // Allow float error, since rounding to 18 decimals can change a value's last bit
            self::assertEqualsWithDelta(round((float)$sample, $config['decimals']), (float)$sample, 4 * PHP_FLOAT_EPSILON * max(1, abs((float)$sample)));
        }
    }

    public static function previewPlaceholderHtmlDataProvider(): array
    {
        return [
            'three decimals' => [['decimals' => 3, 'min' => 1, 'max' => 2]],
            'fractional min and max' => [['decimals' => 2, 'min' => 0.5, 'max' => 0.75]],
            'fractional step' => [['decimals' => 2, 'min' => 0, 'max' => 1, 'step' => 0.25]],
            'negative step' => [['decimals' => 2, 'min' => 0, 'max' => 0.5, 'step' => -1]],
            'more steps than PHP_INT_MAX' => [['decimals' => 18, 'min' => 0, 'max' => 10]],
            'max just below a step' => [['decimals' => 0, 'min' => 0, 'max' => 2999999999, 'step' => 3000000000]],
            'large bounds' => [['decimals' => 0, 'min' => 1000000000000, 'max' => 1000000000001, 'step' => 1]],
        ];
    }

    public function testSettingsThatArentNumbersAreStillCast(): void
    {
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (localized setting, as posted by the field settings form)
        $field = new Number(['min' => ['locale' => 'en-US', 'value' => '1.2.3']]);

        self::assertSame(1.2, $field->min);
    }

    #[DataProvider('previewFormatDataProvider')]
    public function testPreviewHtmlShowsValuesThatArentNumbersAsText(string $previewFormat): void
    {
        $field = new Number(['previewFormat' => $previewFormat, 'previewCurrency' => 'USD', 'decimals' => 2]);

        self::assertSame('12&lt;b&gt;kg', $field->getPreviewHtml('12<b>kg', new Entry()));
    }

    public static function previewFormatDataProvider(): array
    {
        return [
            'decimal' => [Number::FORMAT_DECIMAL],
            'currency' => [Number::FORMAT_CURRENCY],
            'unformatted' => [Number::FORMAT_NONE],
        ];
    }

    public function testPreviewPlaceholderHtmlCanSampleMax(): void
    {
        $field = new Number(['decimals' => 1, 'min' => 0.2, 'max' => 0.3, 'previewFormat' => Number::FORMAT_NONE]);
        $samples = [];

        for ($i = 0; $i < 30; $i++) {
            $samples[] = $field->previewPlaceholderHtml(null, null);
        }

        self::assertContains('0.3', $samples);
    }
}
