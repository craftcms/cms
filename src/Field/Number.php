<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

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
use CraftCms\Cms\Gql\Types\Number as NumberType;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Number as NumberControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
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
        return 'int|float|null';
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
                ->control(Text::make('suffix')->value($this->suffix)),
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
            });
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        $control = NumberControl::make($context->path)
            ->min($this->min)
            ->max($this->max)
            ->step($this->step)
            ->size($this->size)
            ->prefix($this->prefix === null ? null : t($this->prefix, category: 'site'))
            ->suffix($this->suffix === null ? null : t($this->suffix, category: 'site'));

        $value = $context->value;
        $formatter = I18N::getFormatter();

        // Fields with a step, and numbers that formatting would misrepresent, keep a native number input holding the raw value.
        if ($this->step || (! is_numeric($value) && $value !== null) || $formatter->willBeMisrepresented($value)) {
            return $control->value($value);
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
            ->value(['value' => $value, 'locale' => $locale->id]);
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

    public function __construct($config = [])
    {
        $this->extractInvalidNumberSettings($config, ['defaultValue', 'min', 'max', 'step']);

        // Config normalization
        foreach (['defaultValue', 'min', 'max', 'step'] as $name) {
            if (isset($config[$name])) {
                $config[$name] = $this->_normalizeNumber($config[$name]);
            }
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
        ]);
    }

    public function getDefaultValue(): int|null|float
    {
        return $this->defaultValue;
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value === null) {
            if (isset($this->defaultValue) && $this->isFresh($element)) {
                return $this->defaultValue;
            }

            return null;
        }

        // Was this submitted with a locale ID?
        if (isset($value['locale'], $value['value'])) {
            $value = I18N::normalizeNumber($value['value'], $value['locale']);
        }

        // Keep input that isn't a number as is, so validation rejects it instead of saving what a cast makes of it
        if (is_string($value) && $value !== '' && ! is_numeric($value)) {
            return $value;
        }

        return $this->_normalizeNumber($value);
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

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): int|null|float
    {
        if ($value === null) {
            return null;
        }

        // ensure we only store the selected number of decimals and that the result is the same as in v4
        // https://github.com/craftcms/cms/issues/16181
        $value = round((float) $value, $this->decimals);

        // Whole numbers outside the integer range stay floats
        return $this->decimals === 0 ? Typecast::toIntOrFloat($value) : $value;
    }

    /** @return array<int,string> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return array_filter([
            'numeric',
            $this->min !== null ? "min:{$this->min}" : null,
            $this->max !== null ? "max:{$this->max}" : null,
        ]);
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

    #[Override]
    protected function dbTypeForValueSql(): string
    {
        if (! $this->decimals) {
            return Query::TYPE_INTEGER;
        }

        if (DB::isMysql()) {
            return sprintf('%s(65,%s)', Query::TYPE_DECIMAL, $this->decimals);
        }

        return Query::TYPE_DECIMAL;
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

        if ($this->suffix) {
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
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    #[Override]
    public function getContentGqlType(): Type
    {
        return NumberType::getType();
    }

    /** @return array{name:string,type:Type,description:string|null} */
    #[Override]
    public function getContentGqlMutationArgumentType(): array
    {
        return [
            'name' => $this->handle,
            'type' => NumberType::getType(),
            'description' => $this->instructions,
        ];
    }

    /** @return array<string, mixed> */
    public function getInputSchema(): array
    {
        return ['type' => 'number'];
    }
}
