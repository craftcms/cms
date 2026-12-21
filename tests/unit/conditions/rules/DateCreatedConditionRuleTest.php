<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */


namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\elements\conditions\DateCreatedConditionRule;
use craft\elements\Entry;
use craft\helpers\DateRange;
use craft\helpers\DateTimeHelper;
use craft\test\TestCase;
use DateInterval;
use DateTime;
use DateTimeZone;

/**
 * Unit tests for DateCreatedConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.3.0
 */
class DateCreatedConditionRuleTest extends TestCase
{
    #[DataProvider('setAttributesDataProvider')]
    public function testSetAttributes(array $config, ?array $expected = null): void
    {
        $expected ??= $config;
        $rule = Craft::$app->getConditions()->createConditionRule(array_merge([
            'condition' => Entry::createCondition(),
            'class' => DateCreatedConditionRule::class,
        ], $config));

        foreach ($expected as $attribute => $value) {
            self::assertEquals($value, $rule->$attribute);
        }
    }

    public static function setAttributesDataProvider(): array
    {
        return [
            [
                ['startDate' => DateTimeHelper::now()->sub(new DateInterval('P1D')), 'endDate' => DateTimeHelper::now()->add(new DateInterval('P1D'))],
                ['startDate' => DateTimeHelper::now()->sub(new DateInterval('P1D'))->format(DateTime::ATOM), 'endDate' => DateTimeHelper::now()->add(new DateInterval('P1D'))->format(DateTime::ATOM)],
            ],
            [
                ['rangeType' => 'before', 'periodValue' => 99, 'periodType' => 'hoursAgo'],
            ],
        ];
    }

    /**
     * @param array<int, mixed> $expected
     */
    #[DataProvider('queryParamValueDataProvider')]
    public function testQueryParamValue(array $config, array $expected): void
    {
        /** @var DateCreatedConditionRule $rule */
        $rule = Craft::$app->getConditions()->createConditionRule(array_merge([
            'condition' => Entry::createCondition(),
            'class' => DateCreatedConditionRule::class,
        ], $config));

        $entryQuery = Entry::find();
        $rule->modifyQuery($entryQuery);

        if ($rule->rangeType !== DateRange::TYPE_RANGE) {
            if (count($expected) === 1) {
                $expected = $expected[0]();
            } else {
                $startDate = $expected[0](); // StartDate
                $endDate = $expected[1](); // EndDate
                $expected = [
                    'and',
                    $startDate instanceof DateTime ? '>= ' . $startDate->format(DateTime::ATOM) : $startDate,
                    $endDate instanceof DateTime ? '< ' . $endDate->format(DateTime::ATOM) : $endDate,
                ];
            }
        }

        self::assertEquals($expected, $entryQuery->dateCreated);
    }

    public static function queryParamValueDataProvider(): array
    {
        $startDate = DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->sub(new DateInterval('P1D'));
        $endDate = DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->add(new DateInterval('P1D'));

        return [
            'start-and-end' => [
                ['rangeType' => DateRange::TYPE_RANGE, 'startDate' => $startDate, 'endDate' => $endDate],
                ['and', '>= ' . $startDate->format(DateTime::ATOM), '< ' . (clone $endDate)->modify('+1 day')->format(DateTime::ATOM)],
            ],
            'today' => [
                ['rangeType' => DateRange::TYPE_TODAY],
                [
                    fn (): DateTime => DateTimeHelper::today(),
                    fn (): DateTime => DateTimeHelper::tomorrow(),
                ],
            ],
            'thisMonth' => [
                ['rangeType' => DateRange::TYPE_THIS_MONTH],
                [
                    fn (): DateTime => DateTimeHelper::thisMonth(),
                    fn (): DateTime => DateTimeHelper::nextMonth(),
                ],
            ],
            'thisYear' => [
                ['rangeType' => DateRange::TYPE_THIS_YEAR],
                [
                    fn (): DateTime => DateTimeHelper::thisYear(),
                    fn (): DateTime => DateTimeHelper::nextYear(),
                ],
            ],
            'past7Days' => [
                ['rangeType' => DateRange::TYPE_PAST_7_DAYS],
                [
                    fn (): DateTime => DateTimeHelper::today()->modify('-7 days'),
                    fn (): DateTime => DateTimeHelper::now(),
                ],
            ],
            'past30Days' => [
                ['rangeType' => DateRange::TYPE_PAST_30_DAYS],
                [
                    fn (): DateTime => DateTimeHelper::today()->modify('-30 days'),
                    fn (): DateTime => DateTimeHelper::now(),
                ],
            ],
            'past90Days' => [
                ['rangeType' => DateRange::TYPE_PAST_90_DAYS],
                [
                    fn (): DateTime => DateTimeHelper::today()->modify('-90 days'),
                    fn (): DateTime => DateTimeHelper::now(),
                ],
            ],
            'pastYear' => [
                ['rangeType' => DateRange::TYPE_PAST_YEAR],
                [
                    fn (): DateTime => DateTimeHelper::today()->modify('-1 year'),
                    fn (): DateTime => DateTimeHelper::now(),
                ],
            ],
            'periodTypeHoursAfter' => [
                ['rangeType' => DateRange::TYPE_AFTER, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_HOURS_AGO],
                [
                    fn (): string => sprintf('>= %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 hours')->format(DATE_ATOM)),
                ],
            ],
            'periodTypeMinutesAfter' => [
                ['rangeType' => DateRange::TYPE_AFTER, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_MINUTES_AGO],
                [
                    fn (): string => sprintf('>= %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 minutes')->format(DATE_ATOM)),
                ],
            ],
            'periodTypeDaysAfter' => [
                ['rangeType' => DateRange::TYPE_AFTER, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_DAYS_AGO],
                [
                    fn (): string => sprintf('>= %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 days')->format(DATE_ATOM)),
                ],
            ],
            'periodTypeHoursBefore' => [
                ['rangeType' => DateRange::TYPE_BEFORE, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_HOURS_AGO],
                [
                    fn (): string => sprintf('< %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 hours')->format(DATE_ATOM)),
                ],
            ],
            'periodTypeMinutesBefore' => [
                ['rangeType' => DateRange::TYPE_BEFORE, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_MINUTES_AGO],
                [
                    fn (): string => sprintf('< %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 minutes')->format(DATE_ATOM)),
                ],
            ],
            'periodTypeDaysBefore' => [
                ['rangeType' => DateRange::TYPE_BEFORE, 'periodValue' => 10, 'periodType' => DateRange::PERIOD_DAYS_AGO],
                [
                    fn (): string => sprintf('< %s', DateTimeHelper::now(new DateTimeZone('America/Los_Angeles'))->modify('-10 days')->format(DATE_ATOM)),
                ],
            ],
        ];
    }

    protected function _before(): void
    {
        DateTimeHelper::pause();
    }

    protected function _after(): void
    {
        DateTimeHelper::resume();
    }
}
