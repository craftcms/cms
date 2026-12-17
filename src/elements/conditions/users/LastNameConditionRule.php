<?php

namespace craft\elements\conditions\users;

use Craft;
use craft\base\conditions\BaseTextConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\db\UserQuery;
use craft\elements\User;

/**
 * Last name condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class LastNameConditionRule extends BaseTextConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Last Name');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['lastName'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var UserQuery $query */
        $query->lastName($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        /** @var User $element */
        return $this->matchValue($element->lastName);
    }
}
