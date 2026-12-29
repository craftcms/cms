<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use craft\elements\conditions\entries\EntryCondition;
use craft\elements\Entry;
use craft\fields\conditions\GeneratedFieldConditionRule;
use craft\models\FieldLayout;
use craft\test\TestCase;

/**
 * Unit tests for GeneratedFieldConditionRule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class GeneratedFieldConditionRuleTest extends TestCase
{
    /**
     * Generated values are stored as JSON, so numbers and booleans must match
     * the same text that element queries compare.
     */
    #[DataProvider('matchElementDataProvider')]
    public function testMatchElement(mixed $generatedValue, string $operator, string $ruleValue, bool $expected): void
    {
        $fieldLayout = new FieldLayout();
        $fieldLayout->setGeneratedFields([
            ['uid' => 'f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31', 'name' => 'Generated', 'handle' => 'generated'],
        ]);
        $condition = new EntryCondition();
        $condition->setFieldLayouts([$fieldLayout]);

        $rule = new GeneratedFieldConditionRule([
            'fieldUid' => 'f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31',
            'operator' => $operator,
            'value' => $ruleValue,
        ]);
        $rule->setCondition($condition);

        $entry = new Entry();
        $entry->setGeneratedFieldValues(['generated' => $generatedValue]);

        self::assertSame($expected, $rule->matchElement($entry));
    }

    public static function matchElementDataProvider(): array
    {
        return [
            'contains: integer' => [2024, '**', '02', true],
            'contains: integer without the value' => [2024, '**', '9', false],
            'begins with: float' => [1.5, 'bw', '1.', true],
            'ends with: integer' => [2024, 'ew', '24', true],
            'equals: true' => [true, '=', 'true', true],
            'equals: true is not false' => [true, '=', 'false', false],
            'does not equal: false' => [false, '!=', 'false', false],
            'contains: string' => ['Hello', '**', 'ell', true],
            'equals: ignores case' => ['Hello', '=', 'hello', true],
            'does not equal: null' => [null, '!=', 'hello', false],
        ];
    }
}
