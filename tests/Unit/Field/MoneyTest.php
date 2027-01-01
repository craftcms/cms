<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Conditions\MoneyFieldConditionRule;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Support\Facades\I18N;
use Money\Currency;

beforeEach(function () {
    $this->field = new Money;
});

test('construct', function (array $config, array $expected) {
    $field = new Money($config);

    foreach ($expected as $attr => $value) {
        expect($field->{$attr})->toBe($value);
    }
})->with([
    [
        [
            'currency' => 'USD',
            'defaultValue' => '123',
            'min' => '100',
            'max' => '456',
        ],
        [
            'currency' => 'USD',
            'defaultValue' => 123,
            'min' => 100,
            'max' => 456,
        ],
    ],
    [
        [
            'currency' => 'USD',
            'defaultValue' => ['locale' => 'nl', 'value' => '1.234,56'],
            'min' => ['locale' => 'nl', 'value' => '100'],
            'max' => ['locale' => 'nl', 'value' => '5000,00'],
        ],
        [
            'currency' => 'USD',
            'defaultValue' => 123456,
            'min' => 10000,
            'max' => 500000,
        ],
    ],
]);

test('construct rejects minor units it can’t store', function (string $min) {
    $field = new Money(['min' => $min, 'max' => '-5']);

    expect($field->validate(['min', 'max']))->toBeFalse()
        ->and($field->errors()->get('min'))->toBe(['Min Value is invalid.'])
        ->and($field->errors()->get('max'))->toBe([])
        ->and($field->validate(['currency']))->toBeTrue();

    $field->min = 525;

    expect($field->validate(['min', 'max']))->toBeFalse()
        ->and($field->errors()->get('min'))->toBe([])
        ->and($field->errors()->get('max'))->toBe(['Max Value must be no less than $5.25.']);

    $field->min = null;

    expect($field->validate(['min', 'max']))->toBeTrue();
})->with([
    'fractional minor units' => ['5.25'],
    'beyond the integer range' => ['100000000000000000000'],
    'leading zeros' => ['007'],
]);

test('normalizeValue', function (mixed $money, string $value, ?string $defaultValue) {
    $this->field->defaultValue = $defaultValue !== null ? (float) $defaultValue : null;
    $normalized = $this->field->normalizeValue($money, null);

    expect($normalized)->toBeInstanceOf(\Money\Money::class);
    expect($normalized->getAmount())->toBe($value);
})->with(fn () => [
    'money-object' => [new \Money\Money(100, new Currency('USD')), '100', null],
    'default-value' => [null, '123', '123'],
    'array-passed' => [
        [
            'value' => '1,23',
            'locale' => 'nl',
        ], '123', null,
    ],
    // Saved by a Number field that showed a unit, before the field was converted
    'number-with-unit' => [['value' => 1050, 'unit' => 'mile'], '1050', null],
]);

test('getTableAttributeHtml', function (mixed $value, string $expected, ?string $locale = null) {
    $html = $locale
        ? I18N::withLocale('en-US', $locale, fn () => $this->field->getPreviewHtml($value, new Entry))
        : $this->field->getPreviewHtml($value, new Entry);

    expect($html)->toBe($expected);
})->with([
    [new \Money\Money('100', new Currency('USD')), '$1.00', null],
    ['$1.00', '$1.00', null],
    ['<b>12</b>', '&lt;b&gt;12&lt;/b&gt;', null],
    [new \Money\Money('100', new Currency('USD')), "US$\xc2\xa01,00", 'nl'],
]);

test('serialize', function (?\Money\Money $value, ?string $expected) {
    $serialized = $this->field->serializeValue($value);

    if ($value instanceof \Money\Money) {
        expect($serialized)->toBeString();
    } else {
        expect($serialized)->toBeNull();
    }

    expect($serialized)->toBe($expected);
})->with([
    [null, null],
    [new \Money\Money('100', new Currency('USD')), '100'],
]);

test('conditions compare exact amounts in the currency units', function (?string $amount, string $operator, string $value, string $maxValue, bool $expected, string $currency) {
    $rule = Mockery::mock(MoneyFieldConditionRule::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $rule->shouldReceive('field')->andReturn(new Money(['currency' => $currency]));
    $rule->operator = $operator;
    $rule->value = $value;
    $rule->maxValue = $maxValue;

    $money = $amount === null ? null : new \Money\Money($amount, new Currency($currency));

    expect(new ReflectionMethod($rule, 'matchFieldValue')->invoke($rule, $money))->toBe($expected);
})->with([
    ['100', '=', '1', '', true, 'USD'],
    ['100', '=', 'x', '', false, 'USD'],
    ['100', 'between', '0', 'x', false, 'USD'],
    ['100', '!=', '1', '', false, 'USD'],
    ['9007199254740993', '=', '90071992547409.93', '', true, 'USD'],
    ['9007199254740993', '=', '90071992547409.92', '', false, 'USD'],
    ['9007199254740993', '<', '90071992547409.94', '', true, 'USD'],
    ['9007199254740993', '>', '90071992547409.92', '', true, 'USD'],
    ['100', '<=', '1', '', true, 'USD'],
    ['100', '>=', '1', '', true, 'USD'],
    ['-1', 'between', '0', '1', false, 'USD'],
    ['100', 'between', '', '1', true, 'USD'],
    ['100', 'between', '1', '', true, 'USD'],
    ['9007199254740993', 'between', '90071992547409.92', '90071992547409.94', true, 'USD'],
    ['100', 'between', '', '', true, 'USD'],
    ['100', '=', '', '', true, 'USD'],
    [null, 'empty', '', '', true, 'USD'],
    ['0', 'empty', '', '', true, 'USD'],
    ['1', 'notempty', '', '', true, 'USD'],
    ['100', '=', '100', '', true, 'JPY'],
    ['1001', '=', '1.001', '', true, 'KWD'],
]);

test('the UI control takes its bounds in major units', function () {
    $field = new Money([
        'currency' => 'USD',
        'min' => ['locale' => 'en', 'value' => '10'],
        'max' => ['locale' => 'en', 'value' => '99.50'],
    ]);

    $props = $field->uiControl(new FieldContext('price'))->props();

    expect($props['min'])->toBe(10.0)
        ->and($props['max'])->toBe(99.5);
});
