<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\enums;

use Craft;
use craft\web\twig\AllowedInSandbox;
use IntlException;
use MessageFormatter;
use NumberFormatter;

/**
 * The kinds of units a Number field can show.
 *
 * Units are identified by their [CLDR](https://cldr.unicode.org/) names, such as `kilometer`, which ICU formats in
 * every locale, and which JavaScript’s `Intl.NumberFormat` accepts as its `unit` option.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
#[AllowedInSandbox]
enum UnitType : string
{
    /**
     * The most decimal places numbers can be formatted with, which is as many as Number fields store.
     */
    public const MAX_DECIMALS = 16;

    case Distance = 'distance';
    case Duration = 'duration';
    case FileSize = 'fileSize';
    case Weight = 'weight';

    public function label(): string
    {
        return match ($this) {
            self::Distance => Craft::t('app', 'Distance'),
            self::Duration => Craft::t('app', 'Duration'),
            self::FileSize => Craft::t('app', 'File Size'),
            self::Weight => Craft::t('app', 'Weight'),
        };
    }

    /**
     * Returns the type’s units, in their default order.
     *
     * @return string[]
     */
    public function units(): array
    {
        return match ($this) {
            self::Distance => ['millimeter', 'centimeter', 'meter', 'kilometer', 'inch', 'foot', 'yard', 'mile'],
            self::Duration => ['millisecond', 'second', 'minute', 'hour', 'day', 'week', 'month', 'year'],
            self::FileSize => ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'],
            self::Weight => ['milligram', 'gram', 'kilogram', 'ounce', 'pound'],
        };
    }

    /**
     * Returns the type a unit belongs to, if any.
     */
    public static function fromUnit(string $unit): ?self
    {
        foreach (self::cases() as $type) {
            if (in_array($unit, $type->units(), true)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Returns a unit’s short label, such as “km”, in the formatting locale.
     */
    public static function unitLabel(string $unit): string
    {
        return self::unitText($unit, 'unit-width-short', 5);
    }

    /**
     * Returns a unit’s name, such as “Kilometer”, in the formatting locale.
     */
    public static function unitName(string $unit): string
    {
        $name = self::unitText($unit, 'unit-width-full-name', 1);
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /**
     * Formats a number with a unit, such as “1,234.5 km”, in the formatting locale.
     *
     * @param int|null $decimals The number of decimal places to show, from 0 to [[MAX_DECIMALS]]. All of them are shown by default.
     */
    public static function format(int|float $number, string $unit, ?int $decimals = null): string
    {
        if ($decimals !== null) {
            $decimals = max(0, min($decimals, self::MAX_DECIMALS));
        }

        // MessageFormatter reads numbers as floats, so integers too large for one to hold exactly are formatted with
        // NumberFormatter, in place of a stand-in with the same last digits, which has the same plural form
        if (is_int($number) && ($number > 2 ** 53 || $number < -(2 ** 53)) && self::formatter($unit, 'unit-width-short') !== null) {
            $standIn = ($number < 0 ? -1 : 1) * (abs($number % 1000000) + 1000000);
            $digits = new NumberFormatter(Craft::$app->getFormattingLocale()->id, NumberFormatter::DECIMAL);

            if ($decimals !== null) {
                $digits->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
                $digits->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            }

            return str_replace(
                (string)$digits->format($standIn, NumberFormatter::TYPE_INT64),
                (string)$digits->format($number, NumberFormatter::TYPE_INT64),
                self::format($standIn, $unit, $decimals),
            );
        }

        $precision = match (true) {
            $decimals === null => ' precision-unlimited',
            $decimals === 0 => ' precision-integer',
            default => ' .' . str_repeat('0', $decimals),
        };
        $formatted = self::formatter($unit, "unit-width-short$precision")?->format([$number]);

        if (is_string($formatted)) {
            return $formatted;
        }

        $number = $decimals === null ? (string)$number : Craft::$app->getFormatter()->asDecimal($number, $decimals);
        return sprintf('%s %s', $number, self::unitLabel($unit));
    }

    /**
     * Returns a unit’s label without a number, formatted as if for the given number, so it takes that number’s plural form.
     */
    private static function unitText(string $unit, string $width, int $number): string
    {
        static $texts = [];
        $locale = Craft::$app->getFormattingLocale()->id;

        if (!isset($texts[$locale][$unit][$width])) {
            $formatted = self::formatter($unit, $width)?->format([$number]);

            if (is_string($formatted)) {
                $digits = (string)(new NumberFormatter($locale, NumberFormatter::DECIMAL))->format($number);
                $text = (string)preg_replace('/^[\s\x{00A0}\x{202F}\x{200E}\x{200F}\x{061C}]+|[\s\x{00A0}\x{202F}\x{200E}\x{200F}\x{061C}]+$/u', '', str_replace($digits, '', $formatted));
            } else {
                $text = $unit;
            }

            $texts[$locale][$unit][$width] = $text;
        }

        return $texts[$locale][$unit][$width];
    }

    /**
     * Returns an ICU formatter for a unit, or `null` if the unit is unknown or ICU can’t format units.
     */
    private static function formatter(string $unit, string $options): ?MessageFormatter
    {
        $type = self::fromUnit($unit);

        if ($type === null) {
            return null;
        }

        $category = match ($type) {
            self::Distance => 'length',
            self::Duration => 'duration',
            self::FileSize => 'digital',
            self::Weight => 'mass',
        };

        // ICU builds older than 64 can’t parse number skeletons
        try {
            return MessageFormatter::create(Craft::$app->getFormattingLocale()->id, "{0, number, ::measure-unit/$category-$unit $options}");
        } catch (IntlException) {
            return null;
        }
    }
}
