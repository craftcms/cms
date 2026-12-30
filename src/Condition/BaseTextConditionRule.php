<?php

declare(strict_types=1);

namespace CraftCms\Cms\Condition;

use CraftCms\Cms\Database\QueryParam;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use Override;
use RuntimeException;
use Stringable;

/**
 * BaseTextConditionRule provides a base implementation for condition rules that are composed of an operator menu and text input.
 *
 * @since 6.0.0
 */
abstract class BaseTextConditionRule extends BaseConditionRule
{
    #[Override]
    public string $operator = self::OPERATOR_EQ;

    /**
     * @var string The input value.
     */
    public string $value = '' {
        /** @param string|list<string|int|float> $value */
        set(string|array $value) {
            $this->value = is_array($value) ? Json::encode($value) : $value;
        }
    }

    #[Override]
    protected bool $reloadOnOperatorChange = true;

    /**
     * Whether {@see matchValue()} should ignore case when comparing whole values, as the rule’s query does. Substring operators always ignore case.
     */
    protected bool $caseInsensitive = false;

    /** @return array<string, mixed> */
    #[Override]
    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'value' => $this->value,
        ]);
    }

    /**
     * Returns the operators that should be allowed for this rule.
     *
     * @return string[]
     */
    #[Override]
    protected function operators(): array
    {
        return [
            self::OPERATOR_EQ,
            self::OPERATOR_NE,
            self::OPERATOR_BEGINS_WITH,
            self::OPERATOR_NOT_BEGINS_WITH,
            self::OPERATOR_ENDS_WITH,
            self::OPERATOR_NOT_ENDS_WITH,
            self::OPERATOR_CONTAINS,
            self::OPERATOR_NOT_CONTAINS,
            self::OPERATOR_NOT_EMPTY,
            self::OPERATOR_EMPTY,
            self::OPERATOR_IN,
            self::OPERATOR_NOT_IN,
        ];
    }

    /**
     * Returns the input type that should be used.
     */
    protected function inputType(): string
    {
        return 'text';
    }

    /** @return list<Node> */
    #[Override]
    protected function inputNodes(): array
    {
        if (in_array($this->operator, [self::OPERATOR_EMPTY, self::OPERATOR_NOT_EMPTY], true)) {
            return [];
        }

        if (in_array($this->operator, [self::OPERATOR_IN, self::OPERATOR_NOT_IN], true)) {
            $values = $this->membershipValues();
            $control = Combobox::make('value')->multiple()->value(is_array($values) ? array_map(strval(...), array_values($values)) : []);
        } else {
            $control = Text::make('value')->inputType($this->inputType())->value($this->value)->autocomplete(false);
        }

        return [Field::make($this->getLabel(), $control)];
    }

    private function membershipValues(): mixed
    {
        if ($this instanceof BaseNumberConditionRule && is_numeric($this->value)) {
            return [$this->value];
        }

        return Json::decodeIfJson($this->value);
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'value' => ['nullable', 'string'],
        ]);
    }

    /**
     * Returns the rule’s value, prepped for {@see QueryParam::parse()} based on the selected operator.
     *
     * @return string|array<mixed>|null
     */
    protected function paramValue(): string|array|null
    {
        switch ($this->operator) {
            case self::OPERATOR_EMPTY:
                return ':empty:';
            case self::OPERATOR_NOT_EMPTY:
                return 'not :empty:';
            case self::OPERATOR_IN:
                return $this->membershipValues();
            case self::OPERATOR_NOT_IN:
                $value = $this->membershipValues();
                $value = is_array($value) ? $value : [];
                array_unshift($value, 'not');

                return $value;
        }

        if ($this->value === '') {
            return null;
        }

        $value = preg_replace('/(?<!\\\)[,*]/', '\\\$0', $this->value);

        return match ($this->operator) {
            self::OPERATOR_BEGINS_WITH => "= $value*",
            self::OPERATOR_NOT_BEGINS_WITH => "!= $value*",
            self::OPERATOR_ENDS_WITH => "*$value",
            self::OPERATOR_NOT_ENDS_WITH => "!= *$value",
            self::OPERATOR_CONTAINS => "*$value*",
            self::OPERATOR_NOT_CONTAINS => "!= *$value*",
            self::OPERATOR_EQ,
            self::OPERATOR_NE,
            self::OPERATOR_LT,
            self::OPERATOR_LTE,
            self::OPERATOR_GT,
            self::OPERATOR_GTE => "$this->operator $value",
            default => throw new RuntimeException("Invalid operator: $this->operator"),
        };
    }

    /**
     * Returns whether the condition rule matches the given value.
     */
    protected function matchValue(mixed $value): bool
    {
        switch ($this->operator) {
            case self::OPERATOR_EMPTY:
                return $this->isEmpty($value);
            case self::OPERATOR_NOT_EMPTY:
                return ! $this->isEmpty($value);
        }

        if ($this->value === '') {
            return true;
        }

        $normalize = fn (mixed $v): mixed => $this->caseInsensitive && ($v instanceof Stringable || is_string($v)) ? mb_strtolower((string) $v) : $v;
        // Substring operators compare case-insensitively on their own
        $normalizedValue = $normalize($value);
        $ruleValue = $normalize($this->value);

        return match ($this->operator) {
            self::OPERATOR_EQ => $normalizedValue == $ruleValue,
            // SQL never matches NULL with !=
            self::OPERATOR_NE => $value !== null && $normalizedValue != $ruleValue,
            self::OPERATOR_LT => $normalizedValue < $ruleValue,
            self::OPERATOR_LTE => $normalizedValue <= $ruleValue,
            self::OPERATOR_GT => $normalizedValue > $ruleValue,
            self::OPERATOR_GTE => $normalizedValue >= $ruleValue,
            self::OPERATOR_BEGINS_WITH => is_string($value) && str_starts_with(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_NOT_BEGINS_WITH => is_string($value) && ! str_starts_with(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_ENDS_WITH => is_string($value) && str_ends_with(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_NOT_ENDS_WITH => is_string($value) && ! str_ends_with(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_CONTAINS => is_string($value) && str_contains(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_NOT_CONTAINS => is_string($value) && ! str_contains(mb_strtolower($value), mb_strtolower($this->value)),
            self::OPERATOR_IN => in_array($normalizedValue, array_map($normalize, (array) $this->membershipValues())),
            self::OPERATOR_NOT_IN => ! in_array($normalizedValue, array_map($normalize, (array) $this->membershipValues())),
            default => throw new RuntimeException("Invalid operator: $this->operator"),
        };
    }

    /**
     * Returns whether the given value should be considered empty.
     */
    protected function isEmpty(mixed $value): bool
    {
        return ! $value;
    }
}
