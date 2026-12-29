<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Concerns\ValidatesNumberSettings;
use CraftCms\Cms\Field\Conditions\MoneyFieldConditionRule;
use CraftCms\Cms\Field\Contracts\DefaultableFieldInterface;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\SortableFieldInterface;
use CraftCms\Cms\Gql\Types\Money as MoneyType;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Money as MoneyHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Money as MoneyControl;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Rules\MoneyRule;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Exception\ParserException;
use Money\Money as MoneyLibrary;
use Override;

use function CraftCms\Cms\t;

/**
 * Money field type
 *
 * @property-read array{name:string,type:Type,description:string|null} $contentGqlMutationArgumentType
 * @property-read list<MoneyRule> $elementValidationRules
 * @property-read null|string $settingsHtml
 * @property-read null $elementConditionRuleType
 * @property-read mixed $contentGqlType
 *
 * @since 6.0.0
 */
class Money extends Field implements DefaultableFieldInterface, InlineEditableFieldInterface, InputSchemaFieldInterface, MergeableFieldInterface, SortableFieldInterface
{
    use ValidatesNumberSettings;

    #[Override]
    public static function displayName(): string
    {
        return t('Money');
    }

    #[Override]
    public static function icon(): string
    {
        return self::currencyIcon(I18N::getLocale()->getDefaultCurrency());
    }

    private static function currencyIcon(string $currency): string
    {
        return match ($currency) {
            'CHF' => 'franc-sign',
            'EUR' => 'euro-sign',
            'GBP' => 'sterling-sign',
            'INR' => 'indian-rupee-sign',
            'JPY', 'CNY' => 'yen-sign',
            'KRW' => 'won-sign',
            'RUB' => 'ruble-sign',
            'TRY' => 'turkish-lira-sign',
            default => 'dollar-sign',
        };
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|null', MoneyLibrary::class);
    }

    /**
     * @var non-empty-string The default currency
     */
    public string $currency = 'USD';

    /**
     * @var int|float|null The default value for new elements
     */
    public int|null|float $defaultValue = null;

    /**
     * @var int|float|null The minimum allowed number
     */
    public int|null|float $min = 0;

    /**
     * @var int|float|null The maximum allowed number
     */
    public int|null|float $max = null;

    /**
     * @var bool Whether to show the currency label.
     */
    public bool $showCurrency = true;

    /**
     * @var int|null The size of the field
     */
    public ?int $size = null;

    private readonly ISOCurrencies $_isoCurrencies;

    /**
     * @var list<'defaultValue'|'min'|'max'> Amount settings whose config couldn’t be read as an amount
     */
    private array $invalidAmounts = [];

    public function __construct($config = [])
    {
        $this->_isoCurrencies = new ISOCurrencies;

        $this->extractInvalidNumberSettings($config, ['defaultValue', 'min', 'max']);

        // Config normalization
        foreach (['defaultValue', 'min', 'max'] as $name) {
            if (isset($config[$name])) {
                // at this point the currency property isn't set yet, so we need to explicitly pass it to the _normalizeNumber()
                // see https://github.com/craftcms/cms/issues/15565 for more details
                $config[$name] = $this->_normalizeNumber($config[$name], $config['currency'] ?? null);

                // Leave the setting at its default, so a later correction can be told apart
                if ($config[$name] === false) {
                    $this->invalidAmounts[] = $name;
                    unset($config[$name]);
                }
            }
        }

        if (isset($config['size']) && ! is_numeric($config['size'])) {
            $config['size'] = null;
        }

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'defaultValue' => ['nullable', 'numeric'],
            'min' => ['nullable', 'numeric'],
            'max' => [
                'nullable',
                'numeric',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->min !== null && ! array_key_exists('min', $this->invalidNumberSettings()) && ! $this->isRejectedAmount('min') && $value < $this->min) {
                        $fail(t('{attribute} must be no less than {min}.', [
                            'attribute' => t('Max Value'),
                            'min' => MoneyHelper::toString(new MoneyLibrary($this->min, new Currency($this->currency))),
                        ]));
                    }
                },
            ],
            'size' => ['nullable', 'integer'],
            'currency' => ['required', 'string', 'max:3'],
        ]);
    }

    /**
     * Returns whether an amount setting was rejected when the field was constructed and hasn’t been reassigned since.
     */
    private function isRejectedAmount(string $name): bool
    {
        return in_array($name, $this->invalidAmounts, true)
            && get_class_vars(static::class)[$name] === $this->{$name};
    }

    #[Override]
    public function afterValidate(?Validator $validator = null): void
    {
        foreach ($this->invalidAmounts as $name) {
            // Skip settings that aren’t being validated or have been corrected
            if ($validator === null || ! array_key_exists($name, $validator->getRules()) || ! $this->isRejectedAmount($name)) {
                continue;
            }

            $validator->errors()->add($name, t('{attribute} is invalid.', [
                'attribute' => match ($name) {
                    'defaultValue' => t('Default Value'),
                    'min' => t('Min Value'),
                    'max' => t('Max Value'),
                },
            ]));
        }
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $currencyOptions = [];
        foreach ($this->_isoCurrencies as $currency) {
            $currencyOptions[] = ['label' => $currency->getCode(), 'value' => $currency->getCode()];
        }

        return Ui::make([
            UiField::make(t('Currency'))
                ->required()
                ->control(Choice::make('currency')->options($currencyOptions)->value($this->currency)->reactive()),
            // Refreshed when the currency changes, so the inputs use its precision.
            Group::make('money-amount-settings', [
                UiField::make(t('Default Value'))
                    ->control($this->amountSettingControl('defaultValue')),
                UiField::make(t('Min Value'))
                    ->control($this->amountSettingControl('min')),
                UiField::make(t('Max Value'))
                    ->control($this->amountSettingControl('max')),
            ])->dependsOn('settings.currency'),
            UiField::make(t('Show Currency'))
                ->control(Lightswitch::make('showCurrency')->value($this->showCurrency)),
            UiField::make(t('Size'))
                ->control(Number::make('size')->min(1)->value($this->size)),
        ]);
    }

    /**
     * Settings are stored in the currency’s minor units, such as cents, but edited in its major units. The control
     * posts the amount with its locale, which tells the constructor to parse it as a decimal.
     */
    private function amountSettingControl(string $name): MoneyControl
    {
        $amount = $this->{$name};

        return MoneyControl::make($name)
            ->currency($this->currency)
            ->showCurrency(false)
            ->value([
                'value' => $amount === null ? null : MoneyHelper::toNumber(new MoneyLibrary($amount, new Currency($this->currency))),
                'locale' => I18N::getFormattingLocale()->id,
            ]);
    }

    private function decimalSetting(int|float|null $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $decimal = MoneyHelper::toDecimal(new MoneyLibrary($value, new Currency($this->currency)));

        return $decimal === false ? null : (float) $decimal;
    }

    #[Override]
    public function getIcon(): string
    {
        return self::currencyIcon($this->currency);
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_DECIMAL;
    }

    /**
     * Values are read from bare amounts, and from the `value` key that Number fields which show a unit store numbers
     * under, as fields can be converted from Number fields.
     *
     * @return array{value: string}
     */
    #[Override]
    protected function dbTypeForValueSql(): array
    {
        return ['value' => Query::TYPE_DECIMAL];
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        $valueSql = self::valueSql($instances);

        $query->whereMoneyParam($valueSql, $instances[0]->currency, $value);
    }

    public function getDefaultValue(): float|int|null
    {
        return $this->defaultValue;
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $value = $context->value instanceof MoneyLibrary
            ? MoneyHelper::toNumber($context->value)
            : $context->value;

        return MoneyControl::make($context->path)
            ->currency($this->currency)
            // Bounds are held in the currency's minor units, such as cents.
            ->min($this->decimalSetting($this->min))
            ->max($this->decimalSetting($this->max))
            ->size($this->size)
            ->showCurrency($this->showCurrency)
            ->value([
                'value' => $value,
                'locale' => I18N::getFormattingLocale()->id,
            ]);
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): MoneyLibrary|string|null|false
    {
        if ($value instanceof MoneyLibrary) {
            return $value;
        }

        if ($value === null) {
            if (isset($this->defaultValue) && $this->isFresh($element)) {
                $value = $this->defaultValue;
            } else {
                // Allow a `null` value
                return null;
            }
        }

        if (is_array($value) && array_key_exists('unit', $value) && ! isset($value['locale'])) {
            // Saved by a Number field that showed a unit, before the field was converted
            $value = $value['value'] ?? null;

            if ($value === null) {
                return null;
            }
        }

        if (is_array($value)) {
            if (! isset($value['value']) || $value['value'] === '') {
                return null;
            }

            $value += [
                'locale' => I18N::getFormattingLocale()->id,
                'currency' => $this->currency,
            ];

            try {
                return MoneyHelper::toMoney($value);
            } catch (ParserException) {
                // Keep text that isn't an amount as is, so validation rejects it and forms show it again
                return is_string($value['value']) ? $value['value'] : false;
            }
        }

        // If it's not a string, bail
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        // Fail-safe if the value is not in the correct format
        // Try to normalize the value if there are any non-numeric characters (except minus sign at the start)
        if (is_string($value) && ! preg_match('/^(-?)\d+$/', $value)) {
            try {
                $value = MoneyHelper::normalizeString($value, new Currency($this->currency));
            } catch (ParserException) {
                // Catch a parse and return appropriately
                if (isset($this->defaultValue) && $this->isFresh($element)) {
                    $value = $this->defaultValue;
                } else {
                    // Allow a `null` value
                    return null;
                }
            }
        }

        if (is_float($value)) {
            $value = (int) $value;
        }

        return new MoneyLibrary($value, new Currency($this->currency));
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element = null): ?string
    {
        if (! $value instanceof MoneyLibrary) {
            return null;
        }

        return $value->getAmount();
    }

    /**
     * Returns an amount in the currency’s minor units, or `false` if it can’t be read as one.
     */
    private function _normalizeNumber(mixed $value, ?string $currency = null): string|false|null
    {
        if ($value === '') {
            return null;
        }

        $currency ??= $this->currency;

        // Was this submitted with a locale ID? (This means the data is coming from the settings form, in major units)
        if (is_array($value) && isset($value['locale'])) {
            if (! isset($value['value']) || $value['value'] === '') {
                return null;
            }

            if (! is_string($value['value']) && ! is_int($value['value']) && ! is_float($value['value'])) {
                return false;
            }

            $value['currency'] = $currency;

            try {
                $money = MoneyHelper::toMoney($value);
            } catch (ParserException) {
                return false;
            }
        } else {
            // Otherwise it's a whole number of minor units, as stored in the project config
            if (is_float($value) && floor($value) === $value && $value < PHP_INT_MAX && $value >= PHP_INT_MIN) {
                $value = (int) $value;
            }

            if (! is_int($value) && (! is_string($value) || ! preg_match('/^-?\d+$/', $value))) {
                return false;
            }

            try {
                $money = new MoneyLibrary($value, new Currency($currency));
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        // Amounts are stored as integers, so reject any outside the integer range.
        return $money && filter_var($money->getAmount(), FILTER_VALIDATE_INT) !== false ? $money->getAmount() : false;
    }

    public function currencyLabel(): string
    {
        return t('({currencyCode}) {currencySymbol}', [
            'currencyCode' => $this->currency,
            'currencySymbol' => I18N::getFormattingLocale()->getCurrencySymbol($this->currency),
        ]);
    }

    public function subunits(?Currency $currency = null): int
    {
        $currency ??= new Currency($this->currency);

        return $this->_isoCurrencies->subunitFor($currency);
    }

    #[Override]
    public function prepareForElementValidation(mixed $value): mixed
    {
        if (is_array($value)) {
            $currency = ! $value['currency'] instanceof Currency ? new Currency($value['currency']) : $value['currency'];
            $value = new MoneyLibrary($value['value'], $currency);
        }

        return $value;
    }

    /** @return list<MoneyRule> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            new MoneyRule($element, $this->min, $this->max),
        ];
    }

    public function getElementConditionRuleType(): string
    {
        return MoneyFieldConditionRule::class;
    }

    /** @return 'start'|'end' */
    #[Override]
    public function tableAttributeAlignment(): string
    {
        return 'end';
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        // Input that isn't an amount is kept as entered until it fails validation, so show it as text
        if (is_string($value)) {
            return Html::encode($value);
        }

        return MoneyHelper::toString($value) ?: '';
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            $value = new MoneyLibrary(1234, new Currency($this->currency));
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    #[Override]
    public function getContentGqlType(): Type
    {
        return MoneyType::getType();
    }

    /** @return array{name:string,type:Type,description:string|null} */
    #[Override]
    public function getContentGqlMutationArgumentType(): array
    {
        return [
            'name' => $this->handle,
            'type' => MoneyType::getType(),
            'description' => $this->instructions,
        ];
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        return ['type' => 'number'];
    }
}
