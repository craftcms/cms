<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fieldlayoutelements;

use Codeception\Attribute\DataProvider;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\BaseOptionsField;
use craft\fields\ButtonGroup;
use craft\fields\Checkboxes;
use craft\fields\Dropdown;
use craft\fields\MultiSelect;
use craft\fields\PlainText;
use craft\fields\RadioButtons;
use craft\test\TestCase;
use ReflectionMethod;

/**
 * Tests field setting overrides from field layouts.
 */
class CustomFieldSettingOverridesTest extends TestCase
{
    /**
     * @param class-string<BaseOptionsField> $class
     */
    #[DataProvider('defaultValueDataProvider')]
    public function testDefaultValue(string $class, ?string $expected, ?string $override): void
    {
        $field = $this->optionsField($class);
        $instance = $this->optionsInstance($this->layoutElement($field, $override));

        self::assertSame($expected, $instance->getDefaultValue());
        self::assertSame($expected, $instance->normalizeValue(null, $this->entry(true))->value);
        // The global field and the instance's settings are untouched
        self::assertSame('solid', $field->getDefaultValue());
        self::assertSame($field->getSettings(), $instance->getSettings());
    }

    public static function defaultValueDataProvider(): array
    {
        $data = [];
        foreach ([Dropdown::class, RadioButtons::class, ButtonGroup::class] as $class) {
            $data["$class: no override"] = [$class, 'solid', null];
            $data["$class: use field default"] = [$class, 'solid', ''];
            $data["$class: override"] = [$class, 'text', 'text'];
            $data["$class: numeric value"] = [$class, '10', '10'];
            $data["$class: blank option"] = [$class, '', '__blank__'];
            $data["$class: removed option"] = [$class, 'solid', 'gone'];
        }
        return $data;
    }

    /**
     * @param class-string<BaseOptionsField> $class
     */
    #[DataProvider('multiFieldDataProvider')]
    public function testMultiFieldsIgnoreOverride(string $class): void
    {
        $instance = $this->optionsInstance($this->layoutElement($this->optionsField($class), 'text'));

        self::assertSame(['solid'], $instance->getDefaultValue());
        self::assertNull($instance->getSettingOverridesHtml([]));
    }

    public static function multiFieldDataProvider(): array
    {
        return [
            [Checkboxes::class],
            [MultiSelect::class],
        ];
    }

    public function testOtherFieldTypesIgnoreOverride(): void
    {
        $instance = $this->layoutElement($this->plainTextField(), 'text')->getField();

        self::assertNull($instance->normalizeValue(null, $this->entry(true)));
        self::assertNull($instance->getSettingOverridesHtml([]));
    }

    public function testOverrideOptions(): void
    {
        $instance = $this->layoutElement($this->optionsField(Dropdown::class), 'text')->getField();

        self::assertSame([
            ['', 'Use field default (Solid)'],
            ['__blank__', 'None'],
            ['solid', 'Solid'],
            ['text', 'Text'],
            ['10', 'Ten'],
        ], $this->selectOptions($instance->getSettingOverridesHtml(['defaultValue' => 'text'])));
    }

    public function testOverrideOptionsWithoutFieldDefault(): void
    {
        $field = new Dropdown(['options' => [
            ['label' => 'Solid', 'value' => 'solid'],
        ]]);

        self::assertSame([
            ['', 'Use field default'],
            ['solid', 'Solid'],
        ], $this->selectOptions($field->getSettingOverridesHtml([])));
    }

    public function testIconOnlyOptionsAreLabeledByValue(): void
    {
        $field = new ButtonGroup(['options' => [
            ['label' => '', 'value' => 'left', 'icon' => 'align-left', 'default' => true],
        ]]);

        self::assertSame([
            ['', 'Use field default (left)'],
            ['left', 'left'],
        ], $this->selectOptions($field->getSettingOverridesHtml([])));
    }

    public function testOverrideIsSelected(): void
    {
        $html = $this->optionsField(Dropdown::class)->getSettingOverridesHtml(['defaultValue' => 'text']);

        self::assertMatchesRegularExpression('/<option value="text" selected>/', $html);
    }

    /**
     * @param class-string<BaseOptionsField>|class-string<PlainText> $class
     */
    #[DataProvider('indicatorDataProvider')]
    public function testIndicatorOnlyReportsEffectiveOverrides(bool $expected, string $class, ?string $override): void
    {
        $field = $class === PlainText::class ? $this->plainTextField() : $this->optionsField($class);
        $layoutElement = $this->layoutElement($field, $override);
        $indicators = (new ReflectionMethod($layoutElement, 'selectorIndicators'))->invoke($layoutElement);
        $labels = array_column(array_filter($indicators, fn (array $indicator): bool => $indicator['icon'] === 'pencil'), 'label');

        self::assertSame($expected ? ['This field’s default value has been overridden.'] : [], $labels);
    }

    public static function indicatorDataProvider(): array
    {
        return [
            'override' => [true, Dropdown::class, 'text'],
            'blank option' => [true, Dropdown::class, '__blank__'],
            'no override' => [false, Dropdown::class, null],
            'removed option' => [false, Dropdown::class, 'gone'],
            'multi-select field' => [false, Checkboxes::class, 'text'],
            'other field type' => [false, PlainText::class, 'text'],
        ];
    }

    public function testIndicatorCombinesOverrides(): void
    {
        $layoutElement = new CustomField($this->optionsField(Dropdown::class), [
            'label' => 'Variant',
            'settingOverrides' => ['defaultValue' => 'text'],
        ]);
        $indicators = (new ReflectionMethod($layoutElement, 'selectorIndicators'))->invoke($layoutElement);

        self::assertSame('This field’s name and default value have been overridden.', $indicators[0]['label']);
    }

    public function testInstancesAreIndependent(): void
    {
        $field = $this->optionsField(Dropdown::class);
        $a = $this->layoutElement($field, 'text');
        $b = $this->layoutElement($field, '10');

        self::assertSame('text', $this->optionsInstance($a)->getDefaultValue());
        self::assertSame('10', $this->optionsInstance($b)->getDefaultValue());
        // An instance's field doesn't carry its override over to another layout element
        self::assertSame('solid', $this->optionsInstance($this->layoutElement($a->getField(), null))->getDefaultValue());
    }

    public function testExistingContentIsUnaffected(): void
    {
        $instance = $this->layoutElement($this->optionsField(Dropdown::class), 'text')->getField();

        self::assertSame('', $instance->normalizeValue(null, $this->entry(false))->value);
        self::assertSame('solid', $instance->normalizeValue('solid', $this->entry(false))->value);
        self::assertSame('solid', $instance->normalizeValue('solid', $this->entry(true))->value);
    }

    public function testSettingOverridesCanChangeAfterFieldIsSet(): void
    {
        $layoutElement = $this->layoutElement($this->optionsField(Dropdown::class), 'text');
        $layoutElement->setSettingOverrides(['defaultValue' => '10']);

        self::assertSame('10', $this->optionsInstance($layoutElement)->getDefaultValue());
    }

    #[DataProvider('configDataProvider')]
    public function testConfig(?array $expected, ?array $overrides): void
    {
        $config = (new CustomField($this->optionsField(Dropdown::class), ['settingOverrides' => $overrides]))->toArray();

        self::assertSame($expected, $config['settingOverrides'] ?? null);
    }

    public static function configDataProvider(): array
    {
        return [
            'override' => [['defaultValue' => 'text'], ['defaultValue' => 'text']],
            'use field default' => [null, ['defaultValue' => '']],
            'reset after swapping fields' => [null, ['']],
            'none' => [null, null],
        ];
    }

    /**
     * @param class-string<BaseOptionsField> $class
     */
    private function optionsField(string $class): BaseOptionsField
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

    private function plainTextField(): PlainText
    {
        return new PlainText(['name' => 'Text', 'handle' => 'text', 'uid' => 'text-uid']);
    }

    private function layoutElement(FieldInterface $field, ?string $defaultValue): CustomField
    {
        return new CustomField($field, [
            'settingOverrides' => ['defaultValue' => $defaultValue],
        ]);
    }

    private function optionsInstance(CustomField $layoutElement): BaseOptionsField
    {
        $field = $layoutElement->getField();
        self::assertInstanceOf(BaseOptionsField::class, $field);
        return $field;
    }

    /**
     * @return array<array{string,string}> The value and label of each option in the select
     */
    private function selectOptions(string $html): array
    {
        preg_match_all('/<option value="([^"]*)"[^>]*>([^<]*)<\/option>/', $html, $matches, PREG_SET_ORDER);
        return array_map(fn (array $match): array => [$match[1], $match[2]], $matches);
    }

    private function entry(bool $fresh): Entry
    {
        $entry = new Entry();
        $entry->siteSettingsId = 1;
        $entry->setIsFresh($fresh);
        return $entry;
    }
}
