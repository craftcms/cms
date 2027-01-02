<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Enums\AttributeStatus;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\RadioButtons;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use Symfony\Component\DomCrawler\Crawler;

it('selects the default option in place of an existing element’s empty or invalid value', function (
    string $fieldType,
    ?string $storedValue,
    ?string $default,
    bool $customOptions,
    ?string $shownValue,
    bool $modified,
): void {
    $options = [
        ['label' => 'Scarlet', 'value' => 'red'],
        ['label' => 'Teal', 'value' => 'teal'],
        ...($default === '' ? [['label' => 'None', 'value' => '']] : []),
    ];
    $field = new $fieldType([
        'handle' => 'ink',
        'customOptions' => $customOptions,
        'options' => array_map(fn (array $option): array => $option + ['default' => $option['value'] === $default], $options),
    ]);
    $entry = Mockery::mock(Entry::class)->makePartial();
    $entry->shouldReceive('getIsFresh')->andReturn(false);
    $value = $field->normalizeValue($storedValue, $entry);
    $entry->shouldReceive('getFieldValue')->with('ink')->andReturn($value);
    $entry->shouldReceive('isFieldModified')->andReturn(false);
    $entry->shouldReceive('isFieldOutdated')->andReturn(false);

    $control = $field->uiControl(new FieldContext('ink', $value, $entry));

    expect($control->getValue())->toBe($shownValue)
        ->and($field->getStatus($entry)[0] ?? null)->toBe($modified ? AttributeStatus::Modified : null)
        // The client submits the default with the next save, as it differs from the stored value
        ->and($control->hasInitialValue())->toBe($modified)
        ->and($control->getInitialValue())->toBe($modified ? $storedValue : null);
})->with([
    'radio buttons, empty, with default' => [RadioButtons::class, null, 'teal', false, 'base64:'.base64_encode('teal'), true],
    'radio buttons, empty, without default' => [RadioButtons::class, null, null, false, null, false],
    'radio buttons, removed option, with default' => [RadioButtons::class, 'gone', 'teal', false, 'base64:'.base64_encode('teal'), true],
    'radio buttons, removed option, with blank default' => [RadioButtons::class, 'gone', '', false, '', true],
    'radio buttons, empty, with blank default' => [RadioButtons::class, null, '', false, null, false],
    'radio buttons, selected option, with default' => [RadioButtons::class, 'red', 'teal', false, 'base64:'.base64_encode('red'), false],
    'radio buttons, empty, with default and custom options' => [RadioButtons::class, null, 'teal', true, 'base64:'.base64_encode('teal'), true],
    'radio buttons, custom value, with default' => [RadioButtons::class, 'mauve', 'teal', true, 'mauve', false],
    'dropdown, empty, with default' => [Dropdown::class, null, 'teal', false, 'base64:'.base64_encode('teal'), true],
    'dropdown, empty, without default' => [Dropdown::class, null, null, false, null, false],
    'dropdown, removed option, with default' => [Dropdown::class, 'gone', 'teal', false, 'base64:'.base64_encode('teal'), true],
]);

it('shows what’s stored in previews and read-only views', function (UiContext $ui, ControlMode $mode): void {
    $field = new RadioButtons([
        'handle' => 'ink',
        'options' => [
            ['label' => 'Scarlet', 'value' => 'red', 'default' => false],
            ['label' => 'Teal', 'value' => 'teal', 'default' => true],
        ],
    ]);
    $entry = Mockery::mock(Entry::class)->makePartial();
    $entry->shouldReceive('getIsFresh')->andReturn(false);

    $control = $field->uiControl(new FieldContext('ink', $field->normalizeValue('gone', $entry), $entry, $ui, $mode));

    expect($control->getValue())->toBe('gone')
        ->and($control->hasInitialValue())->toBeFalse();
})->with([
    'compare changes' => fn () => [new UiContext(preview: true), ControlMode::Editable],
    'read-only field' => fn () => [new UiContext, ControlMode::ReadOnly],
    'read-only UI' => fn () => [new UiContext(mode: ControlMode::ReadOnly), ControlMode::Editable],
]);

it('keeps explicitly configured groups when the field settings don’t offer groups', function (): void {
    $field = new Checkboxes([
        'options' => [
            ['optgroup' => 'Paper'],
            ['label' => 'White', 'value' => 'whitePaper'],
            ['optgroup' => 'Ink'],
            ['label' => 'White', 'value' => 'whiteInk'],
        ],
    ]);

    $options = $field->uiControl(new FieldContext('value'))->props()['options'];

    expect(array_column($options, 'group'))->toBe(['Paper', 'Ink']);
});

it('passes option icons and colors to its control', function (string $fieldType): void {
    $field = new $fieldType([
        'options' => [
            ['label' => 'Icon', 'value' => 'icon', 'icon' => 'star', 'color' => 'ff0000', 'default' => false],
            ['label' => 'Color', 'value' => 'color', 'color' => '#00ff00', 'default' => false],
            ['label' => 'Plain', 'value' => 'plain', 'default' => false],
        ],
    ]);

    $options = $field->uiControl(new FieldContext('value'))->props()['options'];

    expect(array_map(fn (array $option): array => array_diff_key($option, ['value' => true]), $options))->toEqual([
        ['label' => 'Icon', 'icon' => 'star', 'color' => '#ff0000'],
        ['label' => 'Color', 'color' => '#00ff00'],
        ['label' => 'Plain'],
    ]);
})->with([
    'checkboxes' => Checkboxes::class,
]);

it('offers custom options when they’re allowed, with saved custom values among them', function (string $fieldType, mixed $value): void {
    $field = new $fieldType([
        'customOptions' => true,
        'options' => [
            ['label' => 'A', 'value' => 'a', 'default' => false],
        ],
    ]);

    $props = $field->uiControl(new FieldContext('value', $field->normalizeValue($value, null)))->props();

    expect($props['allowCustom'])->toBeTrue()
        ->and($props['options'][1])->toBe(['label' => 'mine', 'value' => 'mine', 'custom' => true]);
})->with([
    'checkboxes' => [Checkboxes::class, ['mine']],
]);

it('doesn’t select an empty custom option when no value is stored', function (?string $default, ?string $checkedValue): void {
    $field = new RadioButtons([
        'handle' => 'ink',
        'customOptions' => true,
        'options' => [
            ['label' => 'Not known', 'value' => '', 'default' => $default === ''],
            ['label' => 'Scarlet', 'value' => 'red', 'default' => $default === 'red'],
        ],
    ]);
    $entry = Mockery::mock(Entry::class)->makePartial();
    $entry->shouldReceive('getIsFresh')->andReturn(false);

    $control = $field->uiControl(new FieldContext('ink', $field->normalizeValue(null, $entry), $entry));
    $payload = app(UiResolver::class)->resolve(Ui::make([Field::make('Ink', $control)]), new UiContext);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $checked = $crawler->filter('input[type=radio][checked]');

    expect($crawler->filter('input[type=radio]'))->toHaveCount(3)
        ->and($checked)->toHaveCount(1)
        ->and($checked->attr('id'))->not->toEndWith('-custom')
        ->and($checked->attr('value'))->toBe($checkedValue)
        ->and($crawler->filter('input.custom-option-input')->attr('value') ?? '')->toBe('');
})->with([
    'blank default' => ['', ''],
    'other default' => ['red', 'base64:'.base64_encode('red')],
    'no default' => [null, ''],
]);
