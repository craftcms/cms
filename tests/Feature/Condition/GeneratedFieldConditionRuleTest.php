<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule;
use CraftCms\Cms\FieldLayout\FieldLayout;

it('matches generated values the way element queries compare them', function (mixed $generatedValue, string $operator, string $ruleValue, bool $expected) {
    $fieldUid = 'f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31';
    $fieldLayout = new FieldLayout;
    $fieldLayout->setGeneratedFields([
        ['uid' => $fieldUid, 'name' => 'Generated', 'handle' => 'generated'],
    ]);
    $condition = new ElementCondition(Entry::class);
    $condition->setFieldLayouts([$fieldLayout]);

    $rule = $condition->createConditionRule(GeneratedFieldConditionRule::class);
    $rule->fieldUid = $fieldUid;
    $rule->operator = $operator;
    $rule->value = $ruleValue;

    $entry = new Entry;
    $entry->setGeneratedFieldValues(['generated' => $generatedValue]);

    expect($rule->matchElement($entry))->toBe($expected);
})->with([
    'contains: integer' => [2024, '**', '02', true],
    'contains: integer without the value' => [2024, '**', '9', false],
    'begins with: float' => [1.5, 'bw', '1.', true],
    'ends with: integer' => [2024, 'ew', '24', true],
    'equals: true' => [true, '=', 'true', true],
    'equals: true is not false' => [true, '=', 'false', false],
    'does not equal: false' => [false, '!=', 'false', false],
    'contains: string' => ['Hello', '**', 'ell', true],
]);
