<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Concerns\ValidatesNumberSettings;
use CraftCms\Cms\Field\Conditions\NumberFieldConditionRule;
use CraftCms\Cms\Field\Contracts\DefaultableFieldInterface;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\SortableFieldInterface;
use CraftCms\Cms\Field\Data\NumberData;
use CraftCms\Cms\Field\Enums\UnitType;
use CraftCms\Cms\Gql\GqlHelper as Gql;
use CraftCms\Cms\Gql\Settings as GqlSettings;
use CraftCms\Cms\Gql\Types\Generators\NumberDataType;
use CraftCms\Cms\Gql\Types\Input\NumberData as NumberDataInput;
use CraftCms\Cms\Gql\Types\Number as NumberType;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number as NumberControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Money\Currencies\ISOCurrencies;
use Override;

use function CraftCms\Cms\t;

/**
 * Number represents a Number field.
 *
 * @since 6.0.0
 */
class Number extends Field implements DefaultableFieldInterface, InlineEditableFieldInterface, InputSchemaFieldInterface, MergeableFieldInterface, SortableFieldInterface
{
    use ValidatesNumberSettings;

    public const string FORMAT_DECIMAL = 'decimal';

    public const string FORMAT_CURRENCY = 'currency';

    public const string FORMAT_NONE = 'none';

    #[Override]
    public static function displayName(): string
    {
        return t('Number');
    }

    #[Override]
    public static function icon(): string
    {
        return 'input-numeric';
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('int|float|\\%s|null', NumberData::class);
    }

    #[Override]
    public static function dbType(): string
    {
        if (DB::isMysql()) {
            return sprintf('%s(65,16)', Query::TYPE_DECIMAL);
        }

        return Query::TYPE_DECIMAL;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        $valueSql = self::valueSql($instances);

        $query->whereNumericParam($valueSql, $value, columnType: self::dbType());
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            UiField::make(t('Min Value'), NumberControl::make('min')->step('any')->value($this->min)),
            UiField::make(t('Max Value'), NumberControl::make('max')->step('any')->value($this->max)),
            UiField::make(t('Step Size'), NumberControl::make('step')->step('any')->value($this->step)),
            UiField::make(t('Decimal Points'), NumberControl::make('decimals')->min(0)->value($this->decimals)),
            UiField::make(t('Size'), NumberControl::make('size')->min(1)->value($this->size)),
            UiField::make(t('Default Value'), NumberControl::make('defaultValue')->step('any')->value($this->defaultValue)),
            UiField::make(t('Prefix Text'))
                ->instructions(t('Text that should be shown before the input.'))
                ->control(Text::make('prefix')->value($this->prefix)),
            UiField::make(t('Suffix Text'))
                ->instructions(t('Text that should be shown after the input.'))
                ->control(Text::make('suffix')->value($this->suffix))
                // The unit takes the suffix’s place
                ->visible(! $this->showUnit),
            UiField::make(t('Preview Format'))
                ->instructions(t('How field values will be formatted within element indexes.'))
                ->control(Choice::make('previewFormat')->options([
                    ['label' => t('As decimal numbers'), 'value' => self::FORMAT_DECIMAL],
                    ['label' => t('As currency values'), 'value' => self::FORMAT_CURRENCY],
                    ['label' => t('Unformatted'), 'value' => self::FORMAT_NONE],
                ])
                    ->value($this->previewFormat)
                    ->reactive()),
        ])
            ->when($this->previewFormat === self::FORMAT_CURRENCY, function (Ui $ui): void {
                $currencies = [['label' => t('Choose a currency…'), 'value' => '']];
                foreach (new ISOCurrencies as $currency) {
                    $currencies[] = ['label' => $currency->getCode(), 'value' => $currency->getCode()];
                }

                $ui->add(UiField::make(t('Preview Currency'))
                    ->control(Choice::make('previewCurrency')->options($currencies)->value($this->previewCurrency)));
            })
            ->add(UiField::make(t('Show Unit'))
                ->instructions(t('Whether authors should choose a unit along with the number.'))
                ->control(Lightswitch::make('showUnit')->value($this->showUnit)->reactive()))
            // Hidden rather than left out while Show Unit is off, so the saved unit settings stay in the payload
            ->add(
                Group::make('number-unit-settings', [
                    UiField::make(t('Unit Type'))
                        ->control(Choice::make('unitType')
                            ->options(array_map(fn (UnitType $type): array => [
                                'label' => $type->label(),
                                'value' => $type->value,
                            ], UnitType::cases()))
                            ->withoutPlaceholder()
                            ->value($this->unitType)
                            ->reactive()),
                    Group::make('number-units', [
                        UiField::make(t('Units'))
                            ->instructions(t('Which units should authors be able to choose from? The first one is selected by default.'))
                            ->required($this->showUnit)
                            // Each unit type has its own setting, so switching types doesn’t carry the selection over
                            ->control(Choice::make("units.$this->unitType")
                                ->sortable()
                                ->options(array_map(fn (string $unit): array => [
                                    'label' => sprintf('%s (%s)', UnitType::unitName($unit), UnitType::unitLabel($unit)),
                                    'value' => $unit,
                                ], UnitType::from($this->unitType)->units()))
                                ->value($this->units)),
                    ])->dependsOn('settings.unitType'),
                    ...(app(GqlSettings::class)->enabled ? [
                        UiField::make(t('GraphQL Mode'))
                            ->control(Choice::make('graphqlMode')->options([
                                ['label' => t('Full data'), 'value' => 'full'],
                                ['label' => t('Number only'), 'value' => 'number'],
                            ])->withoutPlaceholder()->value($this->fullGraphqlData ? 'full' : 'number')),
                    ] : []),
                ])->dependsOn('settings.showUnit')->visible($this->showUnit),
            );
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

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $control = NumberControl::make($context->path)
            ->min($this->min)
            ->max($this->max)
            ->step($this->step)
            ->size($this->size)
            ->prefix($this->prefix === null ? null : t($this->prefix, category: 'site'));

        $unit = null;
        [$value, $valueUnit] = $this->splitUnit($context->value);

        if ($this->showUnit) {
            $unit = $this->isUnitOfType($valueUnit) ? $valueUnit : $this->defaultUnit();
            // A unit removed from the settings is still listed for values that have it, until the author changes it
            $units = in_array($unit, $this->units, true) ? $this->units : [...$this->units, $unit];
            $control->units(array_map(fn (string $unit): array => [
                'label' => UnitType::unitLabel($unit),
                'value' => $unit,
            ], $units), $this->name ? t('{label} unit', ['label' => $this->getUiLabel()]) : null);
        } else {
            $control->suffix($this->suffix === null ? null : t($this->suffix, category: 'site'));
        }

        $formatter = I18N::getFormatter();

        // Fields with a step, and numbers that formatting would misrepresent, keep a native number input holding the raw value.
        if ($this->step || (! is_numeric($value) && $value !== null) || $formatter->willBeMisrepresented($value)) {
            return $control->value($unit === null ? $value : ['value' => $value, 'unit' => $unit]);
        }

        $locale = I18N::getFormattingLocale();

        if ($value !== null) {
            if ($this->previewFormat !== self::FORMAT_NONE) {
                $value = $formatter->asDecimal($value, $this->decimals);
            } elseif ($this->decimals !== 0) {
                $value = number_format((float) $value, $this->decimals, $locale->getNumberSymbol(Locale::SYMBOL_DECIMAL_SEPARATOR), '');
            }
        }

        return $control
            ->inputType('text')
            ->inputMode($this->decimals ? 'decimal' : 'numeric')
            ->locale($locale->id)
            ->value(['value' => $value, 'locale' => $locale->id] + ($unit === null ? [] : ['unit' => $unit]));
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
     * @var string How the number should be formatted in element index views.
     *
     * @phpstan-var self::FORMAT_DECIMAL|self::FORMAT_CURRENCY|self::FORMAT_NONE
     */
    public string $previewFormat = self::FORMAT_DECIMAL;

    /**
     * @var string|null The currency that should be used if [[$previewFormat]] is set to `currency`.
     */
    public ?string $previewCurrency = null;

    /**
     * @var bool Whether authors should choose a unit along with the number.
     */
    public bool $showUnit = false;

    /**
     * @var string The type of units authors can choose from, if [[$showUnit]] is enabled.
     *
     * @phpstan-var value-of<UnitType>
     */
    public string $unitType = 'distance';

    /**
     * @var string[] The CLDR names of the units authors can choose from, in the order they should be listed.
     *               The first one is selected by default.
     */
    public array $units = [];

    /**
     * @var bool Whether GraphQL values should be returned as objects with the unit, rather than just the number,
     *           if [[$showUnit]] is enabled.
     */
    public bool $fullGraphqlData = true;

    public function __construct($config = [])
    {
        $this->extractInvalidNumberSettings($config, ['defaultValue', 'min', 'max', 'step']);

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
        if (is_array($units) && ! array_is_list($units)) {
            $units = $units[$unitType->value] ?? null;
        }

        // Select all of the type’s units by default
        $config['units'] = match (true) {
            $units === null => $unitType->units(),
            is_array($units) => array_values(array_intersect(array_filter($units, is_string(...)), $unitType->units())),
            default => [],
        };

        if (isset($config['graphqlMode'])) {
            $config['fullGraphqlData'] = Arr::pull($config, 'graphqlMode') === 'full';
        }

        // Default fullGraphqlData to false for existing fields
        if (isset($config['id']) && ! isset($config['fullGraphqlData'])) {
            $config['fullGraphqlData'] = false;
        }

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        $conditionalInteger = Rule::when(fn ($input): bool => ! $input->decimals, 'integer', 'numeric');

        return array_merge(parent::getRules(), [
            'min' => ['nullable', $conditionalInteger],
            'max' => ['nullable', $conditionalInteger, $this->gteNumberSetting('min')],
            'step' => ['nullable', 'numeric'],
            'defaultValue' => ['nullable', $conditionalInteger],
            'decimals' => ['nullable', 'integer'],
            'size' => ['nullable', 'integer'],
            'previewFormat' => ['nullable', Rule::in([self::FORMAT_DECIMAL, self::FORMAT_CURRENCY, self::FORMAT_NONE])],
            'previewCurrency' => [
                'nullable',
                'required_if:previewFormat,'.self::FORMAT_CURRENCY,
                'string',
                'min:3',
                'max:3',
            ],
            'showUnit' => ['boolean'],
            'unitType' => [Rule::enum(UnitType::class)],
            "units.$this->unitType" => ['array', 'required_if_accepted:showUnit'],
            "units.$this->unitType.*" => [Rule::in(UnitType::from($this->unitType)->units())],
        ]);
    }

    #[Override]
    public function getMessages(): array
    {
        return array_merge(parent::getMessages(), [
            "units.$this->unitType.required_if_accepted" => t('At least one unit must be selected.'),
        ]);
    }

    /**
     * Units are validated under their unit type, where the settings form posts them.
     */
    #[Override]
    public function validationData(): array
    {
        return [...parent::validationData(), ...$this->invalidNumberSettings(), 'units' => [$this->unitType => $this->units]];
    }

    public function getDefaultValue(): int|null|float
    {
        return $this->defaultValue;
    }

    #[Override]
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
                ? I18N::normalizeNumber($value['value'], $value['locale'])
                : $value['value'];
        }

        // Units removed from the settings are kept, so existing quantities aren't read in another unit
        $unit = $this->isUnitOfType($unit) ? $unit : $this->defaultUnit();

        // Keep input that isn't a number as is, so validation rejects it instead of saving what a cast makes of it.
        // With a unit, it keeps the unit too, so the author doesn't have to choose it again.
        if (is_string($value) && $value !== '' && ! is_numeric($value)) {
            return $this->showUnit ? ['value' => $value, 'unit' => $unit] : $value;
        }

        $value = $this->_normalizeNumber($value);

        if ($value === null || ! $this->showUnit) {
            return $value;
        }

        return new NumberData($value, $unit);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $normalized = $this->normalizeValue($value, $element);

        // Submitted units that aren't the type's are kept, so validation rejects them instead of reading the number in
        // the default unit. Stored ones fall back to it, as they can be from before the unit type changed.
        if (
            $this->showUnit &&
            is_array($value) &&
            is_string($value['unit'] ?? null) &&
            $value['unit'] !== '' &&
            ! $this->isUnitOfType($value['unit']) &&
            $normalized !== null
        ) {
            return ['value' => $this->splitUnit($normalized)[0], 'unit' => $value['unit']];
        }

        return $normalized;
    }

    /**
     * Splits a value into its number and unit: a [[NumberData]] object, input that isn't a number kept with its unit,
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

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        // Index the number as is, not formatted with its unit, so searching for it finds it
        return (string) $this->splitUnit($value)[0];
    }

    private function _normalizeNumber(mixed $value): float|int|null
    {
        // Was this submitted with a locale ID?
        if (isset($value['locale'], $value['value'])) {
            $value = I18N::normalizeNumber($value['value'], $value['locale']);
        }

        if (is_string($value) && $value !== '' && ! is_numeric($value)) {
            $value = (float) $value;
        }

        return is_numeric($value) ? Typecast::toIntOrFloat($value) : null;
    }

    /**
     * @return int|float|array{value: int|float, unit: string}|null
     */
    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): int|float|array|null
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
        $value = round((float) $value, $this->decimals);

        // Whole numbers outside the integer range stay floats
        return $this->decimals === 0 ? Typecast::toIntOrFloat($value) : $value;
    }

    /** @return array<int,string|Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        $rules = array_filter([
            'numeric',
            $this->min !== null ? "min:{$this->min}" : null,
            $this->max !== null ? "max:{$this->max}" : null,
        ]);

        if (! $this->showUnit) {
            return $rules;
        }

        return [
            function (string $attribute, mixed $value, Closure $fail) use ($rules, $element): void {
                [$number, $unit] = $this->splitUnit($value);

                // Validate the number as the field would without a unit
                $validator = Validator::make(
                    [$attribute => $number],
                    [$attribute => ['nullable', ...$rules]],
                    attributes: [$attribute => ':attribute'],
                );

                foreach ($validator->errors()->get($attribute) as $error) {
                    $fail($error);
                }

                // Units removed from the settings are only kept on values that already have them
                if ($unit !== null && ! in_array($unit, $this->units, true) && $unit !== $this->savedUnit($element)) {
                    $fail(t('{attribute} is invalid.', [
                        'attribute' => t('{label} unit', ['label' => ':attribute']),
                    ]));
                }
            },
        ];
    }

    /**
     * Returns the unit of the element’s saved value, if it has one.
     */
    private function savedUnit(ElementInterface $element): ?string
    {
        if (! $element->id) {
            return null;
        }

        if ($element->isFieldDirty($this->handle)) {
            // The saved element may be archived or trashed, whatever the element says now
            $find = fn (bool $archived): ?ElementInterface => Elements::getElementById($element->id, $element::class, $element->siteId, [
                'archived' => $archived,
                'trashed' => null,
            ]);
            $saved = ($find(false) ?? $find(true))?->getFieldValue($this->handle);
        } else {
            $saved = $element->getFieldValue($this->handle);
        }

        return $saved instanceof NumberData ? $saved->unit : null;
    }

    public function getElementConditionRuleType(): array|string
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
     * Values are stored with a unit while the field shows one, and read from bare numbers too, which is how they're
     * stored otherwise.
     *
     * @return array{value: string, unit: string}
     */
    #[Override]
    protected function dbTypeForValueSql(): array
    {
        $valueType = match (true) {
            ! $this->decimals => Query::TYPE_INTEGER,
            DB::isMysql() => sprintf('%s(65,%s)', Query::TYPE_DECIMAL, $this->decimals),
            default => Query::TYPE_DECIMAL,
        };

        return [
            'value' => $valueType,
            'unit' => Query::TYPE_STRING,
        ];
    }

    /**
     * Numbers are right-aligned, unless their preview format is “None”, which is what numeric codes and years
     * use: those are read rather than compared, so they stay aligned like text.
     *
     * @return 'start'|'end'
     */
    #[Override]
    public function tableAttributeAlignment(): string
    {
        return $this->previewFormat === self::FORMAT_NONE ? 'start' : 'end';
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        if ($value === null) {
            return '';
        }

        [$value, $unit] = $this->splitUnit($value);

        $formatted = match (true) {
            // Input that isn't a number is kept as entered until it fails validation, so show it as text
            ! is_numeric($value) => Html::encode((string) $value),
            $this->previewFormat === self::FORMAT_DECIMAL => I18N::getFormatter()->asDecimal($value, $this->decimals),
            $this->previewFormat === self::FORMAT_CURRENCY => I18N::getFormatter()->asCurrency($value, $this->previewCurrency, ! $this->decimals),
            default => (string) $value,
        };

        if ($this->prefix) {
            $formatted = Markdown::parseParagraph(Html::encode($this->prefix)).$formatted;
        }

        if ($unit !== null) {
            $formatted .= "\u{00A0}".Html::encode(UnitType::unitLabel($unit));
        } elseif ($this->suffix && ! $this->showUnit) {
            $formatted .= Markdown::parseParagraph(Html::encode($this->suffix));
        }

        return $formatted;
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            if (isset($this->min, $this->max)) {
                $step = $this->step > 0 ? $this->step : 10 ** -$this->decimals;
                $steps = floor(($this->max - $this->min) / $step);
                // Include max when floating-point error put it just past the last whole step
                if (abs($this->min + ($steps + 1) * $step - $this->max) <= 4 * PHP_FLOAT_EPSILON * max(abs($this->min), abs($this->max))) {
                    $steps++;
                }
                $value = $this->min + random_int(0, (int) min(PHP_INT_MAX, $steps)) * $step;
                $value = round($value, $this->decimals);
            } else {
                $value = 1234;
            }

            if ($this->showUnit) {
                $value = new NumberData($value, $this->defaultUnit());
            }
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    /** @return Type|array{name: string, type: Type, resolve: Closure} */
    #[Override]
    public function getContentGqlType(): Type|array
    {
        if (! $this->showUnit) {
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

    /** @return array{name:string,type:Type,description:string|null,inputSchema:array<string, mixed>} */
    #[Override]
    public function getContentGqlMutationArgumentType(): array
    {
        return [
            'name' => $this->handle,
            'type' => $this->showUnit && $this->fullGraphqlData ? NumberDataInput::getType() : NumberType::getType(),
            'description' => $this->instructions,
            // MCP describes values nested in other fields’ input, such as Matrix entries, with this field’s own schema
            'inputSchema' => $this->getInputSchema(),
        ];
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        if (! $this->showUnit) {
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
