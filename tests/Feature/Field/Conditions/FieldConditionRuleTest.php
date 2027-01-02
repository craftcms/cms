<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\CountryFieldConditionRule;
use CraftCms\Cms\Field\Conditions\LinkFieldConditionRule;
use CraftCms\Cms\Field\Country;
use CraftCms\Cms\Field\Link;

it('filters by link type with one field instance', function (?string $linkType): void {
    $entry = EntryModel::factory()
        ->withField('link', Link::class, ['types' => ['url', 'email']], value: ['type' => 'url', 'value' => 'https://example.com'])
        ->createElementWithFields()->element;
    $empty = EntryModel::factory()->createElement(['sectionId' => $entry->sectionId, 'typeId' => $entry->typeId]);

    $condition = Entry::createCondition();
    $condition->setConditionRules([[
        'class' => LinkFieldConditionRule::class,
        'fieldUid' => $entry->getFieldLayout()->getFieldByHandle('link')->uid,
        'operator' => 'type',
        'linkType' => $linkType,
    ]]);
    $query = Entry::find();
    $condition->modifyQuery($query);

    expect($query->ids())->toBe([$linkType === null ? $empty->id : $entry->id]);
})->with([
    'URL' => ['url'],
    'no type selected' => [null],
]);

it('matches a country field by its code', function (): void {
    $entry = EntryModel::factory()->withField('country', Country::class, value: 'BE')->createElementWithFields()->element;
    $rule = Entry::createCondition()->createConditionRule([
        'class' => CountryFieldConditionRule::class,
        'fieldUid' => $entry->getFieldLayout()->getFieldByHandle('country')->uid,
        'operator' => 'in',
        'values' => ['BE'],
    ]);

    expect($rule->matchElement($entry))->toBeTrue();
    $rule->operator = 'ni';
    expect($rule->matchElement($entry))->toBeFalse();
});
