<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\helpers;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\helpers\MoneyHelper;
use craft\test\TestCase;
use Money\Currency;
use Money\Money;

/**
 * Unit tests for the Money Helper class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class MoneyHelperTest extends TestCase
{
    #[DataProvider('toMoneyDataProvider')]
    public function testToMoney(mixed $value, Money|false $expected): void
    {
        self::assertEquals($expected, MoneyHelper::toMoney($value));
    }

    #[DataProvider('toDecimalDataProvider')]
    public function testToDecimal(mixed $value, mixed $expected): void
    {
        self::assertEquals($expected, MoneyHelper::toDecimal($value));
    }

    #[DataProvider('toNumberDataProvider')]
    public function testToNumber(mixed $value, mixed $expected, ?string $locale = null): void
    {
        if ($locale) {
            $oldLocale = Craft::$app->getFormattingLocale()->id;
            Craft::$app->getFormattingLocale()->id = $locale;
        }

        self::assertEquals($expected, MoneyHelper::toNumber($value));

        if ($locale) {
            Craft::$app->getFormattingLocale()->id = $oldLocale;
        }
    }

    #[DataProvider('toNumberRoundTripDataProvider')]
    public function testToNumberRoundTrip(string $locale, Money $money): void
    {
        self::assertEquals($money, MoneyHelper::toMoney([
            'value' => MoneyHelper::toNumber($money, $locale),
            'currency' => $money->getCurrency(),
            'locale' => $locale,
        ]));
    }

    #[DataProvider('toStringDataProvider')]
    public function testToString(mixed $value, mixed $expected, ?string $locale = null): void
    {
        self::assertEquals($expected, MoneyHelper::toString($value, $locale));
    }

    /**
     * @return array[]
     */
    public static function toStringDataProvider(): array
    {
        return [
            [null, false, null],
            ['1,234.56', '1,234.56', null],
            [Money::USD('123456'), '$1,234.56', null],
            [Money::USD('123456'), "US$\xc2\xa01.234,56", 'nl'],
        ];
    }

    /**
     * @return array[]
     */
    public static function toNumberDataProvider(): array
    {
        return [
            [null, false, null],
            ['1,234.56', '1,234.56', null],
            [Money::USD('123456'), '1,234.56', null],
            [Money::USD('123456'), '1.234,56', 'nl'],
            [Money::USD('100000000'), '1,000,000', null],
            [Money::USD('-1999'), '-19.99', null],
            [Money::JPY('123456'), '123,456', null],
            [Money::BHD('123456'), '123.456', null],
            [Money::CLF('12345'), '1.2345', null],
            // Locales with different separators for currencies than for numbers
            [Money::USD('1999'), '19,99', 'fr-CH'],
            [Money::CHF('1999'), '19,99', 'fr-CH'],
            [Money::USD('123456'), '1.234,56', 'en-NL'],
            [Money::EUR('123456'), '1.234,56', 'en-NL'],
            // Euros have their own separators in en-DK
            [Money::EUR('123456'), '1.234,56', 'en-DK'],
            [Money::DKK('123456'), '1.234,56', 'en-DK'],
        ];
    }

    public static function toNumberRoundTripDataProvider(): array
    {
        return [
            ['en-US', Money::USD('123456')],
            ['nl', Money::EUR('-123456')],
            ['nl', Money::JPY('123456')],
            ['nl', Money::BHD('123456')],
            ['nl', Money::CLF('-12345')],
            ['de-AT', Money::USD('123456')],
            ['fr-CH', Money::USD('123456')],
            ['en-NL', Money::USD('123456')],
            ['en-NL', Money::EUR('123456')],
            ['en-DK', Money::EUR('123456')],
        ];
    }

    /**
     * @return array[]
     */
    public static function toDecimalDataProvider(): array
    {
        return [
            [Money::USD('123456'), '1234.56'],
            [Money::JPY('123456'), '123456'],
            [Money::BHD('123456'), '123.456'],
            [null, false],
        ];
    }

    public static function toMoneyDataProvider(): array
    {
        return [
            [null, false],
            [Money::USD(100), new Money(100, new Currency('USD'))],
            [['value' => '1.25', 'currency' => 'USD'], Money::USD('125')],
            [['value' => '1.234,56', 'currency' => 'USD', 'locale' => 'nl'], Money::USD('123456')],
        ];
    }
}
