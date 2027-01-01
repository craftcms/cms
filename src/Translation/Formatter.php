<?php

declare(strict_types=1);

namespace CraftCms\Cms\Translation;

use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use DateInterval;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Date;
use IntlDateFormatter;
use IntlTimeZone;
use InvalidArgumentException;
use Locale as IntlLocale;
use NumberFormatter;
use RoundingMode;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Scoped]
class Formatter
{
    public const string FORMAT_WIDTH_SHORT = 'short';

    public const string FORMAT_WIDTH_LONG = 'long';

    /** Where a date or time written from a pattern goes in a timestamp’s phrase, until it’s put in. */
    private const string PATTERN_MARKER = "\u{E000}";

    public ?string $locale {
        get => $this->locale ?? app()->getLocale();
    }

    /**
     * The locale that words are written in, such as “Today”, “on Monday” or “2 hours ago”. The control panel sets
     * it to the user’s language, as their formatting locale only picks the conventions dates and numbers follow.
     * Defaults to {@see self::$locale}.
     */
    public ?string $textLocale {
        get => $this->textLocale ?? $this->locale;
    }

    public string $timeZone {
        get => $this->timeZone ?? Cms::timezone();
    }

    public string $defaultDateFormat = 'medium';

    /**
     * @var int The base at which a kilobyte is calculated (1000 or 1024 bytes per kilobyte),
     *          used by {@see self::asShortSize}.
     */
    public int $sizeFormatBase = 1024;

    /** @var array<string, int> */
    private array $defaultDateFormats = [
        'short' => IntlDateFormatter::SHORT,
        'medium' => IntlDateFormatter::MEDIUM,
        'long' => IntlDateFormatter::LONG,
        'full' => IntlDateFormatter::FULL,
    ];

    /** @var array<string, int|array{date: string, time: string, datetime: string}> */
    public array $dateTimeFormats = [
        'short' => IntlDateFormatter::SHORT,
        'medium' => IntlDateFormatter::MEDIUM,
        'long' => IntlDateFormatter::LONG,
        'full' => IntlDateFormatter::FULL,
    ];

    /** @var array<string, IntlDateFormatter> */
    private array $dateFormatters = [];

    /** @var array<string, list<string>> */
    private array $sharedDayPeriods = [];

    public function asCurrency(mixed $value, ?string $currency = null, bool $stripZeros = false): string
    {
        $value = $this->normalizeNumericValue($value);

        $formatter = new NumberFormatter(
            $this->locale,
            NumberFormatter::CURRENCY,
        );

        $omitDecimals = ($stripZeros && floor($value) == $value);

        if ($omitDecimals) {
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 0);
        }

        if (! $currency) {
            return $formatter->format($value);
        }

        return $formatter->formatCurrency($value, $currency);
    }

    public function asDate(int|string|DateTimeInterface $value, ?string $format = null): string
    {
        $format ??= $this->defaultDateFormat;
        [$value] = $this->parseDate($value, $format, false);

        if (is_string($value)) {
            return $value;
        }

        $format = $this->dateTimeFormats[$format]['date'] ?? $format;

        if (isset($this->defaultDateFormats[$format])) {
            return $this->dateFormatter(
                dateType: $this->defaultDateFormats[$format] ?? IntlDateFormatter::NONE,
                timeType: IntlDateFormatter::NONE,
            )->format($value->toDateTime());
        }

        return $this->dateFormatter(
            pattern: $format,
        )->format($value->toDateTime());
    }

    public function asDateTime(int|string|DateTimeInterface $value, ?string $format = null, bool $withTimeZone = false): string
    {
        $value = DateTimeHelper::toDateTime(
            value: $value,
            assumeSystemTimeZone: false,
            setToSystemTimeZone: false,
        );

        $format ??= $this->defaultDateFormat;
        [$value] = $this->parseDate($value, $format, $withTimeZone);

        if (is_string($value)) {
            return $value;
        }

        $format = $this->dateTimeFormats[$format]['datetime'] ?? $format;

        $dateFormatter = isset($this->defaultDateFormats[$format])
            ? $this->dateFormatter(
                dateType: $this->defaultDateFormats[$format] ?? IntlDateFormatter::NONE,
                timeType: $this->defaultDateFormats[$format] ?? IntlDateFormatter::NONE,
            )
            : $this->dateFormatter(
                pattern: $format,
            );

        return $this->appendTimeZone($dateFormatter, $value, $withTimeZone);
    }

    /**
     * @param  array<int, int>  $attributes
     */
    public function asDecimal(mixed $value, ?int $decimals = null, array $attributes = []): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) && $this->willBeMisrepresented($value)) {
            return $this->asDecimalFallback($value, $decimals);
        }

        $value = $this->normalizeNumericValue($value);

        $formatter = new NumberFormatter(
            locale: $this->locale,
            style: NumberFormatter::DECIMAL,
        );

        if ($decimals !== null) {
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
        }

        foreach ($attributes as $attribute => $attributeValue) {
            $formatter->setAttribute($attribute, $attributeValue);
        }

        return $formatter->format($value);
    }

    private function asDecimalFallback(mixed $value, ?int $decimals = null): string
    {
        if (empty($value)) {
            $value = 0;
        }

        $value = $this->normalizeDecimalStringValue((string) $value);

        $negative = str_starts_with($value, '-');
        $decimals ??= 2;

        // checking if fractional part must be rounded
        // checking if integer part must be rounded
        $rounded = bcround(ltrim($value, '+-'), max(0, $decimals), $decimals < 0 ? RoundingMode::TowardsZero : RoundingMode::HalfAwayFromZero);

        [$integerPart, $fractionalPart] = array_pad(explode('.', $rounded, 2), 2, '');
        $decimalOutput = $decimals > 0
            ? new Locale($this->locale)->getNumberSymbol(Locale::SYMBOL_DECIMAL_SEPARATOR).$fractionalPart
            : '';

        if (strlen($integerPart) > 3) {
            $thousandSeparator = new Locale($this->locale)->getNumberSymbol(Locale::SYMBOL_GROUPING_SEPARATOR);

            $integerPart = strrev(implode(',', str_split(strrev($integerPart), 3)));
            if ($thousandSeparator !== ',') {
                $integerPart = str_replace(',', $thousandSeparator, $integerPart);
            }
        }

        return ($negative ? '-' : '').$integerPart.$decimalOutput;
    }

    public function asDuration(DateInterval|string|int|float|null $value, string $implodeString = ', ', string $negativeSign = '-'): string
    {
        if ($value === null) {
            return '';
        }

        [$interval, $isNegative] = match (true) {
            $value instanceof DateInterval => [
                $value,
                $value->invert,
            ],
            is_numeric($value) => [
                Date::createFromTimestampUTC(abs((int) $value))->diff(Date::createFromTimestampUTC(0)),
                $value < 0,
            ],
            str_starts_with($value, 'P-') => [
                new DateInterval('P'.substr($value, 2)),
                true,
            ],
            default => [
                $interval = new DateInterval($value),
                $interval->invert,
            ]
        };

        $parts = [];
        if ($interval->y > 0) {
            $parts[] = t('{delta, plural, =1{1 year} other{# years}}', ['delta' => $interval->y], locale: $this->textLocale);
        }
        if ($interval->m > 0) {
            $parts[] = t('{delta, plural, =1{1 month} other{# months}}', ['delta' => $interval->m], locale: $this->textLocale);
        }
        if ($interval->d > 0) {
            $parts[] = t('{delta, plural, =1{1 day} other{# days}}', ['delta' => $interval->d], locale: $this->textLocale);
        }
        if ($interval->h > 0) {
            $parts[] = t('{delta, plural, =1{1 hour} other{# hours}}', ['delta' => $interval->h], locale: $this->textLocale);
        }
        if ($interval->i > 0) {
            $parts[] = t('{delta, plural, =1{1 minute} other{# minutes}}', ['delta' => $interval->i], locale: $this->textLocale);
        }
        if ($interval->s > 0) {
            $parts[] = t('{delta, plural, =1{1 second} other{# seconds}}', ['delta' => $interval->s], locale: $this->textLocale);
        }
        if ($interval->s === 0 && $parts === []) {
            $parts[] = t('{delta, plural, =1{1 second} other{# seconds}}', ['delta' => $interval->s], locale: $this->textLocale);
            $isNegative = false;
        }

        if ($parts === []) {
            return '';
        }

        return ($isNegative ? $negativeSign : '').implode($implodeString, $parts);
    }

    public function asInteger(mixed $value): string
    {
        return $this->asDecimal($value, 0, [
            NumberFormatter::ROUNDING_MODE => NumberFormatter::ROUND_FLOOR,
        ]);
    }

    public function asPercent(mixed $value, ?int $decimals = null): string
    {
        if (is_string($value) && $this->willBeMisrepresented($value)) {
            return $this->asPercentFallback($value, $decimals);
        }

        if (empty($value)) {
            $value = 0;
        } elseif ($decimals === null && is_numeric($value)) {
            $decimals = strpos(strrev((string) ($value * 100)), '.') ?: 0;
        }

        $value = $this->normalizeNumericValue($value);

        $formatter = new NumberFormatter(
            locale: $this->locale,
            style: NumberFormatter::PERCENT,
        );

        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals ?? 0);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals ?? 0);

        return $formatter->format($value);
    }

    private function asPercentFallback(mixed $value, ?int $decimals = null): string
    {
        if (empty($value)) {
            $value = 0;
        }

        $decimals ??= 0;
        $value = $this->normalizeDecimalStringValue((string) $value);
        $scale = strlen(explode('.', $value, 2)[1] ?? '');
        $multipliedValue = bcmul($value, '100', $scale);

        return $this->asDecimalFallback($multipliedValue, $decimals).'%';
    }

    public function asRelativeTime(DateInterval|string|int|DateTimeInterface|null $value, string|int|DateTimeInterface|null $referenceTime = null): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof DateInterval) {
            return CarbonInterval::instance($value)
                ->locale($this->textLocale)
                ->forHumans(CarbonInterface::DIFF_RELATIVE_TO_NOW, false, 1);
        }

        $dateThen = DateTimeHelper::toDateTime(
            value: $value,
            assumeSystemTimeZone: false,
            setToSystemTimeZone: false,
        ) ?: throw new InvalidArgumentException("'$value' is not a valid date time value.");

        $dateThen = Date::instance($dateThen)->setTimezone($this->timeZone);

        $dateNow = $referenceTime === null
            ? Date::now($this->timeZone)
            : (DateTimeHelper::toDateTime(
                value: $referenceTime,
                assumeSystemTimeZone: false,
                setToSystemTimeZone: false,
            ) ?: throw new InvalidArgumentException("'$referenceTime' is not a valid date time value."));

        $dateNow = Date::instance($dateNow)->setTimezone($this->timeZone);

        return $dateThen
            ->locale($this->textLocale)
            ->diffForHumans($dateNow, CarbonInterface::DIFF_RELATIVE_TO_NOW);
    }

    public function asSize(string|int|float|null $bytes, ?int $decimals = null): string
    {
        if ($bytes === null) {
            return '';
        }

        $bytes = $this->normalizeNumericValue($bytes);

        if ($bytes < $this->sizeFormatBase) {
            return t('{nFormatted} {n, plural, =1{byte} other{bytes}}', [
                'n' => $bytes,
                'nFormatted' => $this->asDecimal($bytes, 0),
            ], locale: $this->textLocale);
        }

        $units = $this->sizeFormatBase === 1024
            ? [['byte', 'bytes'], ['kibibyte', 'kibibytes'], ['mebibyte', 'mebibytes'], ['gibibyte', 'gibibytes'], ['tebibyte', 'tebibytes'], ['pebibyte', 'pebibytes']]
            : [['byte', 'bytes'], ['kilobyte', 'kilobytes'], ['megabyte', 'megabytes'], ['gigabyte', 'gigabytes'], ['terabyte', 'terabytes'], ['petabyte', 'petabytes']];

        $index = floor(log($bytes, $this->sizeFormatBase));
        $value = $bytes / ($this->sizeFormatBase ** $index);
        $unit = $units[(int) $index];

        return t("{nFormatted} {n, plural, =1{{$unit[0]}} other{{$unit[1]}}}", [
            'n' => abs($value),
            'nFormatted' => $this->asDecimal($value, $decimals),
        ], locale: $this->textLocale);
    }

    public function asShortSize(string|int|float|null $bytes, ?int $decimals = null): string
    {
        if ($bytes === null) {
            return '';
        }

        $bytes = $this->normalizeNumericValue($bytes);

        if ($bytes < $this->sizeFormatBase) {
            return t('{nFormatted} B', [
                'nFormatted' => $this->asDecimal($bytes, 0),
            ], locale: $this->textLocale);
        }

        $units = $this->sizeFormatBase === 1024
            ? ['B', 'KIB', 'MIB', 'GIB', 'TIB', 'PIB']
            : ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        $index = floor(log($bytes, $this->sizeFormatBase));
        $value = $bytes / ($this->sizeFormatBase ** $index);

        return t("{nFormatted} {$units[(int) $index]}", [
            'nFormatted' => $this->asDecimal($value, $decimals),
        ], locale: $this->textLocale);
    }

    public function asTime(int|string|DateTimeInterface $value, ?string $format = null, bool $withTimeZone = false): string
    {
        $format ??= $this->defaultDateFormat;
        [$value] = $this->parseDate($value, $format, $withTimeZone);

        if (is_string($value)) {
            return $value;
        }

        $format = $this->dateTimeFormats[$format]['time'] ?? $format;

        $dateFormatter = isset($this->defaultDateFormats[$format])
            ? $this->dateFormatter(
                dateType: IntlDateFormatter::NONE,
                timeType: $this->defaultDateFormats[$format] ?? IntlDateFormatter::NONE,
            )
            : $this->dateFormatter(
                pattern: $format,
            );

        return $this->appendTimeZone($dateFormatter, $value, $withTimeZone);
    }

    /**
     * Formats a value, appending the abbreviation of the time zone it's
     * displayed in — the formatter's, as of that date — when requested and the
     * format doesn't already show a time zone, as the long and full ones do.
     */
    private function appendTimeZone(IntlDateFormatter $dateFormatter, CarbonInterface $value, bool $withTimeZone): string
    {
        $formatted = (string) $dateFormatter->format($value->toDateTime());

        if (! $withTimeZone || $formatted === '' || $this->patternShowsTimeZone($dateFormatter->getPattern())) {
            return $formatted;
        }

        return $formatted.' '.DateTimeHelper::timeZoneAbbreviation(new DateTimeZone($this->timeZone), $value);
    }

    /** Whether an ICU date pattern has a time zone field, ignoring quoted text. */
    private function patternShowsTimeZone(string $pattern): bool
    {
        return (bool) preg_match('/[zZvVOXx]/', (string) preg_replace("/'[^']*'/", '', $pattern));
    }

    /**
     * Returns a formatter for dates in the formatting locale's own calendar,
     * such as the Persian calendar for `fa`, or the Buddhist calendar for
     * `th`. A locale ID can pick a calendar explicitly, as with
     * `ja-JP@calendar=japanese`.
     */
    private function dateFormatter(
        int $dateType = IntlDateFormatter::FULL,
        int $timeType = IntlDateFormatter::FULL,
        ?string $pattern = null,
        ?DateTimeZone $timeZone = null,
        int $calendar = IntlDateFormatter::TRADITIONAL,
    ): IntlDateFormatter {
        $locale = $this->locale;
        $timeZone ??= $this->timeZone;
        $key = serialize([$locale, IntlLocale::getDefault(), $timeZone instanceof DateTimeZone ? $timeZone->getName() : $timeZone, $dateType, $timeType, $pattern, $calendar]);

        return $this->dateFormatters[$key] ??= new IntlDateFormatter(
            locale: $locale,
            dateType: $dateType,
            timeType: $timeType,
            timezone: $timeZone,
            calendar: $calendar,
            pattern: $pattern,
        );
    }

    public function asTimestamp(int|string|DateTimeInterface $value, ?string $format = null, bool $withPreposition = false): string
    {
        [$phrase, $pattern] = $this->timestampPhrase($value, $format, $withPreposition);

        return $pattern === null ? $phrase : str_replace(self::PATTERN_MARKER, $pattern, $phrase);
    }

    /**
     * Returns a timestamp as [[asTimestamp()]] does, as HTML: the part written from one of this formatter’s
     * patterns, such as the time in “at 2:05 PM”, is marked with its language when it needs one (see
     * [[patternLang()]]), and the words around it are left in the text locale’s.
     */
    public function timestampHtml(int|string|DateTimeInterface $value, ?string $format = null, bool $withPreposition = false): string
    {
        [$phrase, $pattern] = $this->timestampPhrase($value, $format, $withPreposition);
        $html = Html::encode($phrase);

        return $pattern === null ? $html : str_replace(self::PATTERN_MARKER, $this->patternHtml($pattern), $html);
    }

    /**
     * Returns a timestamp’s phrase, with [[PATTERN_MARKER]] where the date or time written from a pattern goes, and
     * that date or time; or the timestamp in words, and null.
     *
     * @return array{0: string, 1: ?string}
     */
    private function timestampPhrase(int|string|DateTimeInterface $value, ?string $format, bool $withPreposition): array
    {
        $format ??= $this->defaultDateFormat;
        [$dateTime, $hasTimeInfo] = $this->parseDate($value, $format, false);

        if (is_string($dateTime)) {
            return [$dateTime, null];
        }

        $words = $this->timestampWords($dateTime, $hasTimeInfo, $withPreposition);

        if ($words !== null) {
            return [$words, null];
        }

        if ($dateTime->isToday()) {
            return [
                $withPreposition ? t('at {time}', ['time' => self::PATTERN_MARKER], locale: $this->textLocale) : self::PATTERN_MARKER,
                $this->asTime($dateTime, $format),
            ];
        }

        return [
            $withPreposition ? t('on {date}', ['date' => self::PATTERN_MARKER], locale: $this->textLocale) : self::PATTERN_MARKER,
            $this->asDate($dateTime, $format),
        ];
    }

    /**
     * Returns the language tag to mark {@see self::asTimestamp()}’s output with, for a timestamp without a preposition.
     * It’s null for one written in words, such as “Yesterday” or “Monday”.
     *
     * @see self::patternLang()
     */
    public function timestampLang(int|string|DateTimeInterface $value, ?string $format = null): ?string
    {
        [$dateTime, $hasTimeInfo] = $this->parseDate($value, $format ?? $this->defaultDateFormat, false);

        if (is_string($dateTime) || $this->timestampWords($dateTime, $hasTimeInfo, false) !== null) {
            return null;
        }

        return $this->patternLang($this->asTimestamp($value, $format));
    }

    /** The words for a timestamp that’s recent enough to have them, or null for one to write from a pattern. */
    private function timestampWords(CarbonInterface $dateTime, bool $hasTimeInfo, bool $withPreposition): ?string
    {
        if ($dateTime->isToday()) {
            if ($hasTimeInfo) {
                return null;
            }

            return $withPreposition
                ? t('today', locale: $this->textLocale)
                : t('Today', locale: $this->textLocale);
        }

        if ($dateTime->isYesterday()) {
            return $withPreposition
                ? t('yesterday', locale: $this->textLocale)
                : t('Yesterday', locale: $this->textLocale);
        }

        if (
            $dateTime->clone()->addDays(7)->isNowOrFuture()
            && $dateTime->isBefore(Date::now($this->timeZone)->addDays(6)->endOfDay())
        ) {
            $day = (int) $dateTime->format('w');
            $dayName = new Locale($this->textLocale)->getWeekDayName($day);

            return $withPreposition
                ? t('on {day}', ['day' => $dayName], locale: $this->textLocale)
                : $dayName;
        }

        return null;
    }

    /**
     * Returns the language tag to mark a date or time written from one of this formatter’s patterns with, such as
     * “4 noiembrie 2026”, so screen readers read it in that language: the formatting locale’s, when its language
     * differs from the one words are written in and the text has letters. Numeric dates and times, such as
     * “04.11.2026”, read the same either way, so they get none, as do times whose only letters are an AM or PM
     * marker written the same in the language words are written in, such as Spanish “7:03 p.m.” for English.
     */
    public function patternLang(string $formatted): ?string
    {
        $tag = self::languageTag($this->locale);

        if (
            Locale::languageId($tag) === Locale::languageId(self::languageTag($this->textLocale))
            || ! preg_match('/\p{L}/u', (string) preg_replace(
                array_map(fn (string $marker): string => '/(?<!\p{L})'.preg_quote($marker, '/').'(?!\p{L})/u', $this->sharedDayPeriods()),
                '',
                $formatted,
            ))
        ) {
            return null;
        }

        return $tag;
    }

    /**
     * Returns the formatting locale’s AM and PM markers that the text locale writes the same, ignoring case, dots and
     * spaces, such as Spanish “p.m.” and English “PM”.
     *
     * @return list<string>
     */
    private function sharedDayPeriods(): array
    {
        $key = "$this->locale|$this->textLocale";

        return $this->sharedDayPeriods[$key] ??= (function (): array {
            $markers = fn (string $locale): array => array_map(
                fn (int $hour): string => (string) new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'a')
                    ->format(gmmktime($hour, 0, 0, 1, 1, 2026)),
                [0, 12],
            );
            $normalize = fn (string $marker): string => mb_strtolower((string) preg_replace('/[.\s]/u', '', $marker));
            $own = array_map($normalize, $markers((string) $this->textLocale));

            return array_values(array_filter(
                $markers($this->locale),
                fn (string $marker): bool => $marker !== '' && in_array($normalize($marker), $own, true),
            ));
        })();
    }

    /**
     * Returns a date or time written from one of this formatter’s patterns as HTML, in a `<span>` marked with its
     * language when it needs one (see [[patternLang()]]).
     */
    public function patternHtml(string $formatted): string
    {
        $lang = $this->patternLang($formatted);

        return $lang === null ? Html::encode($formatted) : Html::tag('span', Html::encode($formatted), ['lang' => $lang]);
    }

    /**
     * Returns a date and time as HTML, written as [[asDateTime()]] writes it, marked with its language when it needs
     * one (see [[patternHtml()]]). The time zone abbreviation added after it, such as “UTC” or “CET”, isn’t written
     * in any one language, so it’s left out of the mark, and doesn’t make a numeric date need one.
     */
    public function dateTimeHtml(int|string|DateTimeInterface $value, ?string $format = null, bool $withTimeZone = false): string
    {
        $formatted = $this->asDateTime($value, $format);
        $withZone = $withTimeZone ? $this->asDateTime($value, $format, true) : $formatted;

        // A pattern with its own time zone field writes it in the formatting locale’s language, so it’s kept in
        if ($withZone === $formatted || ! str_starts_with($withZone, "$formatted ")) {
            return $this->patternHtml($withZone);
        }

        return $this->patternHtml($formatted).Html::encode(substr($withZone, strlen($formatted)));
    }

    /** A locale ID as a plain BCP 47 language tag, without keywords such as `@calendar=persian`. */
    private static function languageTag(string $locale): string
    {
        return str_replace('_', '-', explode('@', $locale, 2)[0]);
    }

    public function willBeMisrepresented(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (empty($value)) {
            $value = 0;
        }

        return (string) $this->normalizeNumericValue($value) !== $this->normalizeNumericStringValue((string) $value);
    }

    private function normalizeDecimalStringValue(string $value): string
    {
        $value = $this->normalizeNumericStringValue(str_replace('e', 'E', $value));

        if (preg_match('/^(.+)[eE]([+-]?\d+)$/', $value, $matches)) {
            [, $coefficient, $exponent] = $matches;
            $exponent = (int) $exponent;
            $fractionalDigits = strlen(explode('.', $coefficient, 2)[1] ?? '');
            $value = bcmul($coefficient, bcpow('10', (string) $exponent, max(0, -$exponent)), max(0, $fractionalDigits - $exponent));
        }

        return $value;
    }

    private function normalizeNumericStringValue(string|int|float $value): ?string
    {
        $powerPosition = strrpos((string) $value, 'E');
        if ($powerPosition !== false) {
            $valuePart = substr((string) $value, 0, $powerPosition);
            $powerPart = substr((string) $value, $powerPosition + 1);
        } else {
            $powerPart = null;
            $valuePart = $value;
        }

        $separatorPosition = strrpos((string) $valuePart, '.');

        if ($separatorPosition !== false) {
            $integerPart = substr((string) $valuePart, 0, $separatorPosition);
            $fractionalPart = substr((string) $valuePart, $separatorPosition + 1);
        } else {
            $integerPart = $valuePart;
            $fractionalPart = null;
        }

        // truncate insignificant zeros, keep minus
        $integerPart = preg_replace('/^\+?(-?)0*(\d+)$/', '$1$2', (string) $integerPart);
        // for zeros only leave one zero, keep minus
        $integerPart = preg_replace('/^\+?(-?)0*$/', '${1}0', (string) $integerPart);

        if ($fractionalPart !== null) {
            // truncate insignificant zeros
            $fractionalPart = rtrim($fractionalPart, '0');

            if (empty($fractionalPart)) {
                $fractionalPart = $powerPart !== null ? '0' : null;
            }
        }

        $normalizedValue = $integerPart;
        if ($fractionalPart !== null) {
            $normalizedValue .= '.'.$fractionalPart;
        } elseif ($normalizedValue === '-0') {
            $normalizedValue = '0';
        }

        if ($powerPart !== null) {
            $normalizedValue .= 'E'.$powerPart;
        }

        return $normalizedValue;
    }

    /**
     * @see https://github.com/craftcms/cms/issues/16953
     */
    private function getCorrectOffset(DateTimeInterface $value): ?int
    {
        $intlTimeZone = IntlTimeZone::fromDateTimeZone($value->getTimezone());
        $intlTimeZone->getOffset($value->getTimestamp(), true, $o1, $o2);
        $intlTimeZone->getOffset($value->getTimestamp(), false, $o3, $o4);

        // get PHP DateTime offset for this date
        $phpOffset = $value->getTimezone()->getOffset($value);

        // get DST offset that intl time zone would use (divided by 1000, b/c different units)
        $dstIntlOffset = ($intlTimeZone->getRawOffset() + $intlTimeZone->getDSTSavings()) / 1000;

        // get raw offset that intl time zone would use (divided by 1000, b/c different units)
        $rawIntlOffset = $intlTimeZone->getRawOffset() / 1000;

        if ($phpOffset === $dstIntlOffset || $phpOffset === $rawIntlOffset) {
            return null;
        }

        return $phpOffset;
    }

    /**
     * @return array{CarbonInterface|string, bool}
     */
    private function parseDate(int|string|DateTimeInterface $value, string $format, bool $withTimeZone): array
    {
        if ($value instanceof CarbonInterface) {
            return [$this->formatParsedDate($value, $format, $withTimeZone), true];
        }

        /** Int is always a timestamp */
        if (is_int($value)) {
            $dateTime = Date::createFromTimestamp($value);
        }

        // Try parsing a date first
        $hasTimeInfo = true;
        if (is_string($value)) {
            while (true) {
                try {
                    $dateTime = Date::createFromFormat('Y-m-d', $value, 'UTC');
                    $hasTimeInfo = false;
                    break;
                } catch (Throwable) {
                }

                try {
                    $dateTime = Date::createFromFormat('Y-m-d H:i:s', $value, 'UTC');
                    break;
                } catch (Throwable) {
                }

                break;
            }
        }

        $dateTime ??= Date::parse($value);

        if ($offset = $this->getCorrectOffset($dateTime)) {
            $dateTime = $dateTime->addHours($offset / 3600);
        }

        return [$this->formatParsedDate($dateTime, $format, $withTimeZone), $hasTimeInfo];
    }

    private function formatParsedDate(CarbonInterface $dateTime, string $format, bool $withTimeZone): CarbonInterface|string
    {
        $result = str_starts_with($format, 'php:')
            ? $this->formatPhpDate($dateTime, Str::after($format, 'php:'))
            : $dateTime;

        if (is_string($result) && $withTimeZone && $result !== '') {
            $result .= ' '.DateTimeHelper::timeZoneAbbreviation($dateTime->getTimezone(), $dateTime);
        }

        return $result;
    }

    /**
     * Formats a date with a PHP `date()` format, with month and day names and
     * AM/PM markers (`D`, `l`, `F`, `M`, `a`, `A`) in the formatting locale.
     * They use the Gregorian calendar and the date's own time zone, to match
     * the other PHP format characters.
     */
    private function formatPhpDate(CarbonInterface $dateTime, string $format): string
    {
        $format = preg_replace_callback('/\\\\.|[DlFMaA]/', function (array $match) use ($dateTime, $format): string {
            $character = $match[0];

            if (str_starts_with($character, '\\')) {
                return $character;
            }

            // A lone month or day name is shown in its standalone form
            $pattern = $format === $character
                ? FormatConverter::convertDatePhpToIcu($character)
                : match ($character) {
                    'D' => 'eee',
                    'l' => 'eeee',
                    'F' => 'MMMM',
                    'M' => 'MMM',
                    default => 'a',
                };

            $localized = (string) $this->dateFormatter(
                pattern: $pattern,
                timeZone: $dateTime->getTimezone(),
                calendar: IntlDateFormatter::GREGORIAN,
            )->format($dateTime->toDateTime());

            $localized = match ($character) {
                'a' => mb_strtolower($localized),
                'A' => mb_strtoupper($localized),
                default => $localized,
            };

            // Escape the name so format() outputs it as-is
            return (string) preg_replace('/./u', '\\\\$0', $localized);
        }, $format);

        return $dateTime->format((string) $format);
    }

    private function normalizeNumericValue(mixed $value): float|int
    {
        if (empty($value)) {
            return 0;
        }

        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException("'$value' is not a numeric value.");
        }

        return $value;
    }
}
