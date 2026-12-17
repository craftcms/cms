<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use yii\db\QueryInterface;

/**
 * Element status condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class StatusConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Status');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['status'];
    }

    /**
     */
    protected function options(): array
    {
        /** @var ElementCondition $condition */
        $condition = $this->getCondition();
        return array_map(fn($info) => $info['label'] ?? $info, $condition->elementType::statuses());
    }

    /**
     */
    public function modifyQuery(QueryInterface $query): void
    {
        /** @var ElementQueryInterface $query */
        $query->status($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getStatus());
    }
}
