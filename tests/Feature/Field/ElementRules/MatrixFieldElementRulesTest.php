<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Matrix;

function createMatrixRulesEntryType(): EntryTypeModel
{
    return EntryTypeModel::factory()
        ->withFieldLayout()
        ->create([
            'name' => 'Block',
            'handle' => 'block',
            'hasTitleField' => true,
        ]);
}

test('matrix field enforces min entries', function (): void {
    $entryType = createMatrixRulesEntryType();

    $result = EntryModel::factory()
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$entryType->id], 'minEntries' => 1], value: '')
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('matrixField'))->toBeTrue();
});

test('matrix field surfaces nested entry validation errors', function (): void {
    $entryType = createMatrixRulesEntryType();

    $value = [
        'new1' => [
            'type' => $entryType->handle,
            'title' => '',
            'enabled' => true,
            'fields' => [],
        ],
    ];

    $result = EntryModel::factory()
        ->withField('matrixField', Matrix::class, ['entryTypes' => [$entryType->id], 'viewMode' => Matrix::VIEW_MODE_INDEX], value: $value)
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('matrixField'))->toBeTrue();
});
