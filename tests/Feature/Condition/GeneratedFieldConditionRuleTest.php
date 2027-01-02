<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\GeneratedFieldConditionRule;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\DB;

it('matches generated values the way element queries compare them', function (mixed $generatedValue, string $operator, string $ruleValue, bool $expected): void {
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

it('queries number and boolean values as the same text', function (mixed $generatedValue, string $operator, string $ruleValue, bool $expected): void {
    $model = EntryModel::factory()->create();
    DB::table(Table::ELEMENTS_SITES)
        ->where('elementId', $model->id)
        ->update(['content' => Json::encode(['f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31' => $generatedValue])]);

    $fieldLayout = new FieldLayout;
    $fieldLayout->setGeneratedFields([
        ['uid' => 'f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31', 'name' => 'Generated', 'handle' => 'generated'],
    ]);
    $condition = Entry::createCondition();
    $condition->setFieldLayouts([$fieldLayout]);
    $condition->forQuery = true;
    $condition->addConditionRule(new GeneratedFieldConditionRule([
        'fieldUid' => 'f4e4d1c8-0c5f-4f4b-9a1e-2b6f0c9d7a31',
        'operator' => $operator,
        'value' => $ruleValue,
    ]));

    $query = Entry::find()->id($model->id)->status(null);
    $condition->modifyQuery($query);

    expect($query->exists())->toBe($expected);
})->with([
    'contains: integer' => [2024, '**', '02', true],
    'contains: true' => [true, '**', 'tru', true],
    'contains: true is not 1' => [true, '**', '1', false],
    'begins with: float' => [1.5, 'bw', '1.', true],
    'equals: false' => [false, '=', 'false', true],
]);
