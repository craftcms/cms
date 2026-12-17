<?php

namespace craft\elements\conditions;

use Craft;
use craft\base\conditions\BaseNumberConditionRule;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;

/**
 * ID condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class IdConditionRule extends BaseNumberConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'ID');
    }

    public static function supportsProjectConfig(): bool
    {
        return false;
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['id'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->id($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->id);
    }
}
