<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Conditions;

use CraftCms\Cms\Condition\BaseNumberConditionRule;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface;
use CraftCms\Cms\Field\Data\NumberData;
use Money\Money;

/**
 * @since 6.0.0
 */
class NumberFieldConditionRule extends BaseNumberConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface, FieldConditionRuleInterface
{
    use FieldConditionRuleTrait;

    /** @return list<string>|string|null */
    protected function elementQueryParam(): string|array|null
    {
        return $this->paramValue();
    }

    /** @param Money|NumberData|float|int|null $value */
    protected function matchFieldValue(mixed $value): bool
    {
        if ($value instanceof Money) {
            $value = (float) $value->getAmount();
        } elseif ($value instanceof NumberData) {
            $value = $value->value;
        }

        return $this->matchValue($value);
    }
}
