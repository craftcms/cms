<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\fields\Money;
use craft\test\TestCase;
use Money\Currency;

/**
 * Unit tests for the Money custom field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class MoneyTest extends TestCase
{
    public Money $field;

    protected function _before(): void
    {
        $this->field = new Money();
    }

    #[DataProvider('constructorDataProvider')]
    public function testConstruct(array $config, array $expected): void
    {
        $moneyField = new Money($config);

        foreach ($expected as $attr => $value) {
            self::assertEquals($value, $moneyField->$attr);
        }
    }

    #[DataProvider('normalizeValueDataProvider')]
    public function testNormalizeValue(mixed $money, string $value, ?string $defaultValue, ?ElementInterface $element): void
    {
        $this->field->defaultValue = $defaultValue !== null ? (float)$defaultValue : null;
        $normalized = $this->field->normalizeValue($money, $element);

        self::assertInstanceOf(\Money\Money::class, $normalized);
        self::assertSame($value, $normalized->getAmount());
    }

    #[DataProvider('getTableAttributeHtmlDataProvider')]
    public function testGetTableAttributeHtml(mixed $value, string $expected, ?string $locale = null): void
    {
        if ($locale) {
            $oldLocaleId = Craft::$app->getFormattingLocale()->id;
            Craft::$app->getFormattingLocale()->id = $locale;
        }

        $html = $this->field->getPreviewHtml($value, new Entry());

        self::assertSame($expected, $html);

        if ($locale) {
            Craft::$app->getFormattingLocale()->id = $oldLocaleId;
        }
    }

    #[DataProvider('serializeValueDataProvider')]
    public function testSerializeValue(?\Money\Money $value, ?string $expected): void
    {
        $serialized = $this->field->serializeValue($value);

        if ($value instanceof \Money\Money) {
            self::assertIsString($serialized);
        } else {
            self::assertNull($serialized);
        }
        self::assertEquals($expected, $serialized);
    }

    /**
     * @return array[]
     */
    public static function constructorDataProvider(): array
    {
        return [
            [
                [
                    'currency' => 'USD',
                    'defaultValue' => '123',
                    'min' => '100',
                    'max' => '456',
                ],
                [
                    'currency' => 'USD',
                    'defaultValue' => '123',
                    'min' => '100',
                    'max' => '456',
                ],
            ],
            [
                [
                    'currency' => 'USD',
                    'defaultValue' => ['locale' => 'nl', 'value' => '1.234,56'],
                    'min' => ['locale' => 'nl', 'value' => '100'],
                    'max' => ['locale' => 'nl', 'value' => '5000,00'],
                ],
                [
                    'currency' => 'USD',
                    'defaultValue' => '123456',
                    'min' => '10000',
                    'max' => '500000',
                ],
            ],
        ];
    }

    /**
     * @return array[]
     */
    public static function normalizeValueDataProvider(): array
    {
        $freshEntry = new Entry();
        $freshEntry->setIsFresh(true);

        return [
            'money-object' => [new \Money\Money(100, new Currency('USD')), '100', null, null],
            'default-value' => [null, '123', '123', $freshEntry],
            'array-passed' => [
                [
                    'value' => '1,23',
                    'locale' => 'nl',
                ], '123', null, null,
            ],
            // Saved by a Number field that showed a unit, before the field was converted
            'number-with-unit' => [['value' => 1050, 'unit' => 'mile'], '1050', null, null],
        ];
    }

    /**
     * @return array[]
     */
    public static function getTableAttributeHtmlDataProvider(): array
    {
        return [
            [new \Money\Money('100', new Currency('USD')), '$1.00', null],
            ['$1.00', '$1.00', null],
            ['<b>12</b>', '&lt;b&gt;12&lt;/b&gt;', null],
            [new \Money\Money('100', new Currency('USD')), "US$\xc2\xa01,00", 'nl'],
        ];
    }

    /**
     * @return array[]
     */
    public static function serializeValueDataProvider(): array
    {
        return [
            [null, null],
            [new \Money\Money('100', new Currency('USD')), '100'],
        ];
    }
}
