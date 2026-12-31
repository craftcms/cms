<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\fields;

use Craft;
use craft\base\CrossSiteCopyableFieldInterface;
use craft\base\DefaultableFieldInterface;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\InlineEditableFieldInterface;
use craft\base\InputSchemaFieldInterface;
use craft\base\MergeableFieldInterface;
use craft\base\SortableFieldInterface;
use craft\elements\Entry;
use craft\enums\UnitType;
use craft\fields\conditions\NumberFieldConditionRule;
use craft\fields\data\NumberData;
use craft\gql\types\generators\NumberDataType;
use craft\gql\types\input\NumberData as NumberDataInput;
use craft\gql\types\Number as NumberType;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\Gql;
use craft\helpers\Html;
use craft\helpers\Localization;
use craft\helpers\Markdown;
use craft\helpers\Number as NumberHelper;
use craft\i18n\Locale;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Throwable;
use yii\base\DynamicModel;
use yii\base\InvalidArgumentException;
use yii\db\Schema;

/**
 * Number represents a Number field.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class Number extends Field implements
    InlineEditableFieldInterface,
    SortableFieldInterface,
    MergeableFieldInterface,
    CrossSiteCopyableFieldInterface,
    DefaultableFieldInterface,
    InputSchemaFieldInterface
{
    /**
     * @since 3.5.11
     */
    public const FORMAT_DECIMAL = 'decimal';
    /**
     * @since 3.5.11
     */
    public const FORMAT_CURRENCY = 'currency';
    /**
     * @since 3.5.11
     */
    public const FORMAT_NONE = 'none';

    public static function displayName(): string
    {
        return Craft::t('app', 'Number');
    }

    public static function icon(): string
    {
        return 'input-numeric';
    }

    public static function phpType(): string
    {
        return sprintf('int|float|%s|null', NumberData::class);
    }

    public static function dbType(): string
    {
        if (Craft::$app->getDb()->getIsMysql()) {
            return sprintf('%s(65,16)', Schema::TYPE_DECIMAL);
        }

        return Schema::TYPE_DECIMAL;
    }

    public static function queryCondition(array $instances, mixed $value, array &$params): ?array
    {
        $valueSql = static::valueSql($instances);
        return Db::parseNumericParam($valueSql, $value, columnType: static::dbType());
    }

    /**
     * @var int|float|null The minimum allowed number
     */
    public int|null|float $min = 0;

    /**
     * @var int|float|null The maximum allowed number
     */
    public int|null|float $max = null;

    /**
     * @var int|float|null The step value for the input
     * @since 5.5.0
     */
    public int|float|null $step = null;

    /**
     * @var int The number of digits allowed after the decimal point
     */
    public int $decimals = 0;

    /**
     * @var int|null The size of the field
     */
    public ?int $size = null;

    /**
     * @var int|float|null The default value for new elements
     */
    public int|null|float $defaultValue = null;

    /**
     * @var string|null Text that should be displayed before the input
     */
    public ?string $prefix = null;

    /**
     * @var string|null Text that should be displayed after the input
     */
    public ?string $suffix = null;

    /**
     * @var self::FORMAT_DECIMAL|self::FORMAT_CURRENCY|self::FORMAT_NONE How the number should be formatted in element index views.
     * @since 3.5.11
     */
    public string $previewFormat = self::FORMAT_DECIMAL;

    /**
     * @var string|null The currency that should be used if [[$previewFormat]] is set to `currency`.
     * @since 3.5.11
     */
    public ?string $previewCurrency = null;

    /**
     * @var bool Whether authors should choose a unit along with the number.
     * @since 5.13.0
     */
    public bool $showUnit = false;

    /**
     * @var value-of<UnitType> The type of units authors can choose from, if [[$showUnit]] is enabled.
     * @since 5.13.0
     */
    public string $unitType = 'distance';

    /**
     * @var string[] The CLDR names of the units authors can choose from, in the order they should be listed.
     * The first one is selected by default.
     * @since 5.13.0
     */
    public array $units = [];

    /**
     * @var bool Whether GraphQL values should be returned as objects with the unit, rather than just the number,
     * if [[$showUnit]] is enabled.
     * @since 5.13.0
     */
    public bool $fullGraphqlData = true;

    /**
     * @since 3.5.0
     */
    public function __construct($config = [])
    {
        // Config normalization
        foreach (['defaultValue', 'min', 'max', 'step'] as $name) {
            if (isset($config[$name])) {
                $config[$name] = $this->_normalizeNumber($config[$name]);
            }
        }

        $unitType = UnitType::tryFrom($config['unitType'] ?? '') ?? UnitType::Distance;
        $config['unitType'] = $unitType->value;
        $units = $config['units'] ?? null;

        // The settings form posts each unit type’s units separately
        if (is_array($units) && !array_is_list($units)) {
            $units = $units[$unitType->value] ?? null;
        }

        // Select all of the type’s units by default
        $config['units'] = match (true) {
            $units === null => $unitType->units(),
            is_array($units) => array_values(array_intersect(array_filter($units, is_string(...)), $unitType->units())),
            default => [],
        };

        if (isset($config['graphqlMode'])) {
            $config['fullGraphqlData'] = ArrayHelper::remove($config, 'graphqlMode') === 'full';
        }

        // Default fullGraphqlData to false for existing fields
        if (isset($config['id']) && !isset($config['fullGraphqlData'])) {
            $config['fullGraphqlData'] = false;
        }

        parent::__construct($config);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['min', 'max', 'step', 'defaultValue'], 'number'];
        $rules[] = [['decimals', 'size'], 'integer'];

        $rules[] = [
            ['max'],
            'compare',
            'compareAttribute' => 'min',
            'operator' => '>=',
        ];

        if (!$this->decimals) {
            $rules[] = [['defaultValue', 'min', 'max'], 'integer'];
        }

        $rules[] = [['previewFormat'], 'in', 'range' => [self::FORMAT_DECIMAL, self::FORMAT_CURRENCY, self::FORMAT_NONE]];
        $rules[] = [
            ['previewCurrency'], 'required', 'when' => fn (): bool => $this->previewFormat === self::FORMAT_CURRENCY,
        ];
        $rules[] = [['previewCurrency'], 'string', 'min' => 3, 'max' => 3, 'encoding' => '8bit'];
        $rules[] = [['showUnit'], 'boolean'];
        $rules[] = [['unitType'], 'in', 'range' => array_map(fn (UnitType $type): string => $type->value, UnitType::cases())];
        $rules[] = [
            ['units'], 'required',
            'when' => fn (): bool => $this->showUnit,
            'message' => Craft::t('app', 'At least one unit must be selected.'),
        ];

        return $rules;
    }

    public function getSettingsHtml(): ?string
    {
        return $this->settingsHtml(false);
    }

    public function getReadOnlySettingsHtml(): ?string
    {
        return $this->settingsHtml(true);
    }

    private function settingsHtml(bool $readOnly): string
    {
        return Craft::$app->getView()->renderTemplate('_components/fieldtypes/Number/settings.twig', [
            'field' => $this,
            'readOnly' => $readOnly,
            'unitTypes' => array_map(fn (UnitType $type): array => [
                'label' => $type->label(),
                'value' => $type->value,
                'units' => array_map(fn (string $unit): array => [
                    'label' => sprintf('%s (%s)', UnitType::unitName($unit), UnitType::unitLabel($unit)),
                    'value' => $unit,
                ], $type->units()),
                // Other types list all of their units, as they would be selected by default
                'values' => $type->value === $this->unitType ? $this->units : $type->units(),
            ], UnitType::cases()),
            'showGqlMode' => Craft::$app->getConfig()->getGeneral()->enableGql,
        ]);
    }

    /**
     * Returns the unit that values should have when none is chosen.
     */
    private function defaultUnit(): string
    {
        return $this->units[0] ?? UnitType::from($this->unitType)->units()[0];
    }

    /**
     * Returns whether a unit belongs to the field’s unit type, whether or not it’s still selected.
     */
    private function isUnitOfType(mixed $unit): bool
    {
        return is_string($unit) && in_array($unit, UnitType::from($this->unitType)->units(), true);
    }

    public function getDefaultValue(): int|null|float
    {
        return $this->defaultValue;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        // Only a missing value gets the default, not one cleared in a form, which is posted with its locale
        if ($value === null && isset($this->defaultValue) && $this->isFresh($element)) {
            $value = $this->defaultValue;
        }

        $unit = null;

        if ($value instanceof NumberData) {
            $unit = $value->unit;
            $value = $value->value;
        } elseif (is_array($value) && array_key_exists('value', $value)) {
            // Stored and submitted values have a `unit` key while the field shows a unit
            $unit = $value['unit'] ?? null;

            // Was this submitted with a locale ID?
            $value = isset($value['locale'], $value['value'])
                ? Localization::normalizeNumber($value['value'], $value['locale'])
                : $value['value'];
        }

        // Units removed from the settings are kept, so existing quantities aren't read in another unit
        $unit = $this->isUnitOfType($unit) ? $unit : $this->defaultUnit();

        // Keep input that isn't a number as is, so validation rejects it instead of saving what a cast makes of it.
        // With a unit, it keeps the unit too, so the author doesn’t have to choose it again.
        if (is_string($value) && $value !== '' && !is_numeric($value)) {
            return $this->showUnit ? ['value' => $value, 'unit' => $unit] : $value;
        }

        $value = $this->_normalizeNumber($value);

        if ($value === null || !$this->showUnit) {
            return $value;
        }

        return new NumberData($value, $unit);
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $normalized = $this->normalizeValue($value, $element);

        // Submitted units that aren’t the type’s are kept, so validation rejects them instead of reading the number in
        // the default unit. Stored ones fall back to it, as they can be from before the unit type changed.
        if (
            $this->showUnit &&
            is_array($value) &&
            is_string($value['unit'] ?? null) &&
            $value['unit'] !== '' &&
            !$this->isUnitOfType($value['unit']) &&
            $normalized !== null
        ) {
            return ['value' => $this->splitUnit($normalized)[0], 'unit' => $value['unit']];
        }

        return $normalized;
    }

    /**
     * Splits a value into its number and unit: a [[NumberData]] object, input that isn’t a number kept with its unit,
     * or a number without one.
     *
     * @return array{0: mixed, 1: string|null}
     */
    private function splitUnit(mixed $value): array
    {
        return match (true) {
            $value instanceof NumberData => [$value->value, $value->unit],
            is_array($value) && array_key_exists('value', $value) => [$value['value'], $value['unit'] ?? null],
            default => [$value, null],
        };
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        // Index the number as is, not formatted with its unit, so searching for it finds it
        return (string)$this->splitUnit($value)[0];
    }

    private function _normalizeNumber(mixed $value): float|int|null
    {
        // Was this submitted with a locale ID?
        if (isset($value['locale'], $value['value'])) {
            $value = Localization::normalizeNumber($value['value'], $value['locale']);
        }

        if (is_string($value) && $value !== '' && !is_numeric($value)) {
            $value = (float)$value;
        }

        return is_numeric($value) ? NumberHelper::toIntOrFloat($value) : null;
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value === null) {
            return null;
        }

        [$number, $unit] = $this->splitUnit($value);

        if ($unit !== null) {
            return [
                'value' => $this->serializeValue($number, $element),
                'unit' => $unit,
            ];
        }

        // ensure we only store the selected number of decimals and that the result is the same as in v4
        // https://github.com/craftcms/cms/issues/16181
        $value = round((float)$value, $this->decimals);
        // Whole numbers outside the integer range stay floats
        return $this->decimals === 0 ? NumberHelper::toIntOrFloat($value) : $value;
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $view = Craft::$app->getView();
        $formatter = Craft::$app->getFormatter();
        $unit = null;
        [$value, $valueUnit] = $this->splitUnit($value);

        $units = [];

        if ($this->showUnit) {
            $unit = $this->isUnitOfType($valueUnit) ? $valueUnit : $this->defaultUnit();
            // A unit removed from the settings is still listed for values that have it, until the author changes it
            $units = in_array($unit, $this->units, true) ? $this->units : [...$this->units, $unit];
        }

        try {
            $formatNumber = !$this->step && !$formatter->willBeMisrepresented($value);
        } catch (InvalidArgumentException) {
            $formatNumber = false;
        }

        if ($formatNumber) {
            if ($value !== null) {
                if ($this->previewFormat !== self::FORMAT_NONE) {
                    try {
                        $value = Craft::$app->getFormatter()->asDecimal($value, $this->decimals);
                    } catch (InvalidArgumentException) {
                    }
                } elseif ($this->decimals !== 0) {
                    // Just make sure we're using the right decimal symbol
                    $decimalSeparator = Craft::$app->getFormattingLocale()->getNumberSymbol(Locale::SYMBOL_DECIMAL_SEPARATOR);
                    try {
                        $value = number_format($value, $this->decimals, $decimalSeparator, '');
                    } catch (Throwable) {
                        // NaN
                    }
                }
            } else {
                // Override the initial value being set to null by CustomField::inputHtml()
                $view->setInitialDeltaValue($this->handle, [
                    'locale' => Craft::$app->getFormattingLocale()->id,
                    'value' => '',
                ] + ($unit === null ? [] : ['unit' => $unit]));
            }
        }

        $id = $this->getInputId();
        $namespacedId = $view->namespaceInputId($id);

        $localized = $formatNumber ? 'true' : 'false';
        $js = <<<JS
(function() {
    const input = \$('#$namespacedId');
    input.on('input', () => {
        Craft.filterNumberInputVal(input, $localized);
    });
})();
JS;

        $view->registerJs($js);

        return Craft::$app->getView()->renderTemplate('_components/fieldtypes/Number/input.twig', [
            'id' => $id,
            'describedBy' => $this->describedBy,
            'field' => $this,
            'value' => $value,
            'formatNumber' => $formatNumber,
            'currencyLabel' => $this->previewFormat === self::FORMAT_CURRENCY ? $this->currencyLabel() : false,
            'units' => array_map(fn (string $unit): array => [
                'label' => UnitType::unitLabel($unit),
                'value' => $unit,
            ], $units),
            'unit' => $unit,
        ]);
    }

    private function currencyLabel(): string
    {
        return Craft::t('app', '({currencyCode}) {currencySymbol}', [
            'currencyCode' => $this->previewCurrency,
            'currencySymbol' => Craft::$app->getFormattingLocale()->getCurrencySymbol($this->previewCurrency),
        ]);
    }

    public function getElementValidationRules(): array
    {
        if (!$this->showUnit) {
            return [
                ['number', 'min' => $this->min, 'max' => $this->max],
            ];
        }

        return [
            [
                function (ElementInterface $element): void {
                    [$number, $unit] = $this->splitUnit($element->getFieldValue($this->handle));

                    // Validate the number as the field would without a unit
                    $model = new DynamicModel(['value' => $number]);
                    $model->setAttributeLabels(['value' => $this->getUiLabel()]);
                    $model->addRule('value', 'number', ['min' => $this->min, 'max' => $this->max]);

                    if (!$model->validate()) {
                        foreach ($model->getErrors('value') as $error) {
                            $element->addError("field:$this->handle", $error);
                        }
                    }

                    // Units removed from the settings are only kept on values that already have them
                    if ($unit !== null && !in_array($unit, $this->units, true) && $unit !== $this->savedUnit($element)) {
                        $element->addError("field:$this->handle", Craft::t('yii', '{attribute} is invalid.', [
                            'attribute' => Craft::t('app', '{label} unit', ['label' => $this->getUiLabel()]),
                        ]));
                    }
                },
            ],
        ];
    }

    /**
     * Returns the unit of the element’s saved value, if it has one.
     */
    private function savedUnit(ElementInterface $element): ?string
    {
        if (!$element->id) {
            return null;
        }

        if ($element->isFieldDirty($this->handle)) {
            // The saved element may be archived or trashed, whatever the element says now
            $find = fn (bool $archived): ?ElementInterface => Craft::$app->getElements()->getElementById($element->id, $element::class, $element->siteId, [
                'archived' => $archived,
                'trashed' => null,
            ]);
            $saved = ($find(false) ?? $find(true))?->getFieldValue($this->handle);
        } else {
            $saved = $element->getFieldValue($this->handle);
        }

        return $saved instanceof NumberData ? $saved->unit : null;
    }

    public function getElementConditionRuleType(): array|string|null
    {
        if ($this->decimals) {
            return [
                'class' => NumberFieldConditionRule::class,
                'step' => null,
            ];
        }

        return NumberFieldConditionRule::class;
    }

    /**
     * Values are stored with a unit while the field shows one, and read from bare numbers too, which is how they’re
     * stored otherwise.
     *
     * @return array{value: string, unit: string}
     */
    protected function dbTypeForValueSql(): array|string|null
    {
        $valueType = match (true) {
            !$this->decimals => Schema::TYPE_INTEGER,
            Craft::$app->getDb()->getIsMysql() => sprintf('%s(65,%s)', Schema::TYPE_DECIMAL, $this->decimals),
            default => Schema::TYPE_DECIMAL,
        };

        return [
            'value' => $valueType,
            'unit' => Schema::TYPE_STRING,
        ];
    }

    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if ($value === null) {
            return '';
        }

        [$value, $unit] = $this->splitUnit($value);

        $formatted = match (true) {
            // Input that isn't a number is kept as entered until it fails validation, so show it as text
            !is_numeric($value) => Html::encode((string)$value),
            $this->previewFormat === self::FORMAT_DECIMAL => Craft::$app->getFormatter()->asDecimal($value, $this->decimals),
            $this->previewFormat === self::FORMAT_CURRENCY => Craft::$app->getFormatter()->asCurrency($value, $this->previewCurrency, [], [], !$this->decimals),
            default => $value,
        };

        if ($this->prefix) {
            $formatted = Markdown::processParagraph(Html::encode($this->prefix)) . $formatted;
        }

        if ($unit !== null) {
            return $formatted . "\u{00A0}" . Html::encode(UnitType::unitLabel($unit));
        }

        if ($this->suffix && !$this->showUnit) {
            return $formatted . Markdown::processParagraph(Html::encode($this->suffix));
        }

        return $formatted;
    }

    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (!$value) {
            if (isset($this->min, $this->max)) {
                $step = $this->step > 0 ? $this->step : 10 ** -$this->decimals;
                $steps = floor(($this->max - $this->min) / $step);
                // Include max when floating-point error put it just past the last whole step
                if (abs($this->min + ($steps + 1) * $step - $this->max) <= 4 * PHP_FLOAT_EPSILON * max(abs($this->min), abs($this->max))) {
                    $steps++;
                }
                $value = $this->min + mt_rand(0, (int)min(PHP_INT_MAX, $steps)) * $step;
                $value = round($value, $this->decimals);
            } else {
                $value = 1234;
            }

            if ($this->showUnit) {
                $value = new NumberData($value, $this->defaultUnit());
            }
        }

        return $this->getPreviewHtml($value, $element ?? new Entry());
    }

    public function getContentGqlType(): Type|array
    {
        if (!$this->showUnit) {
            return NumberType::getType();
        }

        if ($this->fullGraphqlData) {
            return NumberDataType::generateType($this);
        }

        return [
            'name' => $this->handle,
            'type' => NumberType::getType(),
            'resolve' => function ($source, array $arguments, $context, ResolveInfo $resolveInfo) {
                $value = $source->getFieldValue(Gql::getFieldNameWithAlias($resolveInfo, $source, $context));
                return Gql::applyDirectives($source, $resolveInfo, $value instanceof NumberData ? $value->value : $value);
            },
        ];
    }

    /**
     * @since 3.5.0
     */
    public function getContentGqlMutationArgumentType(): Type|array
    {
        return [
            'name' => $this->handle,
            'type' => $this->showUnit && $this->fullGraphqlData ? NumberDataInput::getType() : NumberType::getType(),
            'description' => $this->instructions,
            // MCP describes values nested in other fields’ input, such as Matrix entries, with this field’s own schema
            'inputSchema' => $this->getInputSchema(),
        ];
    }

    /**
     * @since 5.12.0
     */
    public function getInputSchema(): array
    {
        if (!$this->showUnit) {
            return ['type' => 'number'];
        }

        return [
            'type' => ['number', 'object'],
            'description' => sprintf('A number in %s, the default unit, or an object with the number and its unit.', $this->defaultUnit()),
            'properties' => [
                'value' => ['type' => ['number', 'null']],
                'unit' => ['type' => 'string', 'enum' => $this->units],
            ],
            'required' => ['value'],
            'additionalProperties' => false,
        ];
    }
}
