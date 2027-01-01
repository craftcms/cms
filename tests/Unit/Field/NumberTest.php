<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Conditions\NumberFieldConditionRule;
use CraftCms\Cms\Field\Data\NumberData;
use CraftCms\Cms\Field\Enums\UnitType;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Twig\SecurityPolicy;
use CraftCms\Cms\Ui\Controls\Number as NumberControl;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;
use Symfony\Component\DomCrawler\Crawler;

test('number settings retain bounds outside the integer range', function () {
    $field = new Number(['max' => 1.5e25, 'step' => PHP_INT_MAX]);

    expect($field->max)->toBe(1.5e25)
        ->and($field->step)->toBe(PHP_INT_MAX);
});

test('getPreviewHtml returns unformatted numbers as strings', function (int|float $value, string $expected) {
    $field = new Number(['previewFormat' => Number::FORMAT_NONE]);

    expect($field->getPreviewHtml($value, new Entry))->toBe($expected);
})->with([
    'int' => [1889, '1889'],
    'float' => [1.5, '1.5'],
]);

test('getPreviewHtml shows values that aren’t numbers as text', function (string $previewFormat) {
    $field = new Number(['previewFormat' => $previewFormat, 'previewCurrency' => 'USD', 'decimals' => 2]);

    expect($field->getPreviewHtml('12<b>kg', new Entry))->toBe('12&lt;b&gt;kg');
})->with([
    'decimal' => [Number::FORMAT_DECIMAL],
    'currency' => [Number::FORMAT_CURRENCY],
    'unformatted' => [Number::FORMAT_NONE],
]);

test('the control shows the prefix and suffix', function () {
    $props = new Number(['prefix' => '€', 'suffix' => 'kg'])->uiControl(new FieldContext('weight'))->props();

    expect($props['prefix'])->toBe('€')
        ->and($props['suffix'])->toBe('kg');
});

test('the control shows the value formatted for the formatting locale, and reads it back', function (array $config, int|float $value, string $locale, string $expected) {
    $field = new Number($config);

    $html = I18N::withLocale('en-US', $locale, function () use ($field, $value) {
        $payload = app(UiResolver::class)->resolve(
            Ui::make([UiField::make()->control($field->uiControl(new FieldContext('number', $value)))]),
            new UiContext(namespace: 'fields'),
        );

        return app(UiHtmlRenderer::class)->render($payload);
    });
    $crawler = new Crawler($html);
    $input = $crawler->filter('input[type="text"][name="fields[number][value]"]');

    expect($input->attr('value'))->toBe($expected)
        ->and($crawler->filter("input[type=\"hidden\"][name=\"fields[number][locale]\"][value=\"$locale\"]"))->toHaveCount(1)
        ->and($field->normalizeValue(['value' => $expected, 'locale' => $locale], null))->toBe($value);
})->with([
    'grouped integer' => [[], 104233, 'en-US', '104,233'],
    'zero padded to the decimals' => [['decimals' => 2], 0, 'en-US', '0.00'],
    'German separators' => [['decimals' => 2], 1234.5, 'de-DE', '1.234,50'],
    'Swedish minus sign' => [['decimals' => 2, 'min' => null], -1234.5, 'sv-SE', "\u{2212}1\u{00A0}234,50"],
    'Arabic digits' => [['decimals' => 2], 1234.5, 'ar-EG', "\u{0661}\u{066C}\u{0662}\u{0663}\u{0664}\u{066B}\u{0665}\u{0660}"],
    'unformatted, with the locale’s decimal symbol' => [['decimals' => 2, 'previewFormat' => Number::FORMAT_NONE], 1234.5, 'de-DE', '1234,50'],
]);

test('the control keeps a native number input when the field has a step', function () {
    $props = I18N::withLocale('en-US', 'de-DE', fn () => new Number(['step' => 0.5, 'decimals' => 1])
        ->uiControl(new FieldContext('number', 1234.5))
        ->props());

    expect($props['inputType'])->toBe('number')
        ->and($props)->not->toHaveKey('locale');
});

test('the control posts a bare number without a locale, as a raw number', function () {
    $html = I18N::withLocale('en-US', 'de-DE', function () {
        $payload = app(UiResolver::class)->resolve(
            Ui::make([UiField::make()->control(new Number(['decimals' => 1])->uiControl(new FieldContext('number', 1)))]),
            new UiContext(namespace: 'fields', values: ['fields' => ['number' => 1234.5]]),
        );

        return app(UiHtmlRenderer::class)->render($payload);
    });
    $crawler = new Crawler($html);

    expect($crawler->filter('input[name="fields[number]"]')->attr('value'))->toBe('1234.5')
        ->and($crawler->filter('input[name="fields[number][locale]"]'))->toHaveCount(0);
});

test('previewPlaceholderHtml samples a stepped value between min and max', function (array $config) {
    $field = new Number($config + ['previewFormat' => Number::FORMAT_NONE]);

    for ($i = 0; $i < 50; $i++) {
        $sample = $field->previewPlaceholderHtml(null, null);

        expect($sample)->toBeNumeric()
            ->and((float) $sample)->toBeGreaterThanOrEqual($config['min'])
            ->and((float) $sample)->toBeLessThanOrEqual($config['max'])
            // Allow float error, since rounding to 18 decimals can change a value's last bit
            ->and((float) $sample)->toEqualWithDelta(round((float) $sample, $config['decimals']), 4 * PHP_FLOAT_EPSILON * max(1, abs((float) $sample)));
    }
})->with([
    'three decimals' => [['decimals' => 3, 'min' => 1, 'max' => 2]],
    'fractional min and max' => [['decimals' => 2, 'min' => 0.5, 'max' => 0.75]],
    'fractional step' => [['decimals' => 2, 'min' => 0, 'max' => 1, 'step' => 0.25]],
    'negative step' => [['decimals' => 2, 'min' => 0, 'max' => 0.5, 'step' => -1]],
    'more steps than PHP_INT_MAX' => [['decimals' => 18, 'min' => 0, 'max' => 10]],
    'max just below a step' => [['decimals' => 0, 'min' => 0, 'max' => 2999999999, 'step' => 3000000000]],
    'large bounds' => [['decimals' => 0, 'min' => 1000000000000, 'max' => 1000000000001, 'step' => 1]],
]);

test('previewPlaceholderHtml counts steps from min and can sample max', function () {
    $field = new Number(['decimals' => 1, 'min' => 0.2, 'max' => 0.3, 'previewFormat' => Number::FORMAT_NONE]);
    $samples = [];

    for ($i = 0; $i < 50; $i++) {
        $samples[] = $field->previewPlaceholderHtml(null, null);
    }

    expect(array_values(array_unique($samples)))->toEqualCanonicalizing(['0.2', '0.3']);
});

test('unit settings select all of the unit type’s units by default, and read the posted units of the chosen type', function () {
    expect(new Number(['unitType' => 'weight'])->units)->toBe(['milligram', 'gram', 'kilogram', 'ounce', 'pound'])
        ->and(new Number(['unitType' => 'weight', 'units' => ['pound', 'mile', 'kilogram']])->units)->toBe(['pound', 'kilogram'])
        // The settings form posts each unit type’s units separately
        ->and(new Number(['unitType' => 'weight', 'units' => ['distance' => ['mile'], 'weight' => ['pound', 'gram']]])->units)->toBe(['pound', 'gram'])
        ->and(new Number(['unitType' => 'weight', 'units' => ['distance' => ['mile']]])->units)->toBe(['milligram', 'gram', 'kilogram', 'ounce', 'pound'])
        ->and(new Number(['unitType' => 'weight', 'units' => ['weight' => '']])->units)->toBe([]);
});

test('unit settings keep their saved values while the field doesn’t show a unit', function () {
    app()->instance(GqlSettings::class, new GqlSettings(['enabled' => true]));
    $context = new UiContext(namespace: 'settings');
    $field = new Number(['showUnit' => false, 'unitType' => 'weight', 'units' => ['pound'], 'fullGraphqlData' => false]);
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    // Turning Show Unit on refreshes the settings from these values, which would otherwise fall back to the defaults
    expect($payload->values['settings']['unitType'])->toBe('weight')
        ->and($payload->values['settings']['units']['weight'])->toBe(['pound'])
        ->and($payload->values['settings']['graphqlMode'])->toBe('number')
        ->and($crawler->filter('[name="settings[unitType]"]')->closest('[hidden]'))->not->toBeNull()
        // A hidden required field would keep the settings from saving
        ->and($crawler->filter('craft-checkbox-select[name="settings[units][weight]"]')->attr('required'))->toBeNull();
});

test('unit settings require a unit while the field shows one', function (bool $showUnit) {
    $field = new Number(['validateHandleUniqueness' => false, 'name' => 'Weight', 'handle' => 'weight', 'showUnit' => $showUnit, 'unitType' => 'weight', 'units' => ['weight' => '']]);

    // The error is shown beside the unit type’s own setting
    expect($field->validate())->toBe(! $showUnit)
        ->and($field->errors()->get('units.weight'))->toBe($showUnit ? ['At least one unit must be selected.'] : []);
})->with([true, false]);

test('the GraphQL mode defaults to full data for new fields only', function () {
    expect(new Number()->fullGraphqlData)->toBeTrue()
        ->and(new Number(['id' => 1])->fullGraphqlData)->toBeFalse()
        ->and(new Number(['id' => 1, 'graphqlMode' => 'full'])->fullGraphqlData)->toBeTrue()
        ->and(new Number(['graphqlMode' => 'number'])->fullGraphqlData)->toBeFalse();
});

test('values with a unit keep it, and others get the first unit', function (mixed $value, int|float $number, string $unit) {
    $field = new Number(['showUnit' => true, 'unitType' => 'distance', 'units' => ['mile', 'kilometer'], 'decimals' => 1]);
    $normalized = $field->normalizeValue($value, null);

    expect($normalized)->toBeInstanceOf(NumberData::class)
        ->and($normalized->value)->toBe($number)
        ->and($normalized->unit)->toBe($unit)
        ->and($field->serializeValue($normalized, null))->toBe(['value' => round($number, 1), 'unit' => $unit])
        ->and($field->normalizeValue($field->serializeValue($normalized, null), null))->toEqual($normalized);
})->with([
    'submitted with a locale' => [['value' => '1.234,5', 'locale' => 'de-DE', 'unit' => 'kilometer'], 1234.5, 'kilometer'],
    'stored' => [['value' => 3, 'unit' => 'kilometer'], 3, 'kilometer'],
    'a bare number saved before the unit was shown' => [12, 12, 'mile'],
    // Read in another unit, the quantity would change
    'a unit removed from the settings' => [['value' => 3, 'unit' => 'meter'], 3, 'meter'],
    'a unit of another type' => [['value' => 3, 'unit' => 'pound'], 3, 'mile'],
]);

test('values keep only their number once the field stops showing a unit', function () {
    expect(new Number()->normalizeValue(['value' => 3.5, 'unit' => 'mile'], null))->toBe(3.5)
        ->and(new Number(['showUnit' => true])->normalizeValue(null, null))->toBeNull();
});

test('NumberData formats the number with its unit for the formatting locale', function () {
    $value = new NumberData(1234.5, 'kilogram');

    I18N::withLocale('en-US', 'de-DE', function () use ($value) {
        expect((string) $value)->toBe('1.234,5 kg')
            ->and($value->format(2))->toBe('1.234,50 kg')
            ->and($value->getUnitLabel())->toBe('kg')
            ->and($value->getUnitName())->toBe('Kilogramm');
    });

    // Unit names keep their multibyte characters
    I18N::withLocale('en-US', 'ru', function () {
        expect(UnitType::unitName('meter'))->toBe('Метр');
    });

    I18N::withLocale('en-US', 'en-US', function () {
        // All decimals are shown by default, beyond ICU's default of six
        expect(new NumberData(0.0000001, 'meter')->format())->toBe('0.0000001 m')
            ->and(new NumberData(2, 'hour')->format())->toBe('2 hr')
            ->and(UnitType::unitName('hour'))->toBe('Hour')
            ->and(new NumberData(2, 'hour')->getUnitType())->toBe(UnitType::Duration)
            // Integers too large for a float to hold exactly aren't rounded
            ->and(new NumberData(9007199254740993, 'meter')->format())->toBe('9,007,199,254,740,993 m')
            ->and(new NumberData(-9223372036854775807, 'meter')->format(1))->toBe('-9,223,372,036,854,775,807.0 m');
    });
});

test('the control shows a single unit as its suffix and posts it', function () {
    $field = new Number(['showUnit' => true, 'unitType' => 'weight', 'units' => ['kilogram'], 'suffix' => 'each']);
    $control = $field->uiControl(new FieldContext('weight', new NumberData(3, 'kilogram')));
    $html = I18N::withLocale('en-US', 'en-US', fn () => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(
        Ui::make([UiField::make()->control($control)]),
        new UiContext(namespace: 'fields'),
    )));
    $crawler = new Crawler($html);

    expect($control->props()['suffix'])->toBe('kg')
        ->and($crawler->filter('input[type="hidden"][name="fields[weight][unit]"][value="kilogram"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-select'))->toHaveCount(0)
        // The input, not a hidden input, takes the field's input slot, so it keeps the field's label and instructions
        ->and($crawler->filter('craft-field > [slot="input"]')->nodeName())->toBe('craft-input');
});

test('the control lists several units beside the number, with the value’s unit selected', function (int|float $value, string $selected, string $numberName) {
    $field = new Number(['name' => 'Distance', 'showUnit' => true, 'unitType' => 'distance', 'units' => ['mile', 'kilometer'], 'step' => $value === 3 ? null : 0.5]);
    $html = I18N::withLocale('en-US', 'en-US', fn () => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(
        Ui::make([UiField::make()->control($field->uiControl(new FieldContext('distance', new NumberData($value, $selected))))]),
        new UiContext(namespace: 'fields'),
    )));
    $crawler = new Crawler($html);
    $options = $crawler->filter('craft-select select[name="fields[distance][unit]"] option');

    expect($options->each(fn (Crawler $option) => [$option->attr('value'), $option->text()]))->toBe([['mile', 'mi'], ['kilometer', 'km']])
        ->and($crawler->filter('craft-select option[selected]')->attr('value'))->toBe($selected)
        ->and($crawler->filter("input[name=\"$numberName\"]")->attr('value'))->toBe((string) $value)
        // The select sits in the field's suffix slot, so the input keeps the field's label and instructions
        ->and($crawler->filter('craft-field > [slot="input"]')->nodeName())->toBe('craft-input')
        ->and($crawler->filter('craft-field > craft-select[slot="suffix"]'))->toHaveCount(1)
        // Named after its field, so several unit menus in one form are told apart
        ->and($crawler->filter('craft-select')->attr('label'))->toBe('Distance unit');
})->with([
    'formatted for the locale' => [3, 'kilometer', 'fields[distance][value]'],
    // Fields with a step keep a native number input
    'raw' => [2.5, 'kilometer', 'fields[distance][value]'],
]);

test('the control still lists a unit removed from the settings for values that have it', function () {
    $field = new Number(['name' => 'Distance', 'showUnit' => true, 'unitType' => 'distance', 'units' => ['kilometer']]);
    $html = I18N::withLocale('en-US', 'en-US', fn () => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(
        Ui::make([UiField::make()->control($field->uiControl(new FieldContext('distance', new NumberData(10, 'mile'))))]),
        new UiContext(namespace: 'fields'),
    )));
    $crawler = new Crawler($html);

    expect($crawler->filter('craft-select option')->each(fn (Crawler $option) => $option->attr('value')))->toBe(['kilometer', 'mile'])
        ->and($crawler->filter('craft-select option[selected]')->attr('value'))->toBe('mile');
});

test('element index previews show the unit in place of the suffix', function () {
    $field = new Number(['showUnit' => true, 'units' => ['kilometer', 'mile'], 'suffix' => 'each', 'decimals' => 1]);

    I18N::withLocale('en-US', 'en-US', function () use ($field) {
        expect($field->getPreviewHtml(new NumberData(1234.5, 'mile'), new Entry))->toBe("1,234.5\u{00A0}mi")
            ->and($field->previewPlaceholderHtml(null, null))->toEndWith("\u{00A0}km");
    });
});

test('GraphQL returns the number and unit in full data mode, and only the number otherwise', function (bool $fullGraphqlData, string $query, mixed $expected) {
    $field = new Number(['handle' => 'distance', 'showUnit' => true, 'units' => ['mile'], 'fullGraphqlData' => $fullGraphqlData]);
    $type = $field->getContentGqlType();
    $source = new class
    {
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

    $result = I18N::withLocale('en-US', 'en-US', fn () => GraphQL::executeQuery($schema, $query, $source)->toArray());

    expect($result)->toBe(['data' => ['distance' => $expected]]);
})->with([
    'full data' => [true, '{ distance { value unit unitLabel unitName unitType formatted(decimals: 2) } }', [
        'value' => 26.2, 'unit' => 'mile', 'unitLabel' => 'mi', 'unitName' => 'Mile', 'unitType' => 'distance', 'formatted' => '26.20 mi',
    ]],
    'number only' => [false, '{ distance }', 26.2],
]);

test('GraphQL mutations take the unit in full data mode', function () {
    expect(new Number(['showUnit' => true])->getContentGqlMutationArgumentType()['type']->name)->toBe('NumberDataInput')
        ->and(new Number(['showUnit' => true, 'fullGraphqlData' => false])->getContentGqlMutationArgumentType()['type']->name)->toBe('Number')
        ->and(new Number()->getContentGqlMutationArgumentType()['type']->name)->toBe('Number');
});

test('the MCP input schema takes a bare number or a number with one of the field’s units', function () {
    $field = new Number(['showUnit' => true, 'units' => ['kilometer', 'mile']]);
    $schema = $field->getInputSchema();

    expect($schema['type'])->toBe(['number', 'object'])
        // MCP reads it from here for values nested in other fields, such as Matrix entries
        ->and($field->getContentGqlMutationArgumentType()['inputSchema'])->toBe($schema)
        ->and($schema['properties']['unit']['enum'])->toBe(['kilometer', 'mile'])
        ->and(new Number()->getInputSchema())->toBe(['type' => 'number']);
});

test('conditions compare the number of values with a unit', function (string $operator, string $value, bool $expected) {
    $rule = Mockery::mock(NumberFieldConditionRule::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $rule->operator = $operator;
    $rule->value = $value;

    expect(new ReflectionMethod($rule, 'matchFieldValue')->invoke($rule, new NumberData(5, 'kilometer')))->toBe($expected);
})->with([
    ['=', '5', true],
    ['=', '6', false],
    ['>', '4', true],
    ['<', '5', false],
]);

test('a raw number beside a unit is posted without the control’s locale', function () {
    $control = NumberControl::make('distance')->locale('de-DE')->units([['label' => 'mi', 'value' => 'mile'], ['label' => 'km', 'value' => 'kilometer']])->value(1234.5);
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(
        Ui::make([UiField::make()->control($control)]),
        new UiContext(namespace: 'fields'),
    )));

    expect($crawler->filter('input[name="fields[distance][value]"]')->attr('value'))->toBe('1234.5')
        ->and($crawler->filter('input[name="fields[distance][locale]"]'))->toHaveCount(0);
});

test('only a missing value gets the default, not one cleared in a form', function (bool $showUnit) {
    $field = new Number(['defaultValue' => 5, 'showUnit' => $showUnit, 'units' => ['mile']]);
    $default = $field->normalizeValue(null, null);

    expect($showUnit ? $default->value : $default)->toBe(5)
        ->and($field->normalizeValue(['value' => null, 'locale' => 'en-US'] + ($showUnit ? ['unit' => 'mile'] : []), null))->toBeNull();
})->with(['without a unit' => false, 'with a unit' => true]);

test('decimal places are limited to the ones Number fields store', function () {
    I18N::withLocale('en-US', 'en-US', function () {
        expect(new NumberData(1.25, 'meter')->format(-1))->toBe('1 m')
            ->and(new NumberData(1.25, 'meter')->format(PHP_INT_MAX))->toBe('1.2500000000000000 m');
    });
});

test('sandboxed templates can read a value’s unit and its type', function () {
    $policy = new SecurityPolicy;
    $value = new NumberData(3, 'mile');

    expect(fn () => $policy->checkMethodAllowed($value, 'getUnitType'))->not->toThrow(Throwable::class)
        ->and(fn () => $policy->checkPropertyAllowed($value->getUnitType(), 'value'))->not->toThrow(Throwable::class);
});

test('input that isn’t a number keeps its unit until it’s corrected', function () {
    $field = new Number(['handle' => 'distance', 'showUnit' => true, 'units' => ['mile', 'kilometer']]);
    $value = $field->normalizeValue(['value' => '1.2.3', 'locale' => 'en-US', 'unit' => 'kilometer'], null);
    $html = I18N::withLocale('en-US', 'en-US', fn () => app(UiHtmlRenderer::class)->render(app(UiResolver::class)->resolve(
        Ui::make([UiField::make()->control($field->uiControl(new FieldContext('distance', $value)))]),
        new UiContext(namespace: 'fields'),
    )));
    $crawler = new Crawler($html);

    expect($value)->toBe(['value' => '1.2.3', 'unit' => 'kilometer'])
        ->and($crawler->filter('input[name="fields[distance][value]"]')->attr('value'))->toBe('1.2.3')
        ->and($crawler->filter('craft-select option[selected]')->attr('value'))->toBe('kilometer');
});

test('search indexes the number, not its formatted text', function () {
    $field = new Number(['showUnit' => true, 'units' => ['kilometer']]);

    I18N::withLocale('en-US', 'en-US', function () use ($field) {
        expect($field->getSearchKeywords(new NumberData(1234, 'kilometer'), new Entry))->toContain('1234');
    });
});
