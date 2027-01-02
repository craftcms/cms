<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Entries;

test('relation fields enforce min relations', function (): void {
    $result = EntryModel::factory()
        ->withField('relatedEntries', Entries::class, ['allowLimit' => true, 'minRelations' => 1], value: [])
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('relatedEntries'))->toBeTrue();
});

test('relation fields validate related elements when enabled', function (): void {
    $relatedModel = EntryModel::factory()->create();
    $relatedEntry = EntryElement::find()->id($relatedModel->id)->one();
    $relatedEntry->title = '';

    $result = EntryModel::factory()
        ->withField('relatedEntries', Entries::class, ['validateRelatedElements' => true], value: new ElementCollection([$relatedEntry]))
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has('relatedEntries'))->toBeTrue();
});
