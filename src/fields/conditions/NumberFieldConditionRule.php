<?php

namespace craft\fields\conditions;

use craft\base\conditions\BaseNumberConditionRule;
use craft\fields\data\NumberData;
use Money\Money;

/**
 * Text field condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class NumberFieldConditionRule extends BaseNumberConditionRule implements FieldConditionRuleInterface
{
    use FieldConditionRuleTrait;

    protected function elementQueryParam(): string|array|null
    {
        return $this->paramValue();
    }

    protected function matchFieldValue($value): bool
    {
        if ($value instanceof Money) {
            $value = (float)$value->getAmount();
        } elseif ($value instanceof NumberData) {
            $value = $value->value;
        }

        /** @var int|float|null $value */
        return $this->matchValue($value);
    }
}
