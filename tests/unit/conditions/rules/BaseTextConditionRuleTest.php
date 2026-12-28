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
    #[DataProvider('negatedSubstringDataProvider')]
    public function testNegatedSubstring(string $operator, string $ruleValue, ?string $value, bool $expected): void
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
        $rule->setAttributes(['operator' => $operator, 'value' => $ruleValue]);

        self::assertSame($expected, $rule->match($value));

        $valueSql = $value === null ? 'NULL' : Craft::$app->getDb()->quoteValue($value);
        $matches = (new Query())
            ->from(['t' => "(SELECT $valueSql AS [[v]])"])
            ->where(Db::parseParam('t.v', $rule->param(), caseInsensitive: true))
            ->exists();
        self::assertSame($expected, $matches);
    }

    public static function negatedSubstringDataProvider(): array
    {
        return [
            'does not contain: other text' => ['!**', 'o, b', 'bar', true],
            'does not contain: similar text without the comma' => ['!**', 'o, b', 'foo bar', true],
            'does not contain: ignores case' => ['!**', 'o, b', 'FOO, BAR', false],
            'does not contain: contains' => ['!**', 'o, b', 'foo, bar', false],
            'does not contain: empty string' => ['!**', 'o, b', '', true],
            'does not contain: null' => ['!**', 'o, b', null, false],
            'does not begin with: ends with' => ['!bw', 'a, b', 'xa, b', true],
            'does not begin with: contains' => ['!bw', 'a, b', 'xa, bx', true],
            'does not begin with: begins with' => ['!bw', 'a, b', 'a, bx', false],
            'does not begin with: ignores case' => ['!bw', 'a, b', 'A, BX', false],
            'does not begin with: equals' => ['!bw', 'a, b', 'a, b', false],
            'does not begin with: empty string' => ['!bw', 'a, b', '', true],
            'does not begin with: null' => ['!bw', 'a, b', null, false],
            'does not end with: begins with' => ['!ew', 'a, b', 'a, bx', true],
            'does not end with: contains' => ['!ew', 'a, b', 'xa, bx', true],
            'does not end with: ends with' => ['!ew', 'a, b', 'xa, b', false],
            'does not end with: ignores case' => ['!ew', 'a, b', 'XA, B', false],
            'does not end with: equals' => ['!ew', 'a, b', 'a, b', false],
            'does not end with: empty string' => ['!ew', 'a, b', '', true],
            'does not end with: null' => ['!ew', 'a, b', null, false],
        ];
    }
}
