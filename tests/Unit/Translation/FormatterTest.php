<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Translation\Formatter;
use CraftCms\Cms\Translation\Locale;
use Illuminate\Support\Facades\Date;
use Locale as IntlLocale;

beforeEach(function () {
    $this->formatter = app(Formatter::class);
});

afterEach(function () {
    Date::setTestNow();
});

test('asInteger', function (mixed $value, string $output, ?string $locale = null) {
    $this->formatter->locale = $locale;

    expect($this->formatter->asInteger($value))->toBe($output);
})->with([
    [null, ''],
    ['1', '1'],
    [1, '1'],
    ['1.0', '1'],
    [1.0, '1'],
    [1.4, '1'],
    [1.5, '1'],
    [1.6, '1'],
    [1000, '1,000'],
    [1000, '1.000', 'nl'],
]);

test('asDecimal', function (mixed $input, string $output, ?int $decimals = 2, string $locale = 'en-US') {
    $this->formatter->locale = $locale;

    expect($this->formatter->asDecimal($input, $decimals))->toBe($output);
})->with([
    ['', '0.00'],
    ['1', '1.00'],
    ['1.0', '1.00'],
    ['87654321098765436', '87,654,321,098,765,436.00'],
    ['95836208451783051.864', '95,836,208,451,783,051.86'],
    ['95836208451783051.864', '95,836,208,451,783,052', 0],
    ['99999999999999999.995', '100,000,000,000,000,000.00'],
    ['-99999999999999999.995', '-100,000,000,000,000,000.00'],
    ['+00087654321098765436.125', '87,654,321,098,765,436.13'],
    ['-87654321098765436.125', '-87,654,321,098,765,436.13'],
    ['-0.00000000000000000001', '-0.00'],
    ['-0.00', '0.00'],
    ['87654321098765436.5', '87,654,321,098,765,437', 0],
    ['87654321098765436.5', '87,654,321,098,765,436', -1],
    ['87654321098765436.1', '87,654,321,098,765,436.1000', 4],
    ['87654321098765436', '87,654,321,098,765,436.00', null],
    ['8.7654321098765436E16', '87,654,321,098,765,436.00'],
    ['8.7654321098765436e16', '87,654,321,098,765,436.00'],
    ['1.234e20', '123,400,000,000,000,000,000.00'],
    ['1E-20', '0.00000000000000000001', 20],
    ['99999999999999999.995', '100.000.000.000.000.000,00', 2, 'nl'],
    [1, '1.00'],
    [0.1, '0.10'],
    [0.1, '0.100', 3],
    [1000, '1,000.00', 2],
    ['1', '1,00', 2, 'nl'],
    [1000, '1.000,00', 2, 'nl'],
]);

test('asCurrency', function (mixed $input, string $output, ?string $currency = null, ?string $locale = null, bool $stripZeros = false) {
    $this->formatter->locale = $locale;

    expect($this->formatter->asCurrency($input, $currency, stripZeros: $stripZeros))->toBe($output);
})->with([
    ['', '$0.00', 'USD'],
    ['10', '$10.00', 'USD'],
    [299, '$299.00'],
    [299, '€ 299,00', null, 'nl-BE'],
    ['10', '€10.00', 'EUR'],
    ['10', '€ 10,00', 'EUR', 'nl'],
    ['10', '€ 10', 'EUR', 'nl', true],
    [1e25, '$10,000,000,000,000,000,000,000,000', 'USD', null, true],
]);

test('asTime', function (int|string|DateTime $input, string $output, ?string $format = null, ?string $locale = null) {
    $this->formatter->locale = $locale;
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->asTime($input, $format))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, '12:00:00 AM'],
        [$dateTime, '12:00 AM', 'short'],
        [$dateTime, '12:00:00 AM', 'medium'],
        [$dateTime, '12:00:00 AM UTC', 'long'],
        [$dateTime, '12:00:00 AM Coordinated Universal Time', 'full'],
        [$dateTime, '00:00', 'HH:mm'],
        [$dateTime, '00:00:00', null, 'nl'],
        [$dateTime, '00:00', 'short', 'nl'],
        [$dateTime, '00:00:00', 'medium', 'nl'],
        [$dateTime, '00:00:00 UTC', 'long', 'nl'],
        [$dateTime, '00:00:00 gecoördineerde wereldtijd', 'full', 'nl'],
        [$dateTime, '00:00', 'HH:mm', 'nl'],
        [$dateTime, '12:00:00', 'php:h:i:s'],
        [$dateTime, '00:00:00', 'php:H:i:s'],
    ];
});

test('asTime with Locale', function (int|string|DateTime $input, string $output, ?string $locale = null) {
    $formatter = new Locale($locale ?? I18N::getLocale()->id)->getFormatter();

    expect($formatter->asTime($input))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, '4:00:00 PM'],
        [$dateTime, '16:00:00', 'nl'],
    ];
});

test('asDate', function (int|string|DateTime $input, string $output, ?string $format = null, ?string $locale = null) {
    $this->formatter->locale = $locale;
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->asDate($input, $format))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, 'Jan 1, 2021'],
        [$dateTime, '1/1/21', 'short'],
        [$dateTime, 'Jan 1, 2021', 'medium'],
        [$dateTime, 'January 1, 2021', 'long'],
        [$dateTime, 'Friday, January 1, 2021', 'full'],
        [$dateTime, '00:00', 'HH:mm'],
        [$dateTime, '1 jan 2021', null, 'nl'],
        [$dateTime, '01-01-2021', 'short', 'nl'],
        [$dateTime, '1 jan 2021', 'medium', 'nl'],
        [$dateTime, '1 januari 2021', 'long', 'nl'],
        [$dateTime, 'vrijdag 1 januari 2021', 'full', 'nl'],
        [$dateTime, '00:00', 'HH:mm', 'nl'],
        [$dateTime, '12:00:00', 'php:h:i:s'],
        [$dateTime, '00:00:00', 'php:H:i:s'],

        // https://github.com/craftcms/cms/issues/20234
        [$dateTime, 'sij 2021', 'php:M Y', 'hr-HR'],
        [$dateTime, 'siječanj', 'php:F', 'hr-HR'],
        [$dateTime, 'petak, 1. siječnja 2021. M', 'php:l, j. F Y. \M', 'hr-HR'],

        // https://github.com/craftcms/cms/issues/16953
        [new DateTime('1881-01-07 00:00:00', new DateTimeZone('Europe/Amsterdam')), '1/7/81', 'short'],
        [new DateTime('1881-01-07 00:00:00', new DateTimeZone('Europe/Amsterdam')), '07-01-1881', 'short', 'nl'],
    ];
});

test('asDate with Locale', function (int|string|DateTime $input, string $output, ?string $locale = null) {
    $formatter = new Locale($locale ?? I18N::getLocale()->id)->getFormatter();

    expect($formatter->asDate($input))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, 'Dec 31, 2020'],
        [$dateTime, '31 dec 2020', 'nl'],
    ];
});

test('asDateTime', function (int|string|DateTime $input, string $output, ?string $format = null, ?string $locale = null) {
    $this->formatter->locale = $locale;
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->asDateTime($input, $format))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, 'Jan 1, 2021, 12:00:00 AM'],
        [$dateTime, '1/1/21, 12:00 AM', 'short'],
        [$dateTime, 'Jan 1, 2021, 12:00:00 AM', 'medium'],
        [$dateTime, 'January 1, 2021 at 12:00:00 AM UTC', 'long'],
        [$dateTime, 'Friday, January 1, 2021 at 12:00:00 AM Coordinated Universal Time', 'full'],
        [$dateTime, '00:00', 'HH:mm'],
        [$dateTime, '1 jan 2021, 00:00:00', null, 'nl'],
        [$dateTime, '01-01-2021, 00:00', 'short', 'nl'],
        [$dateTime, '1 jan 2021, 00:00:00', 'medium', 'nl'],
        [$dateTime, '1 januari 2021 om 00:00:00 UTC', 'long', 'nl'],
        [$dateTime, 'vrijdag 1 januari 2021 om 00:00:00 gecoördineerde wereldtijd', 'full', 'nl'],
        [$dateTime, '00:00', 'HH:mm', 'nl'],
        [$dateTime, '12:00:00', 'php:h:i:s'],
        [$dateTime, '00:00:00', 'php:H:i:s'],
    ];
});

test('asDateTime with Locale', function (int|string|DateTime $input, string $output, ?string $locale = null) {
    $formatter = new Locale($locale ?? I18N::getLocale()->id)->getFormatter();

    expect($formatter->asDateTime($input))->toBe($output);
})->with(function () {
    $dateTime = new DateTime('2021-01-01 00:00:00', new DateTimeZone('UTC'));

    return [
        [$dateTime, 'Dec 31, 2020, 4:00:00 PM'],
        [$dateTime, '31 dec 2020, 16:00:00', 'nl'],
    ];
});

test('asDuration', function () {
    $interval_0_seconds = new DateInterval('PT0S');
    $interval_1_second = new DateInterval('PT1S');
    $interval_244_seconds = new DateInterval('PT244S');
    $interval_1_minute = new DateInterval('PT1M');
    $interval_33_minutes = new DateInterval('PT33M');
    $interval_1_hour = new DateInterval('PT1H');
    $interval_6_hours = new DateInterval('PT6H');
    $interval_1_day = new DateInterval('P1D');
    $interval_89_days = new DateInterval('P89D');
    $interval_1_month = new DateInterval('P1M');
    $interval_5_months = new DateInterval('P5M');
    $interval_1_year = new DateInterval('P1Y');
    $interval_12_years = new DateInterval('P12Y');

    // Pass a DateInterval
    $this->assertSame('0 seconds', $this->formatter->asDuration($interval_0_seconds));
    $this->assertSame('1 second', $this->formatter->asDuration($interval_1_second));
    $this->assertSame('244 seconds', $this->formatter->asDuration($interval_244_seconds));
    $this->assertSame('1 minute', $this->formatter->asDuration($interval_1_minute));
    $this->assertSame('33 minutes', $this->formatter->asDuration($interval_33_minutes));
    $this->assertSame('1 hour', $this->formatter->asDuration($interval_1_hour));
    $this->assertSame('6 hours', $this->formatter->asDuration($interval_6_hours));
    $this->assertSame('1 day', $this->formatter->asDuration($interval_1_day));
    $this->assertSame('89 days', $this->formatter->asDuration($interval_89_days));
    $this->assertSame('1 month', $this->formatter->asDuration($interval_1_month));
    $this->assertSame('5 months', $this->formatter->asDuration($interval_5_months));
    $this->assertSame('1 year', $this->formatter->asDuration($interval_1_year));
    $this->assertSame('12 years', $this->formatter->asDuration($interval_12_years));

    // Pass a numeric value
    $this->assertSame('0 seconds', $this->formatter->asDuration(0));
    $this->assertSame('1 second', $this->formatter->asDuration(1));
    $this->assertSame('4 minutes, 4 seconds', $this->formatter->asDuration(244));
    $this->assertSame('1 minute', $this->formatter->asDuration(60));
    $this->assertSame('33 minutes', $this->formatter->asDuration(1980));
    $this->assertSame('1 hour', $this->formatter->asDuration(3600));
    $this->assertSame('6 hours', $this->formatter->asDuration(21600));
    $this->assertSame('1 day', $this->formatter->asDuration(86400));

    // Pass a DateInterval string
    $this->assertSame('1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('2007-03-01T13:00:00Z/2008-05-11T15:30:00Z'));
    $this->assertSame('1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('2007-03-01T13:00:00Z/P1Y2M10DT2H30M'));
    $this->assertSame('1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('P1Y2M10DT2H30M/2008-05-11T15:30:00Z'));
    $this->assertSame('1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('P1Y2M10DT2H30M'));
    $this->assertSame('-1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('P-1Y2M10DT2H30M'));
    $this->assertSame('94 months', $this->formatter->asDuration('P94M'));
    $this->assertSame('-94 months', $this->formatter->asDuration('P-94M'));

    // Invert all the DateIntervals
    $interval_0_seconds->invert = true;
    $interval_1_second->invert = true;
    $interval_244_seconds->invert = true;
    $interval_1_minute->invert = true;
    $interval_33_minutes->invert = true;
    $interval_1_hour->invert = true;
    $interval_6_hours->invert = true;
    $interval_1_day->invert = true;
    $interval_89_days->invert = true;
    $interval_1_month->invert = true;
    $interval_5_months->invert = true;
    $interval_1_year->invert = true;
    $interval_12_years->invert = true;

    // Pass a inverted DateInterval
    $this->assertSame('0 seconds', $this->formatter->asDuration($interval_0_seconds));
    $this->assertSame('-1 second', $this->formatter->asDuration($interval_1_second));
    $this->assertSame('-244 seconds', $this->formatter->asDuration($interval_244_seconds));
    $this->assertSame('-1 minute', $this->formatter->asDuration($interval_1_minute));
    $this->assertSame('-33 minutes', $this->formatter->asDuration($interval_33_minutes));
    $this->assertSame('-1 hour', $this->formatter->asDuration($interval_1_hour));
    $this->assertSame('-6 hours', $this->formatter->asDuration($interval_6_hours));
    $this->assertSame('-1 day', $this->formatter->asDuration($interval_1_day));
    $this->assertSame('-89 days', $this->formatter->asDuration($interval_89_days));
    $this->assertSame('-1 month', $this->formatter->asDuration($interval_1_month));
    $this->assertSame('-5 months', $this->formatter->asDuration($interval_5_months));
    $this->assertSame('-1 year', $this->formatter->asDuration($interval_1_year));
    $this->assertSame('-12 years', $this->formatter->asDuration($interval_12_years));

    // other options
    $this->assertSame('minus 244 seconds', $this->formatter->asDuration($interval_244_seconds, ' and ', 'minus '));
    $this->assertSame('minus 4 minutes and 4 seconds', $this->formatter->asDuration(-244, ' and ', 'minus '));
    $this->assertSame('1 second', $this->formatter->asDuration(1.5));

    // Pass a inverted DateInterval string
    $this->assertSame('-1 year, 2 months, 10 days, 2 hours, 30 minutes', $this->formatter->asDuration('2008-05-11T15:30:00Z/2007-03-01T13:00:00Z'));

    // null display
    $this->assertSame('', $this->formatter->asDuration(null));
});

test('asRelativeTime', function (mixed $input, string $output, mixed $referenceTime = null, ?string $locale = null) {
    $this->formatter->locale = $locale;
    $this->formatter->timeZone = 'UTC';

    Date::setTestNow(new DateTimeImmutable('2021-01-01 12:00:00', new DateTimeZone('UTC')));

    expect($this->formatter->asRelativeTime($input, $referenceTime))->toBe($output);
})->with(function () {
    $referenceTime = new DateTimeImmutable('2021-01-01 12:00:00', new DateTimeZone('UTC'));
    $futureInterval = new DateInterval('PT2H');
    $futureInterval->invert = true;

    return [
        'null display' => [null, ''],
        'past date' => [new DateTimeImmutable('2021-01-01 10:00:00', new DateTimeZone('UTC')), '2 hours ago', $referenceTime],
        'future date' => [new DateTimeImmutable('2021-01-01 14:00:00', new DateTimeZone('UTC')), '2 hours from now', $referenceTime],
        'same date' => [new DateTimeImmutable('2021-01-01 12:00:00', new DateTimeZone('UTC')), '0 seconds ago', $referenceTime],
        'past date interval' => [new DateInterval('PT2H'), '2 hours ago'],
        'future date interval' => [$futureInterval, '2 hours from now'],
        'default reference time' => [new DateTimeImmutable('2021-01-01 11:58:00', new DateTimeZone('UTC')), '2 minutes ago'],
        'integer date value' => [3600, '1578 years from now', $referenceTime],
        'localized output' => [new DateTimeImmutable('2021-01-01 10:00:00', new DateTimeZone('UTC')), '2 uur geleden', $referenceTime, 'nl-BE'],
    ];
});

test('asRelativeTime rejects invalid date time values', function () {
    $this->formatter->timeZone = 'UTC';

    expect(fn () => $this->formatter->asRelativeTime(0))
        ->toThrow(InvalidArgumentException::class, "'0' is not a valid date time value.");
});

test('asTimestamp', function (mixed $input, string $output, ?string $locale = null) {
    $this->formatter->locale = $locale;
    Cms::config()->timezone('UTC');

    expect($this->formatter->asTimestamp($input))->toBe($output);
})->with(function () {
    $dateTime = new DateTime(timezone: new DateTimeZone('UTC'));
    $dateTime->setTime(12, 0);

    return [
        [(clone $dateTime)->format('Y-m-d'), 'Today'],
        [(clone $dateTime)->setTime(17, 0)->format('Y-m-d H:i:s'), '5:00:00 PM'],
        [(clone $dateTime)->sub(DateInterval::createFromDateString('24 hours'))->format('Y-m-d'), 'Yesterday'],
        [(clone $dateTime)->sub(DateInterval::createFromDateString('24 hours'))->format('Y-m-d H:i:s'), 'Yesterday'],
        [(clone $dateTime)->format('Y-m-d'), 'Vandaag', 'nl'],
        [(clone $dateTime)->format('Y-m-d 00:00:00'), '00:00:00', 'nl'],
        [(clone $dateTime)->sub(new DateInterval('P1D'))->format('Y-m-d'), 'Gisteren', 'nl'],
        [(clone $dateTime)->sub(new DateInterval('P1D'))->format('Y-m-d 00:00:00'), 'Gisteren', 'nl'],
        [new DateTime('2021-01-01 00:00:00'), 'Jan 1, 2021'],
        [(clone $dateTime)->add(new DateInterval('P3D'))->format('Y-m-d'), (clone $dateTime)->add(new DateInterval('P3D'))->format('l')],
        [(clone $dateTime)->add(new DateInterval('P7D'))->format('Y-m-d'), (clone $dateTime)->add(new DateInterval('P7D'))->format('M j, Y')],
        [new DateTime('2099-05-07 12:00:00', new DateTimeZone('UTC')), 'May 7, 2099'],
    ];
});

test('asSize', function (string|int|float|null $input, string $output, int $sizeFormatBase = 1024, ?int $decimals = null) {
    $this->formatter->sizeFormatBase = $sizeFormatBase;

    expect($this->formatter->asSize($input, $decimals))->toBe($output);
})->with([
    [null, ''],
    [0, '0 bytes'],
    [1, '1 byte'],
    [10, '10 bytes'],
    [100, '100 bytes'],
    [1000, '1,000 bytes'],
    [10000, '9.766 kibibytes'],
    [100000, '97.656 kibibytes'],
    [1000000, '976.562 kibibytes'],
    [10000000, '9.537 mebibytes'],
    [100000000, '95.367 mebibytes'],
    [1000000000, '953.674 mebibytes'],
    [10000000000, '9.313 gibibytes'],
    [100000000000, '93.132 gibibytes'],
    [1000000000000, '931.323 gibibytes'],

    [0, '0 bytes', 1000],
    [1, '1 byte', 1000],
    [10, '10 bytes', 1000],
    [100, '100 bytes', 1000],
    [1000, '1 kilobyte', 1000],
    [10000, '10 kilobytes', 1000],
    [100000, '100 kilobytes', 1000],
    [1000000, '1 megabyte', 1000],
    [10000000, '10 megabytes', 1000],
    [100000000, '100 megabytes', 1000],
    [1000000000, '1 gigabyte', 1000],
    [10000000000, '10 gigabytes', 1000],
    [100000000000, '100 gigabytes', 1000],
    [1000000000000, '1 terabyte', 1000],

    [0, '0 bytes', 1000, 2],
    [1, '1 byte', 1000, 2],
    [10, '10 bytes', 1000, 2],
    [100, '100 bytes', 1000, 2],
    [1000, '1.00 kilobyte', 1000, 2],
    [10000, '10.00 kilobytes', 1000, 2],
    [100000, '100.00 kilobytes', 1000, 2],
    [1000000, '1.00 megabyte', 1000, 2],
    [10000000, '10.00 megabytes', 1000, 2],
    [100000000, '100.00 megabytes', 1000, 2],
    [1000000000, '1.00 gigabyte', 1000, 2],
    [10000000000, '10.00 gigabytes', 1000, 2],
    [100000000000, '100.00 gigabytes', 1000, 2],
    [1000000000000, '1.00 terabyte', 1000, 2],
]);

test('asShortSize', function (string|int|float|null $input, string $output, int $sizeFormatBase = 1024, ?int $decimals = null) {
    $this->formatter->sizeFormatBase = $sizeFormatBase;

    expect($this->formatter->asShortSize($input, $decimals))->toBe($output);
})->with([
    [null, ''],
    [0, '0 B'],
    [1, '1 B'],
    [10, '10 B'],
    [100, '100 B'],
    [1000, '1,000 B'],
    [10000, '9.766 KIB'],
    [100000, '97.656 KIB'],
    [1000000, '976.562 KIB'],
    [10000000, '9.537 MIB'],
    [100000000, '95.367 MIB'],
    [1000000000, '953.674 MIB'],
    [10000000000, '9.313 GIB'],
    [100000000000, '93.132 GIB'],
    [1000000000000, '931.323 GIB'],

    [0, '0 B', 1000],
    [1, '1 B', 1000],
    [10, '10 B', 1000],
    [100, '100 B', 1000],
    [1000, '1 KB', 1000],
    [10000, '10 KB', 1000],
    [100000, '100 KB', 1000],
    [1000000, '1 MB', 1000],
    [10000000, '10 MB', 1000],
    [100000000, '100 MB', 1000],
    [1000000000, '1 GB', 1000],
    [10000000000, '10 GB', 1000],
    [100000000000, '100 GB', 1000],
    [1000000000000, '1 TB', 1000],

    [0, '0 B', 1000, 2],
    [1, '1 B', 1000, 2],
    [10, '10 B', 1000, 2],
    [100, '100 B', 1000, 2],
    [1000, '1.00 KB', 1000, 2],
    [10000, '10.00 KB', 1000, 2],
    [100000, '100.00 KB', 1000, 2],
    [1000000, '1.00 MB', 1000, 2],
    [10000000, '10.00 MB', 1000, 2],
    [100000000, '100.00 MB', 1000, 2],
    [1000000000, '1.00 GB', 1000, 2],
    [10000000000, '10.00 GB', 1000, 2],
    [100000000000, '100.00 GB', 1000, 2],
    [1000000000000, '1.00 TB', 1000, 2],
]);

test('asPercent', function (mixed $input, string $output, ?string $locale = null, ?int $decimals = null) {
    $this->formatter->locale = $locale;

    expect($this->formatter->asPercent($input, $decimals))->toBe($output);
})->with([
    [null, '0%'],
    ['', '0%'],
    ['0', '0%'],
    [0, '0%'],
    [1, '100%'],
    ['0.81', '81%'],
    ['87654321098765436', '8,765,432,109,876,543,600%'],
    ['95836208451783051.864', '9,583,620,845,178,305,186%'],
    ['95836208451783051.328', '9,583,620,845,178,305,133%'],
    ['95836208451783051.99995', '9,583,620,845,178,305,200.00%', null, 2],
    ['-95836208451783051.99995', '-9,583,620,845,178,305,200.00%', null, 2],
    ['+00087654321098765436.125', '8,765,432,109,876,543,612.50%', null, 2],
    ['1.234e20', '12,340,000,000,000,000,000,000%'],
    ['1E-20', '0.000000000000000001%', null, 18],
    ['-1E-20', '-0.00%', null, 2],
    ['95836208451783051.328', '9.583.620.845.178.305.132,80%', 'nl', 2],
]);

test('willBeMisrepresented', function (mixed $input, bool $output, ?string $locale = null) {
    $this->formatter->locale = $locale;

    expect($this->formatter->willBeMisrepresented($input))->toBe($output);
})->with([
    [null, false],
    ['', false],
    [1, false],
    ['9.00', false],
    ['87654321098765436', true],
]);

test('date formatting follows locale timezone and pattern changes on the same formatter', function () {
    $date = Date::parse('2026-01-15 14:15:16', 'UTC');
    $this->formatter->locale = 'en-US';
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->asDateTime($date, 'yyyy-MM-dd HH:mm'))->toBe('2026-01-15 14:15');

    $this->formatter->timeZone = 'America/New_York';

    expect($this->formatter->asDateTime($date, 'yyyy-MM-dd HH:mm'))->toBe('2026-01-15 09:15');

    $this->formatter->locale = 'nl';

    expect($this->formatter->asDate($date, 'MMMM'))->toBe('januari');

    $this->formatter->locale = 'en-US';
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->asDateTime($date, 'yyyy-MM-dd HH:mm'))->toBe('2026-01-15 14:15')
        ->and($this->formatter->asDate($date, 'MMMM'))->toBe('January');
});

test('date formatting keeps date and time styles separate across repeated values', function () {
    $this->formatter->locale = 'en-US';
    $this->formatter->timeZone = 'UTC';

    foreach (['2026-01-15 14:15:16', '2026-02-16 14:15:16'] as $value) {
        $date = Date::parse($value, 'UTC');
        $expectedDate = $date->format('M j, Y');

        expect($this->formatter->asDate($date))->toBe($expectedDate)
            ->and($this->formatter->asTime($date))->toBe('2:15:16 PM')
            ->and($this->formatter->asDateTime($date))->toBe("{$expectedDate}, 2:15:16 PM");
    }
});

test('date formatting follows the ICU default locale when its locale is empty', function () {
    $previousLocale = IntlLocale::getDefault();
    $this->formatter->locale = '';
    $this->formatter->timeZone = 'UTC';
    $date = Date::parse('2026-01-15 14:15:16', 'UTC');

    try {
        IntlLocale::setDefault('en_US');

        expect($this->formatter->asDate($date, 'MMMM'))->toBe('January');

        IntlLocale::setDefault('nl_NL');

        expect($this->formatter->asDate($date, 'MMMM'))->toBe('januari');
    } finally {
        IntlLocale::setDefault($previousLocale);
    }
});

test('date and time formatting appends the display time zone’s abbreviation on request', function () {
    $this->formatter->locale = 'en-US';
    $this->formatter->timeZone = 'America/New_York';
    $winter = Date::parse('2026-01-15 14:15:16', 'UTC');
    $summer = Date::parse('2026-07-15 14:15:16', 'UTC');

    expect($this->formatter->asDateTime($winter, 'short', withTimeZone: true))
        ->toBe($this->formatter->asDateTime($winter, 'short').' EST')
        ->and($this->formatter->asDateTime($summer, 'short', withTimeZone: true))
        ->toBe($this->formatter->asDateTime($summer, 'short').' EDT')
        ->and($this->formatter->asTime($winter, 'short', withTimeZone: true))
        ->toBe($this->formatter->asTime($winter, 'short').' EST')
        ->and($this->formatter->asDateTime($winter, 'short'))->toStartWith('1/15/26, 9:15');
});

test('PHP date formats append the formatted date’s own time zone abbreviation', function () {
    $this->formatter->locale = 'en-US';
    $winter = Date::parse('2026-01-15 09:15:00', 'America/New_York');
    $summer = Date::parse('2026-07-15 10:15:00', 'America/New_York');

    expect($this->formatter->asDateTime($winter, 'php:Y-m-d H:i', withTimeZone: true))->toBe('2026-01-15 09:15 EST')
        ->and($this->formatter->asDateTime($summer, 'php:Y-m-d H:i', withTimeZone: true))->toBe('2026-07-15 10:15 EDT')
        ->and($this->formatter->asTime($summer, 'php:H:i', withTimeZone: true))->toBe('10:15 EDT');
});

test('fixed and alias display time zones keep their own abbreviation', function () {
    $this->formatter->locale = 'en-US';
    $summer = Date::parse('2026-07-15 14:15:00', 'UTC');

    $this->formatter->timeZone = 'EST';
    expect($this->formatter->asDateTime($summer, 'yyyy-MM-dd HH:mm', withTimeZone: true))->toBe('2026-07-15 09:15 EST');

    $this->formatter->timeZone = 'Etc/UTC';
    expect($this->formatter->asDateTime($summer, 'yyyy-MM-dd HH:mm', withTimeZone: true))->toBe('2026-07-15 14:15 UTC');
});

test('date and time formatting doesn’t repeat a time zone the format already shows', function () {
    $this->formatter->locale = 'en-US';
    $this->formatter->timeZone = 'America/New_York';
    $date = Date::parse('2026-01-15 14:15:16', 'UTC');

    expect($this->formatter->asDateTime($date, 'long', withTimeZone: true))
        ->toBe($this->formatter->asDateTime($date, 'long'))
        ->and($this->formatter->asDateTime($date, "yyyy-MM-dd HH:mm 'zz'", withTimeZone: true))
        ->toBe('2026-01-15 09:15 zz EST');
});

test('dates are formatted in the formatting locale’s own calendar', function (string $locale, string $year) {
    $this->formatter->locale = $locale;
    $this->formatter->timeZone = 'UTC';
    $date = Date::parse('2026-10-25 12:00:00', 'UTC');

    expect($this->formatter->asDate($date, 'yyyy'))->toBe($year)
        ->and($this->formatter->asDateTime($date, 'yyyy'))->toBe($year);
})->with([
    'Gregorian' => ['en-US', '2026'],
    'Persian' => ['fa-IR@numbers=latn', '1405'],
    'Buddhist' => ['th-TH', '2569'],
    'explicit calendar' => ['en-US@calendar=persian', '1405'],
]);

test('words are in the text locale while dates follow the formatting locale', function () {
    $this->formatter->locale = 'ro-MD';
    $this->formatter->textLocale = 'en';
    $this->formatter->timeZone = 'UTC';
    Cms::config()->timezone('UTC');
    Date::setTestNow(Date::parse('2026-11-12 12:00:00', 'UTC'));

    expect($this->formatter->asRelativeTime(Date::parse('2026-11-12 10:00:00', 'UTC')))->toBe('2 hours ago')
        ->and($this->formatter->asTimestamp('2026-11-11'))->toBe('Yesterday')
        ->and($this->formatter->asTimestamp('2026-11-09', withPreposition: true))->toBe('on Monday')
        ->and($this->formatter->asTimestamp('2026-11-04'))->toBe('4 nov. 2026')
        ->and($this->formatter->asDuration('P1DT2H'))->toBe('1 day, 2 hours')
        ->and($this->formatter->asSize(1))->toBe('1 byte');
});

test('dates written with words in another language get that language to be marked with', function (string $locale, ?string $textLocale, string $format, ?string $lang) {
    $this->formatter->locale = $locale;
    $this->formatter->textLocale = $textLocale;
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->patternLang($this->formatter->asDate('2026-11-04', $format)))->toBe($lang);
})->with([
    'month name' => ['ro-MD', 'en', 'long', 'ro-MD'],
    'numeric' => ['ro-MD', 'en', 'short', null],
    'same language, another region' => ['en-GB', 'en-US', 'long', null],
    'no text locale' => ['ro-MD', null, 'long', null],
    'locale keywords' => ['fa-IR@numbers=latn', 'en', 'long', 'fa-IR'],
]);

test('an AM or PM marker written the same in the interface language doesn’t make a time need one', function (string $locale, string $textLocale, string $format, ?string $lang) {
    $this->formatter->locale = $locale;
    $this->formatter->textLocale = $textLocale;
    $this->formatter->timeZone = 'UTC';

    expect($this->formatter->patternLang($this->formatter->asDatetime('2026-11-04 19:03:00', $format)))->toBe($lang);
})->with([
    'Spanish “p.m.” for English' => ['es-MX', 'en', 'short', null],
    'English “PM” for Spanish' => ['en-US', 'es', 'short', null],
    'Greek “μ.μ.”' => ['el-GR', 'en', 'short', 'el-GR'],
    'with a month name' => ['es-MX', 'en', 'medium', 'es-MX'],
]);

test('an AM or PM marker’s letters inside a word still make text need one', function () {
    $this->formatter->locale = 'en-AU';
    $this->formatter->textLocale = 'es';

    expect($this->formatter->patternLang('pmpm 7:03 pm'))->toBe('en-AU');
});

test('dateTimeHtml leaves the time zone abbreviation out of the mark, so a numeric date needs none', function (string $timeZone, string $format, string $html) {
    $this->formatter->locale = 'de-DE';
    $this->formatter->textLocale = 'en';
    $this->formatter->timeZone = $timeZone;

    expect($this->formatter->dateTimeHtml('2026-11-04 14:05:00', $format, true))->toBe($html);
})->with([
    'UTC' => ['UTC', 'short', '04.11.26, 14:05 UTC'],
    'another zone’s abbreviation' => ['Europe/Berlin', 'short', '04.11.26, 15:05 CET'],
    'a pattern with a month name and its own time zone' => ['UTC', 'long', '<span lang="de-DE">4. November 2026 um 14:05:00 UTC</span>'],
]);

test('timestamps written from a pattern get its language, while those written in words get none', function (string $value, ?string $lang) {
    $this->formatter->locale = 'ro-MD';
    $this->formatter->textLocale = 'en';
    $this->formatter->timeZone = 'UTC';
    Cms::config()->timezone('UTC');
    Date::setTestNow(Date::parse('2026-11-12 12:00:00', 'UTC'));

    expect($this->formatter->timestampLang($value))->toBe($lang);
})->with([
    'today' => ['2026-11-12', null],
    'numeric time' => ['2026-11-12 10:00:00', null],
    'yesterday' => ['2026-11-11', null],
    'weekday' => ['2026-11-09', null],
    'month name' => ['2026-11-04', 'ro-MD'],
]);

test('patternHtml encodes a date, marking it with its language only when it needs one', function () {
    $this->formatter->locale = 'ro-MD';
    $this->formatter->textLocale = 'en';

    expect($this->formatter->patternHtml('4 nov. 2026'))->toBe('<span lang="ro-MD">4 nov. 2026</span>')
        ->and($this->formatter->patternHtml('04.11.2026 <>'))->toBe('04.11.2026 &lt;&gt;');
});

test('timestampHtml marks only the part written from a pattern, keeping its words in the interface language', function (string $value, string $html) {
    $this->formatter->locale = 'el-GR';
    $this->formatter->textLocale = 'en';
    $this->formatter->timeZone = 'UTC';
    Cms::config()->timezone('UTC');
    Date::setTestNow(Date::parse('2026-11-12 18:00:00', 'UTC'));

    expect($this->formatter->timestampHtml($value, 'short', true))->toBe($html)
        ->and(strip_tags($html))->toBe($this->formatter->asTimestamp($value, 'short', true));
})->with([
    'today' => ['2026-11-12 14:05:00', "at <span lang=\"el-GR\">2:05\u{202F}μ.μ.</span>"],
    'yesterday' => ['2026-11-11', 'yesterday'],
    'numeric date' => ['2026-11-01', 'on 1/11/26'],
]);
