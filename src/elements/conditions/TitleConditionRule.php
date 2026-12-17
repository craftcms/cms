<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseTextConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * Title condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class TitleConditionRule extends BaseTextConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Title');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['title'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->title($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->title);
    }
}
