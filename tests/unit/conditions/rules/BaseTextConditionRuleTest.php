<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\conditions\BaseTextConditionRule;
use craft\db\Query;
use craft\helpers\Db;
use craft\test\TestCase;

/**
 * Unit tests for BaseTextConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class BaseTextConditionRuleTest extends TestCase
{
    #[DataProvider('notContainsDataProvider')]
    public function testNotContains(?string $value, bool $expected): void
    {
        $rule = new class() extends BaseTextConditionRule {
            public function getLabel(): string
            {
                return 'TestTextConditionRule';
            }

            public function match(mixed $value): bool
            {
                return $this->matchValue($value);
            }

            public function param(): string|array|null
            {
                return $this->paramValue();
            }
        };
        $rule->setAttributes(['operator' => '!**', 'value' => 'o, b']);

        self::assertSame($expected, $rule->match($value));

        $valueSql = $value === null ? 'NULL' : Craft::$app->getDb()->quoteValue($value);
        $matches = (new Query())
            ->from(['t' => "(SELECT $valueSql AS [[v]])"])
            ->where(Db::parseParam('t.v', $rule->param(), caseInsensitive: true))
            ->exists();
        self::assertSame($expected, $matches);
    }

    public static function notContainsDataProvider(): array
    {
        return [
            ['bar', true],
            ['foo bar', true],
            ['FOO, BAR', false],
            ['foo, bar', false],
            ['', true],
            [null, false],
        ];
    }
}
