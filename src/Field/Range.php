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
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\SortableFieldInterface;
use CraftCms\Cms\Gql\Types\Number as NumberType;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Range as RangeControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Query\Builder;
use Override;

use function CraftCms\Cms\t;

/**
 * Range represents a Range field, which provides a tactile UI around a numeric value.
 *
 * @since 6.0.0
 */
class Range extends Field implements DefaultableFieldInterface, InlineEditableFieldInterface, MergeableFieldInterface, SortableFieldInterface
{
    use ValidatesNumberSettings;

    #[Override]
    public static function displayName(): string
    {
        return t('Range');
    }

    #[Override]
    public static function icon(): string
    {
        return 'slider';
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        return Ui::make([
            UiField::make(t('Min Value'), Number::make('min')->step('any')->value($this->min))->required(),
            UiField::make(t('Max Value'), Number::make('max')->step('any')->value($this->max))->required(),
            UiField::make(t('Step Size'), Number::make('step')->step('any')->value($this->step))->required(),
            UiField::make(t('Default Value'), Number::make('defaultValue')->step('any')->value($this->defaultValue)),
            UiField::make(t('Suffix Text'))
                ->instructions(t('Text that should be shown after the input.'))
                ->control(Text::make('suffix')->value($this->suffix)),
        ]);
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        return RangeControl::make($context->path)
            ->min($this->min)
            ->max($this->max)
            ->step($this->step)
            ->suffix($this->suffix)
            ->value($context->value);
    }

    #[Override]
    public static function phpType(): string
    {
        return 'int|float|null';
    }

    #[Override]
    public static function dbType(): string
    {
        return Query::TYPE_INTEGER;
    }

    #[Override]
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void
    {
        $valueSql = self::valueSql($instances);

        $query->whereNumericParam($valueSql, $value, columnType: self::dbType());
    }

    /**
     * Fractional min, max, or step settings save fractional values, which an integer cast would round or reject.
     *
     * Values are read from bare numbers, and from the `value` key that Number fields which show a unit store numbers
     * under, as fields can be converted from Number fields.
     *
     * @return array{value: string}
     */
    #[Override]
    protected function dbTypeForValueSql(): array
    {
        return ['value' => Query::TYPE_DECIMAL];
    }

    /**
     * @var int|float The minimum allowed number
     */
    public int|float $min = 0;

    /**
     * @var int|float The maximum allowed number
     */
    public int|float $max = 100;

    /**
     * @var int|float The step value for the input
     */
    public int|float $step = 1;

    /**
     * @var int|float|null The default value for new elements
     */
    public int|float|null $defaultValue = null;

    /**
     * @var string|null Text that should be displayed after the input
     */
    public ?string $suffix = null;

    public function __construct($config = [])
    {
        unset($config['numberInputSize']);

        $this->extractInvalidNumberSettings($config, ['min', 'max', 'step', 'defaultValue']);

        // Config normalization
        foreach (['min', 'max', 'step', 'defaultValue'] as $name) {
            if (isset($config[$name])) {
                $config[$name] = $this->_normalizeNumber($config[$name]);
            }
        }

        parent::__construct($config);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'min' => ['nullable', 'numeric'],
            'max' => ['nullable', 'numeric', $this->gteNumberSetting('min')],
            'step' => ['nullable', 'numeric'],
            'defaultValue' => ['nullable', 'numeric'],
        ]);
    }

    #[Override]
    public function useFieldset(): bool
    {
        return true;
    }

    public function getDefaultValue(): int|float|null
    {
        return $this->defaultValue;
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): int|null|float
    {
        if ($value === null) {
            if (isset($this->defaultValue) && $this->isFresh($element)) {
                return $this->defaultValue;
            }

            return null;
        }

        return $this->_normalizeNumber($value);
    }

    private function _normalizeNumber(mixed $value): int|float|null
    {
        // Was this submitted with a locale ID?
        if (isset($value['locale'])) {
            $value = I18N::normalizeNumber($value['value'] ?? 0, $value['locale']);
        } elseif (is_array($value)) {
            // Saved by a Number field that showed a unit, before the field was converted
            $value = $value['value'] ?? null;
        }

        if ($value === '') {
            return null;
        }

        if (is_string($value) && is_numeric($value)) {
            if ((int) $value == $value) {
                return (int) $value;
            }
            if ((float) $value == $value) {
                return (float) $value;
            }
        }

        return is_int($value) || is_float($value) ? $value : null;
    }

    /** @return list<string> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            'numeric',
            "min:$this->min",
            "max:$this->max",
        ];
    }

    public function getElementConditionRuleType(): string
    {
        return NumberFieldConditionRule::class;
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
        if ($value === null) {
            return '';
        }

        $formatted = I18N::getFormatter()->asDecimal($value);

        if ($this->suffix) {
            return $formatted.Html::encode($this->suffix);
        }

        return $formatted;
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            // Zero and negative numbers aren’t valid HTML `step` attribute values:
            $step = $this->step > 0 ? $this->step : 1;
            $steps = floor(($this->max - $this->min) / $step);
            // Include max when floating-point error put it just past the last whole step
            if (abs($this->min + ($steps + 1) * $step - $this->max) <= 4 * PHP_FLOAT_EPSILON * max(abs($this->min), abs($this->max))) {
                $steps++;
            }
            $value = $this->min + random_int(0, (int) min(PHP_INT_MAX, $steps)) * $step;
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    #[Override]
    public function getContentGqlType(): Type
    {
        return NumberType::getType();
    }

    /** @return array{name: string, type: Type, description: string|null} */
    #[Override]
    public function getContentGqlMutationArgumentType(): array
    {
        return [
            'name' => $this->handle,
            'type' => NumberType::getType(),
            'description' => $this->instructions,
        ];
    }
}
