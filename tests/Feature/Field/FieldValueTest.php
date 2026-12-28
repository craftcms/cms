<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Country;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Time;

test('malformed field values normalize to null', function (string $type, mixed $value, array $settings = []) {
    $field = new $type($settings);
    $this->assertNull($field->normalizeValueFromRequest($value, null));
    $this->assertNull($field->normalizeValue($value, null));
})->with([
    [PlainText::class, ['x']],
    [Color::class, ['red']],
    [Color::class, ['color' => ['red']]],
    [Color::class, ['color' => '__custom__', 'custom' => ['red']]],
    [Markdown::class, ['red']],
    [Table::class, ['red'], ['columns' => ['col1' => ['heading' => 'Name', 'type' => 'singleline']]]],
    [Country::class, ['x']],
    [Link::class, ['value' => ['x']]],
    [Link::class, 123],
    [Link::class, ['value' => 123]],
    [Link::class, ['type' => 'entry', 'value' => true]],
    [Date::class, ['datetime' => ['x']]],
    [Date::class, ['time' => '12:00', 'timezone' => 'Unknown/Zone'], ['showTime' => true, 'showTimeZone' => true]],
    [Date::class, ['time' => ['x']]],
    [Time::class, ['time' => ['x']]],
    [Date::class, ['date' => '2025-06-01', 'tz' => 'Unknown/Zone'], ['showTime' => true, 'showTimeZone' => true]],
]);

test('a date field preserves the instant of a nested Carbon datetime', function () {
    $input = now('America/Los_Angeles')->setDateTime(2025, 6, 1, 13, 45);
    $date = new Date()->normalizeValue(['datetime' => $input], null);
    expect($date?->getTimestamp())->toBe($input->getTimestamp());
});

test('a link keeps its destination when its options are malformed', function () {
    $field = new Link(['advancedFields' => ['urlSuffix', 'class']]);
    $link = $field->normalizeValue(['value' => 'https://example.com', 'urlSuffix' => ['x'], 'class' => ['x']], null);
    expect($link->getUrl())->toBe('https://example.com')
        ->and($link->class)->toBeNull();
});

test('posting a list to an email field gives a validation error', function () {
    $entry = Entry::factory()->withField('contactEmail', Email::class, value: 'dev@example.com')->createElementWithFields()->element;
    $entry->setFieldValueFromRequest('contactEmail', ['x']);

    expect($entry->validate())->toBeFalse()
        ->and($entry->errors()->get('contactEmail'))->toHaveCount(1);
});

test('relation fields ignore nested lists of IDs', function () {
    expect(new Entries()->normalizeValue([[1]], null)->ids())->toBe([]);
});

test('a content block ignores malformed nested fields', function () {
    $entry = Entry::factory()->withField('testBlock', ContentBlock::class)->createElementWithFields(save: false)->element;
    $entry->setFieldValueFromRequest('testBlock', ['fields' => 'x']);
    expect($entry->getFieldValue('testBlock')->getFieldValues())->toBe([]);
});

test('malformed addresses fail validation and blank country codes keep the default', function () {
    $entry = Entry::factory()->withField('locations', Addresses::class)
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false)->element;
    $entry->setFieldValueFromRequest('locations', ['new1' => 'x', 'new2' => ['countryCode' => '', 'title' => 'Office']]);
    $addresses = $entry->getFieldValue('locations')->all();
    $entry->validate();

    expect($addresses[0]->errors()->has('title'))->toBeTrue()
        ->and($addresses[1]->title)->toBe('Office')
        ->and($addresses[1]->countryCode)->toBe(Cms::config()->defaultCountryCode);
});
