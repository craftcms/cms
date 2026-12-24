<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fieldlayoutelements;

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
 * Tests default value overrides for options field instances.
 *
 * @since 5.13.0
 */
class CustomFieldDefaultValueTest extends TestCase
{
    /**
     * @param class-string<BaseOptionsField> $class
     * @dataProvider defaultValueDataProvider
     */
    public function testDefaultValue(string $class, ?string $expected, ?string $override): void
    {
        $field = $this->field($class);
        $instance = (new CustomField($field, ['defaultValue' => $override]))->getField();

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
            $data["$class: override"] = [$class, 'text', 'text'];
            $data["$class: numeric value"] = [$class, '10', '10'];
            $data["$class: blank option"] = [$class, '', '__blank__'];
            $data["$class: removed option"] = [$class, 'solid', 'gone'];
        }
        return $data;
    }

    /**
     * @param class-string<BaseOptionsField> $class
     * @dataProvider multiFieldDataProvider
     */
    public function testMultiFieldsIgnoreOverride(string $class): void
    {
        $instance = (new CustomField($this->field($class), ['defaultValue' => 'text']))->getField();

        self::assertSame(['solid'], $instance->getDefaultValue());
        self::assertNull($instance->defaultValueOverrideOptions());
    }

    public static function multiFieldDataProvider(): array
    {
        return [[Checkboxes::class], [MultiSelect::class]];
    }

    public function testIconOnlyOptionsAreLabeledByValue(): void
    {
        $field = new ButtonGroup(['options' => [
            ['label' => '', 'value' => 'left', 'icon' => 'align-left', 'default' => true],
        ]]);

        self::assertSame([
            ['label' => 'Use field default (left)', 'value' => ''],
            ['label' => 'left', 'value' => 'left'],
        ], $field->defaultValueOverrideOptions());
    }

    /**
     * @param class-string<FieldInterface> $class
     * @dataProvider indicatorDataProvider
     */
    public function testIndicatorOnlyReportsEffectiveOverrides(bool $expected, string $class, ?string $override): void
    {
        $field = $class === PlainText::class
            ? new PlainText(['name' => 'Text', 'handle' => 'text', 'uid' => 'text-uid'])
            : $this->field($class);
        $layoutElement = new CustomField($field, ['defaultValue' => $override]);
        $indicators = (new ReflectionMethod($layoutElement, 'selectorIndicators'))->invoke($layoutElement);

        self::assertSame($expected, in_array('pencil', array_column($indicators, 'icon'), true));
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

    public function testInstancesAreIndependent(): void
    {
        $field = $this->field(Dropdown::class);
        $a = new CustomField($field, ['defaultValue' => 'text']);
        $b = new CustomField($field, ['defaultValue' => '10']);

        self::assertSame('text', $a->getField()->getDefaultValue());
        self::assertSame('10', $b->getField()->getDefaultValue());
    }

    public function testExistingContentIsUnaffected(): void
    {
        $instance = (new CustomField($this->field(Dropdown::class), ['defaultValue' => 'text']))->getField();

        self::assertSame('', $instance->normalizeValue(null, $this->entry(false))->value);
        self::assertSame('solid', $instance->normalizeValue('solid', $this->entry(false))->value);
        self::assertSame('solid', $instance->normalizeValue('solid', $this->entry(true))->value);
    }

    public function testConfigRoundTrip(): void
    {
        $config = (new CustomField($this->field(Dropdown::class), ['defaultValue' => 'text']))->toArray();
        self::assertSame('text', $config['defaultValue']);

        $config = (new CustomField($this->field(Dropdown::class), ['defaultValue' => null]))->toArray();
        self::assertNull($config['defaultValue']);
    }

    public function testOtherFieldTypesIgnoreOverride(): void
    {
        $field = new PlainText(['name' => 'Text', 'handle' => 'text', 'uid' => 'text-uid']);
        $instance = (new CustomField($field, ['defaultValue' => 'text']))->getField();

        self::assertNull($instance->normalizeValue(null, $this->entry(true)));
    }

    public function testOverrideOptions(): void
    {
        $instance = (new CustomField($this->field(Dropdown::class), ['defaultValue' => 'text']))->getField();

        self::assertSame([
            ['label' => 'Use field default (Solid)', 'value' => ''],
            ['label' => 'None', 'value' => '__blank__'],
            ['optgroup' => 'Variants'],
            ['label' => 'Solid', 'value' => 'solid'],
            ['label' => 'Text', 'value' => 'text'],
            ['label' => 'Ten', 'value' => '10'],
        ], $instance->defaultValueOverrideOptions());
    }

    /**
     * @param class-string<BaseOptionsField> $class
     */
    private function field(string $class): BaseOptionsField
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

    private function entry(bool $fresh): Entry
    {
        $entry = new Entry();
        $entry->siteSettingsId = 1;
        $entry->setIsFresh($fresh);
        return $entry;
    }
}
