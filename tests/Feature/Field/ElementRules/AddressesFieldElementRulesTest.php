<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Addresses;

test('addresses field reports nested address validation errors', function (): void {
    $value = [
        'new1' => [
            'title' => 'Home',
            'countryCode' => 'US',
        ],
    ];

    $result = EntryModel::factory()
        ->withField('addressesField', Addresses::class, [], value: $value)
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('addressesField'))->toBeTrue();
});

test('unsaved addresses with validation errors are left out of the invalid nested element IDs', function (): void {
    $value = [
        'new1' => [
            'title' => 'Home',
            'countryCode' => 'US',
        ],
    ];

    $result = EntryModel::factory()
        ->withField('addressesField', Addresses::class, [], value: $value)
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('addressesField'))->toBeTrue()
        ->and($result->element->getInvalidNestedElementIds())->toBe([]);
});
