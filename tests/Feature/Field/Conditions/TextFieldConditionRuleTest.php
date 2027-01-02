<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Conditions\LinkFieldConditionRule;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\MarkdownData;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\LinkTypes\Url;
use CraftCms\Cms\Field\PlainText;

// Text field queries ignore case and never match NULL with “does not equal”, so matching elements must do the same.
it('matches text field values the way element queries do', function (mixed $fieldValue, string $operator, string $ruleValue, bool $expected): void {
    $rule = new class extends TextFieldConditionRule
    {
        protected function fieldInstances(): array
        {
            return [new PlainText(['handle' => 'text'])];
        }

        public function match(mixed $value): bool
        {
            return $this->matchFieldValue($value);
        }
    };
    $rule->operator = $operator;
    $rule->value = $ruleValue;

    expect($rule->match($fieldValue))->toBe($expected);
})->with([
    'equals: ignores case' => ['Hello', '=', 'hello', true],
    'equals: different text' => ['Hello', '=', 'help', false],
    'does not equal: ignores case' => ['Hello', '!=', 'HELLO', false],
    'does not equal: different text' => ['Hello', '!=', 'help', true],
    'does not equal: null' => [null, '!=', 'hello', false],
    'is one of: ignores case' => ['hello', 'in', '["HELLO","World"]', true],
    'is not one of: ignores case' => ['hello', 'ni', '["HELLO","World"]', false],
    'equals: Markdown' => [new MarkdownData('Hello', 'gfm', inlineOnly: true), '=', 'Hello', true],
    'equals: Markdown ignores case' => [new MarkdownData('Hello', 'gfm', inlineOnly: true), '=', 'hello', true],
]);

it('matches link field values against the stored link value', function (string $operator, string $ruleValue, bool $expected): void {
    $rule = new class extends LinkFieldConditionRule
    {
        protected function fieldInstances(): array
        {
            return [new Link(['handle' => 'link'])];
        }

        public function match(mixed $value): bool
        {
            return $this->matchFieldValue($value);
        }
    };
    $rule->operator = $operator;
    $rule->value = $ruleValue;

    expect($rule->match(new LinkData('https://craftcms.com/docs', new Url)))->toBe($expected);
})->with([
    'contains' => ['**', 'craftcms.com', true],
    'equals: ignores case' => ['=', 'https://CraftCMS.com/docs', true],
    'contains other text' => ['**', 'example.com', false],
]);
