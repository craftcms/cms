<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Entry;
use craft\enums\UnitType;
use craft\fields\conditions\NumberFieldConditionRule;
use craft\fields\data\NumberData;
use craft\fields\Number;
use craft\i18n\Locale;
use craft\test\TestCase;
use craft\web\twig\SecurityPolicy;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;
use ReflectionMethod;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Unit tests for the Number field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class NumberTest extends TestCase
{
    public function testBoundsOutsideIntegerRange(): void
    {
        $field = new Number(['max' => 1.5e25, 'step' => PHP_INT_MAX]);

        self::assertSame(1.5e25, $field->max);
        self::assertSame(PHP_INT_MAX, $field->step);
    }

    public function testWholeNumbersOutsideIntegerRange(): void
    {
        $field = new Number(['min' => null, 'previewFormat' => Number::FORMAT_CURRENCY, 'previewCurrency' => 'USD']);

        self::assertSame(-2.0e25, $field->serializeValue($field->normalizeValue('-20000000000000000000000000', null), null));
        self::assertSame('$10,000,000,000,000,000,000,000,000', $field->getPreviewHtml(1e25, new Entry()));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('previewPlaceholderHtmlDataProvider')]
    public function testPreviewPlaceholderHtml(array $config): void
    {
        $field = new Number($config + ['previewFormat' => Number::FORMAT_NONE]);

        for ($i = 0; $i < 20; $i++) {
            $sample = $field->previewPlaceholderHtml(null, null);

            self::assertIsNumeric($sample);
            self::assertGreaterThanOrEqual($config['min'], (float)$sample);
            self::assertLessThanOrEqual($config['max'], (float)$sample);
            // Allow float error, since rounding to 18 decimals can change a value's last bit
            self::assertEqualsWithDelta(round((float)$sample, $config['decimals']), (float)$sample, 4 * PHP_FLOAT_EPSILON * max(1, abs((float)$sample)));
        }
    }

    public static function previewPlaceholderHtmlDataProvider(): array
    {
        return [
            'three decimals' => [['decimals' => 3, 'min' => 1, 'max' => 2]],
            'fractional min and max' => [['decimals' => 2, 'min' => 0.5, 'max' => 0.75]],
            'fractional step' => [['decimals' => 2, 'min' => 0, 'max' => 1, 'step' => 0.25]],
            'negative step' => [['decimals' => 2, 'min' => 0, 'max' => 0.5, 'step' => -1]],
            'more steps than PHP_INT_MAX' => [['decimals' => 18, 'min' => 0, 'max' => 10]],
            'max just below a step' => [['decimals' => 0, 'min' => 0, 'max' => 2999999999, 'step' => 3000000000]],
            'large bounds' => [['decimals' => 0, 'min' => 1000000000000, 'max' => 1000000000001, 'step' => 1]],
        ];
    }

    public function testSettingsThatArentNumbersAreStillCast(): void
    {
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (localized setting, as posted by the field settings form)
        $field = new Number(['min' => ['locale' => 'en-US', 'value' => '1.2.3']]);

        self::assertSame(1.2, $field->min);
    }

    #[DataProvider('previewFormatDataProvider')]
    public function testPreviewHtmlShowsValuesThatArentNumbersAsText(string $previewFormat): void
    {
        $field = new Number(['previewFormat' => $previewFormat, 'previewCurrency' => 'USD', 'decimals' => 2]);

        self::assertSame('12&lt;b&gt;kg', $field->getPreviewHtml('12<b>kg', new Entry()));
    }

    public static function previewFormatDataProvider(): array
    {
        return [
            'decimal' => [Number::FORMAT_DECIMAL],
            'currency' => [Number::FORMAT_CURRENCY],
            'unformatted' => [Number::FORMAT_NONE],
        ];
    }

    public function testPreviewPlaceholderHtmlCanSampleMax(): void
    {
        $field = new Number(['decimals' => 1, 'min' => 0.2, 'max' => 0.3, 'previewFormat' => Number::FORMAT_NONE]);
        $samples = [];

        for ($i = 0; $i < 30; $i++) {
            $samples[] = $field->previewPlaceholderHtml(null, null);
        }

        self::assertContains('0.3', $samples);
    }

    public function testUnitSettingsDefaultToAllOfTheTypesUnits(): void
    {
        $weight = ['milligram', 'gram', 'kilogram', 'ounce', 'pound'];

        self::assertSame($weight, (new Number(['unitType' => 'weight']))->units);
        self::assertSame(['pound', 'kilogram'], (new Number(['unitType' => 'weight', 'units' => ['pound', 'mile', 'kilogram']]))->units);
        // The settings form posts each unit type’s units separately
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (as posted by the field settings form)
        self::assertSame(['pound', 'gram'], (new Number(['unitType' => 'weight', 'units' => ['distance' => ['mile'], 'weight' => ['pound', 'gram']]]))->units);
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (as posted by the field settings form)
        self::assertSame($weight, (new Number(['unitType' => 'weight', 'units' => ['distance' => ['mile']]]))->units);
        self::assertSame([], (new Number(['unitType' => 'weight', 'units' => ['weight' => '']]))->units);
    }

    public function testUnitSettingsRequireAUnitWhileTheFieldShowsOne(): void
    {
        foreach ([true, false] as $showUnit) {
            $field = new Number([
                'validateHandleUniqueness' => false,
                'name' => 'Weight',
                'handle' => 'weight',
                'showUnit' => $showUnit,
                'unitType' => 'weight',
                'units' => ['weight' => ''],
            ]);

            self::assertSame(!$showUnit, $field->validate());
            self::assertSame($showUnit ? ['At least one unit must be selected.'] : [], $field->getErrors('units'));
        }
    }

    public function testGraphqlModeDefaultsToFullDataForNewFieldsOnly(): void
    {
        self::assertTrue((new Number())->fullGraphqlData);
        self::assertFalse((new Number(['id' => 1]))->fullGraphqlData);
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (as posted by the field settings form)
        self::assertTrue((new Number(['id' => 1, 'graphqlMode' => 'full']))->fullGraphqlData);
        // @phpstan-ignore mspirkovYii2.baseObjectInstantiationValidation (as posted by the field settings form)
        self::assertFalse((new Number(['graphqlMode' => 'number']))->fullGraphqlData);
    }

    #[DataProvider('unitValueDataProvider')]
    public function testValuesWithAUnitKeepItAndOthersGetTheFirstUnit(mixed $value, int|float $number, string $unit): void
    {
        $field = new Number(['showUnit' => true, 'unitType' => 'distance', 'units' => ['mile', 'kilometer'], 'decimals' => 1]);
        $normalized = $field->normalizeValue($value, null);

        self::assertInstanceOf(NumberData::class, $normalized);
        self::assertSame($number, $normalized->value);
        self::assertSame($unit, $normalized->unit);
        self::assertSame(['value' => round($number, 1), 'unit' => $unit], $field->serializeValue($normalized, null));
        self::assertEquals($normalized, $field->normalizeValue($field->serializeValue($normalized, null), null));
    }

    public static function unitValueDataProvider(): array
    {
        return [
            'submitted with a locale' => [['value' => '1.234,5', 'locale' => 'de-DE', 'unit' => 'kilometer'], 1234.5, 'kilometer'],
            'stored' => [['value' => 3, 'unit' => 'kilometer'], 3, 'kilometer'],
            'a bare number saved before the unit was shown' => [12, 12, 'mile'],
            // Read in another unit, the quantity would change
            'a unit removed from the settings' => [['value' => 3, 'unit' => 'meter'], 3, 'meter'],
            'a unit of another type' => [['value' => 3, 'unit' => 'pound'], 3, 'mile'],
        ];
    }

    public function testValuesKeepOnlyTheirNumberOnceTheFieldStopsShowingAUnit(): void
    {
        self::assertSame(3.5, (new Number())->normalizeValue(['value' => 3.5, 'unit' => 'mile'], null));
        self::assertNull((new Number(['showUnit' => true]))->normalizeValue(null, null));
    }

    public function testNumberDataFormatsTheNumberWithItsUnitForTheFormattingLocale(): void
    {
        $value = new NumberData(1234.5, 'kilogram');

        $this->withFormattingLocale('de-DE', function () use ($value): void {
            self::assertSame('1.234,5 kg', (string)$value);
            self::assertSame('1.234,50 kg', $value->format(2));
            self::assertSame('kg', $value->getUnitLabel());
            self::assertSame('Kilogramm', $value->getUnitName());
        });

        // Unit names keep their multibyte characters
        $this->withFormattingLocale('ru', function (): void {
            self::assertSame('Метр', UnitType::unitName('meter'));
        });

        $this->withFormattingLocale('en-US', function (): void {
            // All decimals are shown by default, beyond ICU’s default of six
            self::assertSame('0.0000001 m', (new NumberData(0.0000001, 'meter'))->format());
            self::assertSame('2 hr', (new NumberData(2, 'hour'))->format());
            self::assertSame('Hour', UnitType::unitName('hour'));
            self::assertSame(UnitType::Duration, (new NumberData(2, 'hour'))->getUnitType());
            // Integers too large for a float to hold exactly aren’t rounded
            self::assertSame('9,007,199,254,740,993 m', (new NumberData(9007199254740993, 'meter'))->format());
            self::assertSame('-9,223,372,036,854,775,807.0 m', (new NumberData(-9223372036854775807, 'meter'))->format(1));
        });
    }

    public function testElementValidationChecksTheNumberOfValuesWithAUnit(): void
    {
        $field = new Number(['handle' => 'weight', 'name' => 'Weight', 'showUnit' => true, 'unitType' => 'weight', 'min' => 1, 'max' => 10]);
        $errors = [];
        $element = $this->createPartialMock(Entry::class, ['getFieldValue', 'addError']);
        $element->method('getFieldValue')->willReturnCallback(fn (): mixed => $this->elementValue);
        $element->method('addError')->willReturnCallback(function (string $attribute, string $error) use (&$errors): void {
            $errors[$attribute][] = $error;
        });

        foreach ([[5, []], [11, ['Weight must be no greater than 10.']], [0.5, ['Weight must be no less than 1.']]] as [$number, $expected]) {
            $errors = [];
            $this->elementValue = new NumberData($number, 'kilogram');
            foreach ($field->getElementValidationRules() as $rule) {
                $rule[0]($element);
            }
            self::assertSame($expected !== [] ? ['field:weight' => $expected] : [], $errors);
        }
    }

    private mixed $elementValue = null;

    /**
     * @param array{0:int|null,1:bool} $saved The element’s ID, and whether its value has changed since it was saved
     */
    #[DataProvider('unselectedUnitProvider')]
    public function testElementValidationOnlyKeepsUnitsRemovedFromTheSettingsOnSavedValues(string $unit, array $saved, array $expected): void
    {
        $field = new Number(['handle' => 'distance', 'name' => 'Distance', 'showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer']]);
        $errors = [];
        $element = $this->createPartialMock(Entry::class, ['getFieldValue', 'isFieldDirty', 'addError']);
        $element->id = $saved[0];
        $element->method('getFieldValue')->willReturn(new NumberData(8, $unit));
        $element->method('isFieldDirty')->willReturn($saved[1]);
        $element->method('addError')->willReturnCallback(function (string $attribute, string $error) use (&$errors): void {
            $errors[$attribute][] = $error;
        });

        foreach ($field->getElementValidationRules() as $rule) {
            $rule[0]($element);
        }

        self::assertSame($expected !== [] ? ['field:distance' => $expected] : [], $errors);
    }

    public static function unselectedUnitProvider(): array
    {
        return [
            'a selected unit' => ['kilometer', [null, true], []],
            'a removed unit on a new element' => ['mile', [null, true], ['Distance unit is invalid.']],
            'a removed unit the value was saved with' => ['mile', [1, false], []],
            'a removed unit the saved value didn’t have' => ['mile', [999999999, true], ['Distance unit is invalid.']],
        ];
    }

    public function testInputShowsASingleUnitAsItsSuffixAndPostsIt(): void
    {
        $field = new Number(['handle' => 'weight', 'showUnit' => true, 'unitType' => 'weight', 'units' => ['kilogram'], 'suffix' => 'each']);
        $crawler = $this->withFormattingLocale('en-US', fn (): \Symfony\Component\DomCrawler\Crawler => new Crawler($field->getInputHtml(new NumberData(3, 'kilogram'), null)));

        self::assertCount(1, $crawler->filter('input[type="hidden"][name="weight[unit]"][value="kilogram"]'));
        self::assertCount(0, $crawler->filter('select'));
        self::assertStringContainsString('kg', $crawler->filter('.flex > div[aria-hidden="true"]')->text());
        self::assertStringNotContainsString('each', $crawler->text());
    }

    #[DataProvider('unitSelectDataProvider')]
    public function testInputListsSeveralUnitsBesideTheNumberWithTheValuesUnitSelected(int|float $value, ?float $step): void
    {
        $field = new Number(['name' => 'Distance', 'handle' => 'distance', 'showUnit' => true, 'unitType' => 'distance', 'units' => ['mile', 'kilometer'], 'step' => $step]);
        $crawler = $this->withFormattingLocale('en-US', fn (): \Symfony\Component\DomCrawler\Crawler => new Crawler($field->getInputHtml(new NumberData($value, 'kilometer'), null)));
        $options = $crawler->filter('select[name="distance[unit]"] option');

        self::assertSame([['mile', 'mi'], ['kilometer', 'km']], $options->each(fn (Crawler $option): array => [$option->attr('value'), $option->text()]));
        self::assertSame('kilometer', $crawler->filter('select option[selected]')->attr('value'));
        // Named after its field, so several unit menus in one form are told apart
        self::assertSame('Distance unit', $crawler->filter('select')->attr('aria-label'));
        self::assertSame((string)$value, $crawler->filter('input[name="distance[value]"]')->attr('value'));
    }

    public static function unitSelectDataProvider(): array
    {
        return [
            'formatted for the locale' => [3, null],
            // Fields with a step keep a native number input
            'raw' => [2.5, 0.5],
        ];
    }

    public function testElementIndexPreviewsShowTheUnitInPlaceOfTheSuffix(): void
    {
        $field = new Number(['showUnit' => true, 'units' => ['kilometer', 'mile'], 'suffix' => 'each', 'decimals' => 1]);

        $this->withFormattingLocale('en-US', function () use ($field): void {
            self::assertSame("1,234.5\u{00A0}mi", $field->getPreviewHtml(new NumberData(1234.5, 'mile'), new Entry()));
            self::assertStringEndsWith("\u{00A0}km", $field->previewPlaceholderHtml(null, null));
        });
    }

    #[DataProvider('graphqlDataProvider')]
    public function testGraphqlReturnsTheNumberAndUnitInFullDataModeAndOnlyTheNumberOtherwise(bool $fullGraphqlData, string $query, mixed $expected): void
    {
        $field = new Number(['handle' => 'distance', 'showUnit' => true, 'units' => ['mile'], 'fullGraphqlData' => $fullGraphqlData]);
        $type = $field->getContentGqlType();
        $source = new class() {
            public function getFieldValue(string $handle): NumberData
            {
                return new NumberData(26.2, 'mile');
            }
        };
        $schema = new Schema([
            'query' => new ObjectType([
                'name' => 'Query',
                'fields' => [
                    'distance' => is_array($type) ? $type : ['type' => $type, 'resolve' => fn ($root) => $root->getFieldValue('distance')],
                ],
            ]),
        ]);

        $result = $this->withFormattingLocale('en-US', fn (): array => GraphQL::executeQuery($schema, $query, $source)->toArray());

        self::assertSame(['data' => ['distance' => $expected]], $result);
    }

    public static function graphqlDataProvider(): array
    {
        return [
            'full data' => [true, '{ distance { value unit unitLabel unitName unitType formatted(decimals: 2) } }', [
                'value' => 26.2, 'unit' => 'mile', 'unitLabel' => 'mi', 'unitName' => 'Mile', 'unitType' => 'distance', 'formatted' => '26.20 mi',
            ]],
            'number only' => [false, '{ distance }', 26.2],
        ];
    }

    public function testGraphqlMutationsTakeTheUnitInFullDataMode(): void
    {
        self::assertSame('NumberDataInput', (new Number(['showUnit' => true]))->getContentGqlMutationArgumentType()['type']->name);
        self::assertSame('Number', (new Number(['showUnit' => true, 'fullGraphqlData' => false]))->getContentGqlMutationArgumentType()['type']->name);
        self::assertSame('Number', (new Number())->getContentGqlMutationArgumentType()['type']->name);
    }

    public function testInputStillListsAUnitRemovedFromTheSettingsForValuesThatHaveIt(): void
    {
        $field = new Number(['name' => 'Distance', 'handle' => 'distance', 'showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer']]);
        $crawler = $this->withFormattingLocale('en-US', fn (): Crawler => new Crawler($field->getInputHtml(new NumberData(10, 'mile'), null)));

        self::assertSame(['kilometer', 'mile'], $crawler->filter('select[name="distance[unit]"] option')->each(fn (Crawler $option): ?string => $option->attr('value')));
        self::assertSame('mile', $crawler->filter('select option[selected]')->attr('value'));
    }

    public function testInputSchemaTakesABareNumberOrANumberWithOneOfTheFieldsUnits(): void
    {
        $field = new Number(['showUnit' => true, 'units' => ['kilometer', 'mile']]);
        $schema = $field->getInputSchema();

        self::assertSame(['number', 'object'], $schema['type']);
        self::assertSame(['kilometer', 'mile'], $schema['properties']['unit']['enum']);
        // MCP reads it from here for values nested in other fields, such as Matrix entries
        self::assertSame($schema, $field->getContentGqlMutationArgumentType()['inputSchema']);
        self::assertSame(['type' => 'number'], (new Number())->getInputSchema());
    }

    public function testOnlyAMissingValueGetsTheDefault(): void
    {
        foreach ([false, true] as $showUnit) {
            $field = new Number(['defaultValue' => 5, 'showUnit' => $showUnit, 'units' => ['mile']]);
            $default = $field->normalizeValue(null, null);

            self::assertSame(5, $showUnit ? $default->value : $default);
            // A value cleared in a form is posted with its locale
            self::assertNull($field->normalizeValue(['value' => null, 'locale' => 'en-US'] + ($showUnit ? ['unit' => 'mile'] : []), null));
        }
    }

    public function testDecimalPlacesAreLimitedToTheOnesNumberFieldsStore(): void
    {
        $this->withFormattingLocale('en-US', function (): void {
            self::assertSame('1 m', (new NumberData(1.25, 'meter'))->format(-1));
            self::assertSame('1.2500000000000000 m', (new NumberData(1.25, 'meter'))->format(PHP_INT_MAX));
        });
    }

    public function testSandboxedTemplatesCanReadAValuesUnitType(): void
    {
        $policy = new SecurityPolicy();
        $value = new NumberData(3, 'mile');

        $policy->checkMethodAllowed($value, 'getUnitType');
        $policy->checkPropertyAllowed($value->getUnitType(), 'value');
        $this->addToAssertionCount(1);
    }

    public function testInputThatIsntANumberKeepsItsUnitUntilItsCorrected(): void
    {
        $field = new Number(['handle' => 'distance', 'showUnit' => true, 'units' => ['mile', 'kilometer']]);
        $value = $field->normalizeValue(['value' => '1.2.3', 'locale' => 'en-US', 'unit' => 'kilometer'], null);
        $crawler = $this->withFormattingLocale('en-US', fn (): \Symfony\Component\DomCrawler\Crawler => new Crawler($field->getInputHtml($value, null)));

        self::assertSame(['value' => '1.2.3', 'unit' => 'kilometer'], $value);
        self::assertSame('1.2.3', $crawler->filter('input[name="distance[value]"]')->attr('value'));
        self::assertSame('kilometer', $crawler->filter('select option[selected]')->attr('value'));
    }

    public function testSearchIndexesTheNumberNotItsFormattedText(): void
    {
        $field = new Number(['showUnit' => true, 'units' => ['kilometer']]);

        $this->withFormattingLocale('en-US', function () use ($field): void {
            self::assertStringContainsString('1234', $field->getSearchKeywords(new NumberData(1234, 'kilometer'), new Entry()));
        });
    }

    #[DataProvider('conditionDataProvider')]
    public function testConditionsCompareTheNumberOfValuesWithAUnit(string $operator, string $value, bool $expected): void
    {
        $rule = new NumberFieldConditionRule(['operator' => $operator, 'value' => $value]);
        $match = new ReflectionMethod($rule, 'matchFieldValue');

        self::assertSame($expected, $match->invoke($rule, new NumberData(5, 'kilometer')));
    }

    public static function conditionDataProvider(): array
    {
        return [
            ['=', '5', true],
            ['=', '6', false],
            ['>', '4', true],
            ['<', '5', false],
        ];
    }

    /**
     * Runs a callback with another formatting locale.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withFormattingLocale(string $locale, callable $callback): mixed
    {
        $original = Craft::$app->getFormattingLocale();
        $originalFormatter = Craft::$app->getFormatter();
        Craft::$app->set('formattingLocale', new Locale($locale));
        Craft::$app->set('formatter', Craft::$app->getFormattingLocale()->getFormatter());

        try {
            return $callback();
        } finally {
            Craft::$app->set('formattingLocale', $original);
            Craft::$app->set('formatter', $originalFormatter);
        }
    }
}
