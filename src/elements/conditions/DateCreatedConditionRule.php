<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseDateRangeConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Date created condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class DateCreatedConditionRule extends BaseDateRangeConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Date Created');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['dateCreated'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->dateCreated($this->queryParamValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->dateCreated);
    }
}
