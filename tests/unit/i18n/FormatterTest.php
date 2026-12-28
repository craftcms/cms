<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\i18n;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\test\TestCase;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Unit tests for the Formatter class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class FormatterTest extends TestCase
{
    #[DataProvider('asPercentDataProvider')]
    public function testAsPercent(string $expected, mixed $value, ?int $decimals = null): void
    {
        self::assertSame($expected, Craft::$app->getFormatter()->asPercent($value, $decimals));
    }

    /**
     * @return array[]
     */
    public static function asPercentDataProvider(): array
    {
        return [
            ['0%', null],
            ['0%', 0],
            ['10%', 0.1],
            ['10.5%', 0.105],
            ['10.50%', 0.105, 2],
        ];
    }

    /**
     * One date is in winter and one in summer, so one of them always has a
     * different abbreviation than the current date. The winter date is in UTC
     * but shown in the formatter’s time zone.
     */
    public function testWithTimeZoneAppendsTheDatesAbbreviation(): void
    {
        $formatter = Craft::$app->getFormatter();
        $formatter->locale = 'en-US';
        $formatter->timeZone = 'America/New_York';
        $timeZone = new DateTimeZone('America/New_York');
        $winter = new DateTime('2026-01-15 14:15:00', new DateTimeZone('UTC'));
        $summer = new DateTime('2026-07-15 10:15:00', $timeZone);

        self::assertSame('2026-01-15 09:15 EST', $formatter->asDatetime($winter, 'php:Y-m-d H:i', true));
        self::assertSame('2026-07-15 10:15 EDT', $formatter->asDatetime($summer, 'php:Y-m-d H:i', true));
        self::assertSame('10:15 EDT', $formatter->asTime($summer, 'php:H:i', true));
        self::assertStringEndsWith(' EST', $formatter->asDatetime($winter, 'short', true));
        self::assertStringEndsWith(' EDT', $formatter->asTime($summer, 'short', true));
        /** @phpstan-ignore-next-line */
        self::assertStringEndsWith(' EDT', $formatter->asTime(DateTimeImmutable::createFromMutable($summer), 'short', true));

        // Fixed and alias zones keep their own abbreviation
        $formatter->timeZone = 'EST';
        self::assertSame('2026-07-15 09:15 EST', $formatter->asDatetime($summer, 'php:Y-m-d H:i', true));
        $formatter->timeZone = 'Etc/UTC';
        self::assertSame('2026-07-15 14:15 UTC', $formatter->asDatetime($summer, 'php:Y-m-d H:i', true));
    }
}
