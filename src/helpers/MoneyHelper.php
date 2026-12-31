<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\helpers;

use Craft;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Exception\ParserException;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;
use Money\Parser\DecimalMoneyParser;
use Money\Parser\IntlMoneyParser;
use NumberFormatter;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class MoneyHelper
{
    private static ISOCurrencies $_isoCurrencies;

    public static function toMoney(mixed $value): Money|false
    {
        if ($value instanceof Money) {
            return $value;
        }

        if (!is_array($value) || $value === [] || (!array_key_exists('value', $value) || !array_key_exists('currency', $value))) {
            return false;
        }

        if (is_array($value['value']) || is_bool($value['value'])) {
            throw new ParserException('Invalid money amount.');
        }

        if (isset($value['locale'])) {
            $value['value'] = Localization::normalizeNumber($value['value'], $value['locale']);
        }

        $currency = $value['currency'] instanceof Currency ? $value['currency'] : new Currency($value['currency']);

        return (new DecimalMoneyParser(self::_getIsoCurrencies()))
            ->parse((string)$value['value'], $currency);
    }

    /**
     * Convert money object to standard decimal string.
     */
    public static function toDecimal(mixed $value): string|false
    {
        if (!$value instanceof Money) {
            return false;
        }

        return (new DecimalMoneyFormatter(self::_getIsoCurrencies()))->format($value);
    }

    /**
     * Convert money object to localized currency string.
     */
    public static function toString(mixed $value, ?string $formatLocale = null): string|false
    {
        if (is_string($value)) {
            return $value;
        }

        if (!$value instanceof Money) {
            return false;
        }

        $locale = $formatLocale ?? Craft::$app->getFormattingLocale()->id;

        $numberFormatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        return (new IntlMoneyFormatter($numberFormatter, self::_getIsoCurrencies()))->format($value);
    }

    /**
     * Convert money object to localized decimal string.
     */
    public static function toNumber(mixed $value, ?string $formatLocale = null): string|false
    {
        if (is_string($value)) {
            return $value;
        }

        if (!$value instanceof Money) {
            return false;
        }

        $locale = $formatLocale ?? Craft::$app->getFormattingLocale()->id;

        // Don't format it as a currency, since some locales have different separators for currencies than for numbers
        $numberFormatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $numberFormatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, self::_getIsoCurrencies()->subunitFor($value->getCurrency()));

        return $numberFormatter->format((float)self::toDecimal($value));
    }

    /**
     * @since 5.2.9
     */
    public static function normalizeString(string $value, ?Currency $fallbackCurrency = null): string
    {
        $locale = Craft::$app->getFormattingLocale()->id;
        $numberFormatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $moneyParser = new IntlMoneyParser($numberFormatter, self::_getIsoCurrencies());

        $money = $moneyParser->parse($value, $fallbackCurrency);

        return $money->getAmount();
    }

    private static function _getIsoCurrencies(): ISOCurrencies
    {
        if (!isset(self::$_isoCurrencies)) {
            self::$_isoCurrencies = new ISOCurrencies();
        }

        return self::$_isoCurrencies;
    }
}
