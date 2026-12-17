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
 * Username condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class UsernameConditionRule extends BaseTextConditionRule implements ElementConditionRuleInterface
{
    /**
     */
    public function getLabel(): string
    {
        return Craft::t('app', 'Username');
    }

    /**
     */
    public function getExclusiveQueryParams(): array
    {
        return ['username'];
    }

    /**
     */
    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var UserQuery $query */
        $query->username($this->paramValue());
    }

    /**
     */
    public function matchElement(ElementInterface $element): bool
    {
        /** @var User $element */
        return $this->matchValue($element->username);
    }
}
