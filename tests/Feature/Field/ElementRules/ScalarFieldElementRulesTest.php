<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\Data\JsonData;
use CraftCms\Cms\Field\Data\NumberData;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Json;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Range;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;

test('valid scalar field values pass element validation', function (string $handle, string $fieldType, array $settings, mixed $value) {
    $result = EntryModel::factory()
        ->withField($handle, $fieldType, $settings, value: $value)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has($handle))->toBeFalse();
})->with([
    ['emailField', Email::class, [], 'dev@example.com'],
    ['numberField', Number::class, ['min' => 5, 'max' => 10], 7],
    ['numberField', Number::class, ['min' => 5, 'max' => 10, 'showUnit' => true], ['value' => 7, 'unit' => 'mile']],
    ['rangeField', Range::class, ['min' => 1, 'max' => 5], 3],
    ['dateField', Date::class, ['min' => '2020-01-01'], new DateTime('2020-01-02')],
    ['timeField', Time::class, ['min' => '09:00', 'max' => '17:00'], '10:00'],
    ['moneyField', Money::class, ['currency' => 'USD', 'min' => 10000, 'max' => 50000], ['currency' => 'USD', 'value' => 300]],
    ['jsonField', Json::class, [], new JsonData(['foo' => 'bar'])],
    ['plainTextField', PlainText::class, ['byteLimit' => 4], 'Okay'],
    ['colorField', Color::class, ['allowCustomColors' => false, 'palette' => [['color' => '#000000']]], '#000000'],
    ['colorField', Color::class, ['allowCustomColors' => false, 'palette' => [['color' => '#00000080']]], '#00000080'],
    ['colorField', Color::class, ['allowCustomColors' => true, 'allowCustomAlpha' => true], '#ff000080'],
    ['colorField', Color::class, ['allowCustomColors' => true, 'palette' => [['color' => '#ff000080']]], '#ff000080'],
]);

test('invalid scalar field values add element errors', function (string $handle, string $fieldType, array $settings, mixed $value) {
    $result = EntryModel::factory()
        ->withField($handle, $fieldType, $settings, value: $value)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->has($handle))->toBeTrue();
})->with([
    ['emailField', Email::class, [], 'not-an-email'],
    ['numberField', Number::class, ['min' => 5, 'max' => 10], 2],
    ['numberField', Number::class, ['min' => 5, 'max' => 10, 'showUnit' => true], ['value' => 2, 'unit' => 'mile']],
    ['numberField', Number::class, ['showUnit' => true], ['value' => '12kg', 'unit' => 'kilogram']],
    ['rangeField', Range::class, ['min' => 1, 'max' => 5], 7],
    ['dateField', Date::class, ['min' => '2020-01-02'], new DateTime('2020-01-01')],
    ['timeField', Time::class, ['min' => '09:00', 'max' => '17:00'], '08:00'],
    ['moneyField', Money::class, ['currency' => 'USD', 'min' => 10000, 'max' => 50000], ['currency' => 'USD', 'value' => 50]],
    ['jsonField', Json::class, [], new Json()->normalizeValueFromRequest('{invalid', null)],
    ['plainTextField', PlainText::class, ['byteLimit' => 2], 'Too long'],
    ['colorField', Color::class, ['allowCustomColors' => false, 'palette' => [['color' => '#000000']]], '#ffffff'],
    ['colorField', Color::class, ['allowCustomColors' => true], '#ff000080'],
    ['colorField', Color::class, ['allowCustomColors' => true, 'allowCustomAlpha' => true], '#ff00008'],
]);

test('empty required fields only report that they are required', function (string $fieldType, mixed $value) {
    $result = EntryModel::factory()
        ->withField('testField', $fieldType, ['name' => 'Test Field'], required: true, value: $value)
        ->withScenario(ElementRules::SCENARIO_LIVE)
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->get('testField'))->toBe(['The Test Field field is required.']);
})->with([
    'plain text' => [PlainText::class, ''],
    'email' => [Email::class, ''],
    'email after an empty JSON list' => [Email::class, []],
    'number' => [Number::class, null],
    'JSON null' => [Json::class, new Json()->normalizeValueFromRequest('null', null)],
]);

test('time range errors name the field', function () {
    $result = EntryModel::factory()
        ->withField('timeField', Time::class, ['name' => 'Opening time', 'min' => '09:00', 'max' => '17:00'], value: '18:00')
        ->createElementWithFields(save: false);

    $result->element->validate();

    expect($result->element->errors()->first('timeField'))->toBe("Opening time must be no later than 5:00\u{202F}PM.");
});

test('control panel errors emphasize the field label and not matching words in the message', function (
    string $fieldType, array $settings, mixed $invalidValue, string $expected,
) {
    $result = EntryModel::factory()
        ->withField('testField', $fieldType, $settings, value: $invalidValue)
        ->createElementWithFields(save: false);

    request()->attributes->set('isCpRequest', true);

    expect($result->element->validate())->toBeFalse()
        ->and($result->element->errors()->first('testField'))->toBe($expected);

    request()->attributes->set('isCpRequest', false);

    expect($result->element->validate())->toBeFalse()
        ->and($result->element->errors()->first('testField'))->toBe(str_replace('*', '', $expected));
})->with([
    'JSON field rule' => [Json::class, ['name' => 'JSON'], new Json()->normalizeValueFromRequest('{invalid', null), '*JSON* must be valid JSON.'],
    'Number minimum with a unit' => [Number::class, ['name' => 'distance', 'min' => 5, 'showUnit' => true], ['value' => 2, 'unit' => 'mile'], 'The *distance* field must be at least 5.'],
    'Laravel email rule' => [Email::class, ['name' => 'email address'], 'invalid', 'The *email address* field must be a valid email address.'],
    'Money minimum' => [Money::class, ['name' => 'no less', 'currency' => 'USD', 'min' => 10000], ['currency' => 'USD', 'value' => 50], '*no less* must be no less than $100.00.'],
    'Money maximum' => [Money::class, ['name' => 'no greater', 'currency' => 'USD', 'max' => 50000], ['currency' => 'USD', 'value' => 501], '*no greater* must be no greater than $500.00.'],
]);

test('JSON request values preserve user data and reject malformed input', function (string $raw, bool $valid) {
    $result = EntryModel::factory()
        ->withField('jsonField', Json::class, value: new JsonData(['existing' => 'value']))
        ->createElementWithFields();
    $entry = $result->element;
    $field = $entry->getFieldLayout()->getFieldByHandle('jsonField');

    $entry->setFieldValueFromRequest('jsonField', $raw);
    $value = $entry->getFieldValue('jsonField');
    $control = $field->uiControl(new FieldContext('jsonField', value: $value, element: $entry));

    if ($valid) {
        expect(json_decode($control->getValue(), true, flags: JSON_THROW_ON_ERROR))
            ->toBe(json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
    } else {
        expect($control->getValue())->toBe($raw);
        expect($value->getJson())->toBe($raw);
    }

    expect(Elements::saveElement($entry))->toBe($valid);
    expect($entry->errors()->has('jsonField'))->toBe(! $valid);
    $stored = Entry::find()->id($entry->id)->status(null)->one()->getFieldValue('jsonField');
    expect($stored?->getValue())->toBe($valid ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR) : ['existing' => 'value']);
})->with([
    'error key' => ['{"__ERROR__":"user data"}', true],
    'value key' => ['{"__VALUE__":"user data"}', true],
    'both keys' => ['{"__ERROR__":true,"__VALUE__":123}', true],
    'string' => ['"text"', true],
    'number' => ['42', true],
    'boolean' => ['false', true],
    'null' => ['null', true],
    'malformed' => [" \n{\"broken\":\t}\n ", false],
]);

test('Number fields only accept units removed from their settings on values that already have them', function (bool $new, mixed $value, bool $valid) {
    $result = EntryModel::factory()
        ->withField('distance', Number::class, ['showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer', 'mile']], value: new NumberData(5, 'mile'))
        ->createElementWithFields();
    $element = $new ? new Entry(['sectionId' => $result->element->sectionId, 'typeId' => $result->element->typeId]) : $result->element;
    $element->getFieldLayout()->getFieldByHandle('distance')->units = ['kilometer'];
    $element->setFieldValue('distance', $value);

    $element->validate();

    expect($element->errors()->get('distance'))->toBe($valid ? [] : ['Distance unit is invalid.']);
})->with([
    'a selected unit' => [false, ['value' => 8, 'unit' => 'kilometer'], true],
    'the saved, removed unit' => [false, ['value' => 8, 'unit' => 'mile'], true],
    'another unselected unit' => [false, ['value' => 8, 'unit' => 'meter'], false],
    'a removed unit on a new value' => [true, ['value' => 8, 'unit' => 'mile'], false],
]);

test('Number fields reject submitted units that aren’t of their unit type, but read stored ones in the default unit', function (string $unit) {
    $result = EntryModel::factory()
        ->withField('distance', Number::class, ['showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer']])
        ->createElementWithFields(save: false);
    $element = $result->element;

    $element->setFieldValueFromRequest('distance', ['value' => '5', 'unit' => $unit]);
    $element->validate();

    expect($element->errors()->get('distance'))->toBe(['Distance unit is invalid.'])
        ->and($element->getFieldLayout()->getFieldByHandle('distance')->normalizeValue(['value' => 5, 'unit' => $unit], null))->toEqual(new NumberData(5, 'kilometer'));
})->with([
    'another type’s unit' => ['pound'],
    'an unknown unit' => ['parsec'],
]);

test('archived elements keep a unit removed from the settings', function (bool $unarchive) {
    $result = EntryModel::factory()
        ->withField('distance', Number::class, ['showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer', 'mile']], value: new NumberData(5, 'mile'))
        ->createElementWithFields();
    $result->element->archived = true;
    expect(Elements::saveElement($result->element))->toBeTrue();

    $element = Entry::find()->id($result->element->id)->archived()->one();
    $element->archived = ! $unarchive;
    $element->getFieldLayout()->getFieldByHandle('distance')->units = ['kilometer'];
    $element->setFieldValue('distance', ['value' => 8, 'unit' => 'mile']);
    $element->validate();

    expect($element->errors()->get('distance'))->toBe([]);
})->with([
    'still archived' => [false],
    'being unarchived' => [true],
]);

test('drafts keep a unit removed from the settings when they’re applied', function (string $unit, bool $valid) {
    $result = EntryModel::factory()
        ->withField('distance', Number::class, ['showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer', 'mile']], value: new NumberData(5, 'mile'))
        ->createElementWithFields();
    $field = Fields::getFieldByHandle('distance');
    $field->units = ['kilometer'];
    expect(Fields::saveField($field))->toBeTrue();
    // Field layouts keep their own copies of their fields
    EntryTypes::refreshEntryTypes();
    Fields::refreshFields();

    $drafts = app(Drafts::class);
    $draft = $drafts->createDraft(Entry::find()->id($result->element->id)->one(), provisional: true);
    $draft->setAuthorIds([User::find()->one()->id]);
    $draft->setFieldValue('distance', ['value' => 8, 'unit' => $unit]);

    expect($drafts->saveDraftForApplying($draft, false))->toBe($valid)
        ->and($draft->errors()->get('distance'))->toBe($valid ? [] : ['Distance unit is invalid.']);

    if ($valid) {
        $drafts->applyDraft($draft);

        expect(Entry::find()->id($result->element->id)->one()->getFieldValue('distance'))->toEqual(new NumberData(8, 'mile'));
    }
})->with([
    'the saved, removed unit' => ['mile', true],
    'another unselected unit' => ['meter', false],
]);
