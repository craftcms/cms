<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseLightswitchConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Element has descendants condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.3.0
 */
class HasDescendantsRule extends BaseLightswitchConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Has Descendants');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['hasDescendants'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->hasDescendants($this->value);
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->getCanonical()->getHasDescendants());
    }
}
