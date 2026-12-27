<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\BaseOptionsField;
use CraftCms\Cms\Field\ButtonGroup;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\RadioButtons;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Http\Controllers\FieldsController;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/**
 * @param  class-string<BaseOptionsField>  $class
 */
function overridableOptionsField(string $class = Dropdown::class): BaseOptionsField
{
    return new $class([
        'name' => 'Button Variant',
        'handle' => 'buttonVariant',
        'uid' => 'button-variant-uid',
        'options' => [
            ['label' => '', 'value' => ''],
            ['optgroup' => 'Variants'],
            ['label' => 'Solid', 'value' => 'solid', 'default' => true],
            ['label' => 'Text', 'value' => 'text'],
            ['label' => 'Ten', 'value' => '10'],
        ],
    ]);
}

function overriddenLayoutElement(FieldInterface $field, ?string $defaultValue): CustomField
{
    return new CustomField($field, ['settingOverrides' => ['defaultValue' => $defaultValue]]);
}

function overriddenOptionsField(CustomField $element): BaseOptionsField
{
    $field = $element->getField();

    if (! $field instanceof BaseOptionsField) {
        throw new RuntimeException('The layout element’s field isn’t an options field.');
    }

    return $field;
}

function overrideTestEntry(bool $fresh): Entry
{
    $entry = new Entry;
    $entry->siteSettingsId = 1;
    $entry->setIsFresh($fresh);

    return $entry;
}

/** @return list<string> */
function overrideIndicatorLabels(CustomField $element): array
{
    $indicators = (fn () => $this->selectorIndicators())->call($element);

    return array_column(array_filter($indicators, fn (array $indicator): bool => $indicator['icon'] === 'pencil'), 'label');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{options: list<array<string, string>>, value: mixed} The resolved Default Value control’s options and value
 */
function defaultValueControl(FieldInterface $field, array $overrides): array
{
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingOverridesUi($overrides, $context), $context);

    return [
        'options' => $payload->nodes[0]->control->props['options'],
        'value' => $payload->values['settings']['defaultValue'],
    ];
}

/**
 * @param  array<string, mixed>  $settings
 * @return array<string, mixed> The layout element’s new config
 */
function applyOverrideLayoutElementSettings(?string $fieldHandle, array $settings): array
{
    $field = Fields::getFieldByHandle('buttonVariant');
    $elementConfig = [
        'type' => CustomField::class,
        'uid' => 'element-uid',
        'fieldUid' => $field->uid,
        'settingOverrides' => ['defaultValue' => 'text'],
    ];

    return postJson(action([FieldsController::class, 'applyLayoutElementSettings']), [
        'uid' => 'element-uid',
        'elementType' => Entry::class,
        'layoutConfig' => ['tabs' => [['name' => 'Content', 'uid' => 'tab-uid', 'elements' => [$elementConfig]]]],
        'config' => $elementConfig,
        // A cleared field chip posts an empty field ID
        'settings' => ['fieldId' => $fieldHandle !== null ? Fields::getFieldByHandle($fieldHandle)->id : '', ...$settings],
    ])->assertOk()->json('config');
}

it('overrides the default value of single-value options fields', function (string $class, ?string $expected, ?string $override) {
    $field = overridableOptionsField($class);
    $instance = overriddenOptionsField(overriddenLayoutElement($field, $override));

    expect($instance->getDefaultValue())->toBe($expected)
        ->and($instance->normalizeValue(null, overrideTestEntry(true))->value)->toBe($expected)
        // The global field and the instance's settings are untouched
        ->and($field->getDefaultValue())->toBe('solid')
        ->and($instance->getSettings())->toBe($field->getSettings());
})->with([Dropdown::class, RadioButtons::class, ButtonGroup::class])->with([
    'no override' => ['solid', null],
    'use field default' => ['solid', ''],
    'override' => ['text', 'text'],
    'numeric value' => ['10', '10'],
    'blank option' => ['', '__blank__'],
    'removed option' => ['solid', 'gone'],
]);

it('ignores default value overrides for multi-value options fields', function (string $class) {
    $instance = overriddenOptionsField(overriddenLayoutElement(overridableOptionsField($class), 'text'));

    expect($instance->getDefaultValue())->toBe(['solid'])
        ->and($instance->settingOverridesUi([]))->toBeNull();
})->with([Checkboxes::class, MultiSelect::class]);

it('ignores default value overrides for other field types', function () {
    $field = new PlainText(['name' => 'Text', 'handle' => 'text', 'uid' => 'text-uid']);
    $instance = overriddenLayoutElement($field, 'text')->getField();

    expect($instance->normalizeValue(null, overrideTestEntry(true)))->toBeNull()
        ->and($instance->settingOverridesUi([]))->toBeNull();
});

it('offers the field’s options, after its own default', function () {
    $control = defaultValueControl(overridableOptionsField(), ['defaultValue' => 'text']);

    expect($control['options'])->toBe([
        ['label' => 'Use field default (Solid)', 'value' => ''],
        ['label' => 'None', 'value' => '__blank__'],
        ['label' => 'Solid', 'value' => 'solid', 'group' => 'Variants'],
        ['label' => 'Text', 'value' => 'text', 'group' => 'Variants'],
        ['label' => 'Ten', 'value' => '10', 'group' => 'Variants'],
    ])->and($control['value'])->toBe('text');
});

it('labels the field default option without a default', function () {
    $field = new Dropdown(['options' => [['label' => 'Solid', 'value' => 'solid']]]);

    expect(defaultValueControl($field, [])['options'][0])->toBe(['label' => 'Use field default', 'value' => '']);
});

it('labels icon-only options by their value', function () {
    $field = new ButtonGroup(['options' => [
        ['label' => '', 'value' => 'left', 'icon' => 'align-left', 'default' => true],
    ]]);

    expect(defaultValueControl($field, [])['options'])->toBe([
        ['label' => 'Use field default (left)', 'value' => ''],
        ['label' => 'left', 'value' => 'left'],
    ]);
});

it('only indicates overrides that take effect', function (bool $expected, string $class, ?string $override) {
    $field = $class === PlainText::class
        ? new PlainText(['name' => 'Text', 'handle' => 'text', 'uid' => 'text-uid'])
        : overridableOptionsField($class);

    expect(overrideIndicatorLabels(overriddenLayoutElement($field, $override)))
        ->toBe($expected ? ['This field’s default value has been overridden.'] : []);
})->with([
    'override' => [true, Dropdown::class, 'text'],
    'blank option' => [true, Dropdown::class, '__blank__'],
    'no override' => [false, Dropdown::class, null],
    'removed option' => [false, Dropdown::class, 'gone'],
    'multi-value field' => [false, Checkboxes::class, 'text'],
    'other field type' => [false, PlainText::class, 'text'],
]);

it('combines setting overrides with other overrides in the indicator', function () {
    $element = new CustomField(overridableOptionsField(), [
        'label' => 'Variant',
        'settingOverrides' => ['defaultValue' => 'text'],
    ]);

    expect(overrideIndicatorLabels($element))->toBe(['This field’s name and default value have been overridden.']);
});

it('keeps each instance’s override to itself', function () {
    $field = overridableOptionsField();
    $a = overriddenLayoutElement($field, 'text');
    $b = overriddenLayoutElement($field, '10');

    expect(overriddenOptionsField($a)->getDefaultValue())->toBe('text')
        ->and(overriddenOptionsField($b)->getDefaultValue())->toBe('10')
        // An instance's field doesn't carry its override over to another layout element
        ->and(overriddenOptionsField(overriddenLayoutElement($a->getField(), null))->getDefaultValue())->toBe('solid');
});

it('leaves existing content alone', function () {
    $instance = overriddenLayoutElement(overridableOptionsField(), 'text')->getField();

    expect($instance->normalizeValue(null, overrideTestEntry(false))->value)->toBe('')
        ->and($instance->normalizeValue('solid', overrideTestEntry(false))->value)->toBe('solid')
        ->and($instance->normalizeValue('solid', overrideTestEntry(true))->value)->toBe('solid');
});

it('applies overrides set after the field', function () {
    $element = overriddenLayoutElement(overridableOptionsField(), 'text');
    $element->setSettingOverrides(['defaultValue' => '10']);

    expect(overriddenOptionsField($element)->getDefaultValue())->toBe('10');
});

it('only adds setting overrides to the config when there are any', function (?array $expected, ?array $overrides) {
    $config = new CustomField(overridableOptionsField(), ['settingOverrides' => $overrides])->toArray();

    expect($config['settingOverrides'] ?? null)->toBe($expected);
})->with([
    'override' => [['defaultValue' => 'text'], ['defaultValue' => 'text']],
    'use field default' => [null, ['defaultValue' => '']],
    'none' => [null, null],
]);

it('shows the field’s setting overrides in the layout element settings', function () {
    $element = overriddenLayoutElement(overridableOptionsField(), 'text');
    $layout = new FieldLayout;
    $layout->type = Entry::class;
    $element->setLayout($layout);
    $element->elementType = Entry::class;

    $context = new UiContext(namespace: 'settings', refreshable: true);
    $payload = app(UiResolver::class)->resolve($element->settingsUi($context), $context);

    // Scoped to the field's UID, so the values don't carry over when the field is replaced
    expect($payload->values['settings']['settingOverrides'] ?? null)->toBe(['button-variant-uid' => ['defaultValue' => 'text']]);
});

describe('layout element settings requests', function () {
    beforeEach(function () {
        actingAs(User::find()->one());

        foreach (['buttonVariant' => 'Button Variant', 'size' => 'Size'] as $handle => $name) {
            Fields::saveField(Fields::createField([
                'type' => Dropdown::class,
                'name' => $name,
                'handle' => $handle,
                'options' => [
                    ['label' => 'Solid', 'value' => 'solid', 'default' => true],
                    ['label' => 'Text', 'value' => 'text'],
                ],
            ]));
        }
    });

    it('saves setting overrides for the field', function () {
        $uid = Fields::getFieldByHandle('buttonVariant')->uid;
        $config = applyOverrideLayoutElementSettings('buttonVariant', ['settingOverrides' => [$uid => ['defaultValue' => 'solid']]]);

        expect($config['settingOverrides'] ?? null)->toBe(['defaultValue' => 'solid']);
    });

    it('saves setting overrides when the field chip is cleared', function () {
        $uid = Fields::getFieldByHandle('buttonVariant')->uid;
        $config = applyOverrideLayoutElementSettings(null, ['settingOverrides' => [$uid => ['defaultValue' => 'solid']]]);

        expect($config['fieldUid'])->toBe($uid)
            ->and($config['settingOverrides'] ?? null)->toBe(['defaultValue' => 'solid']);
    });

    it('saves setting overrides when the request omits the config and field ID', function (string $type) {
        $uid = Fields::getFieldByHandle('buttonVariant')->uid;
        $elementConfig = ['type' => $type, 'uid' => 'element-uid', 'fieldUid' => $uid];

        $config = postJson(action([FieldsController::class, 'applyLayoutElementSettings']), [
            'uid' => 'element-uid',
            'elementType' => Entry::class,
            'layoutConfig' => ['tabs' => [['name' => 'Content', 'uid' => 'tab-uid', 'elements' => [$elementConfig]]]],
            'settings' => ['settingOverrides' => [$uid => ['defaultValue' => 'text']]],
        ])->assertOk()->json('config');

        expect($config['settingOverrides'] ?? null)->toBe(['defaultValue' => 'text']);
    })->with([
        'custom field' => [CustomField::class],
        'custom field subclass' => [CustomFieldSubclass::class],
    ]);

    it('drops the replaced field’s setting overrides', function () {
        // Size has a Text option too, so the override would still apply if it were kept
        $config = applyOverrideLayoutElementSettings('size', [
            'settingOverrides' => [Fields::getFieldByHandle('buttonVariant')->uid => ['defaultValue' => 'text']],
        ]);

        expect($config['fieldUid'])->toBe(Fields::getFieldByHandle('size')->uid)
            ->and($config)->not->toHaveKey('settingOverrides');
    });

    it('saves setting overrides for the replacement field', function () {
        $uid = Fields::getFieldByHandle('size')->uid;
        $config = applyOverrideLayoutElementSettings('size', ['settingOverrides' => [$uid => ['defaultValue' => 'solid']]]);

        expect($config['settingOverrides'] ?? null)->toBe(['defaultValue' => 'solid']);
    });
});

class CustomFieldSubclass extends CustomField {}
