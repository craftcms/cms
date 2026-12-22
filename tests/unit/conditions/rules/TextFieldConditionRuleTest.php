<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\conditions\rules;

use Codeception\Attribute\DataProvider;
use craft\fields\conditions\LinkFieldConditionRule;
use craft\fields\conditions\TextFieldConditionRule;
use craft\fields\data\LinkData;
use craft\fields\Link;
use craft\fields\linktypes\Url;
use craft\fields\PlainText;
use craft\test\TestCase;

/**
 * Unit tests for TextFieldConditionRule and LinkFieldConditionRule.
 *
 * Their element queries ignore case and never match `NULL` with “does not equal”,
 * so matching elements must do the same.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class TextFieldConditionRuleTest extends TestCase
{
    #[DataProvider('matchFieldValueDataProvider')]
    public function testMatchFieldValue(?string $fieldValue, string $operator, string $ruleValue, bool $expected): void
    {
        $rule = new class() extends TextFieldConditionRule {
            protected function fieldInstances(): array
            {
                return [new PlainText(['handle' => 'text'])];
            }

            public function match(mixed $value): bool
            {
                return $this->matchFieldValue($value);
            }
        };
        $rule->setAttributes(['operator' => $operator, 'value' => $ruleValue], false);

        self::assertSame($expected, $rule->match($fieldValue));
    }

    public static function matchFieldValueDataProvider(): array
    {
        return [
            'equals: ignores case' => ['Hello', '=', 'hello', true],
            'equals: different text' => ['Hello', '=', 'help', false],
            'does not equal: ignores case' => ['Hello', '!=', 'HELLO', false],
            'does not equal: different text' => ['Hello', '!=', 'help', true],
            'does not equal: null' => [null, '!=', 'hello', false],
            'is one of: ignores case' => ['hello', 'in', '["HELLO","World"]', true],
            'is not one of: ignores case' => ['hello', 'ni', '["HELLO","World"]', false],
            'contains: dotted capital I' => ['İstanbul', '**', 'İs', true],
        ];
    }

    #[DataProvider('matchLinkValueDataProvider')]
    public function testMatchLinkValue(string $operator, string $ruleValue, bool $expected): void
    {
        $rule = new class() extends LinkFieldConditionRule {
            protected function fieldInstances(): array
            {
                return [new Link(['handle' => 'link'])];
            }

            public function match(mixed $value): bool
            {
                return $this->matchFieldValue($value);
            }
        };
        $rule->setAttributes(['operator' => $operator, 'value' => $ruleValue], false);

        self::assertSame($expected, $rule->match(new LinkData('https://craftcms.com/docs', new Url())));
    }

    public static function matchLinkValueDataProvider(): array
    {
        return [
            'contains' => ['**', 'craftcms.com', true],
            'equals: ignores case' => ['=', 'https://CraftCMS.com/docs', true],
            'contains: no match' => ['**', 'example.com', false],
        ];
    }
}
