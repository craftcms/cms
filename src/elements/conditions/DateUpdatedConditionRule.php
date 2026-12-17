<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseDateRangeConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Date updated condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class DateUpdatedConditionRule extends BaseDateRangeConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Date Updated');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['dateUpdated'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->dateUpdated($this->queryParamValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->dateUpdated);
    }
}
