<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Conditions;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Support\Facades\Sites;

/**
 * @since 6.0.0
 */
class UserCondition extends ElementCondition
{
    #[\Override]
    protected function validateConfiguredRule(ConditionRuleInterface $rule): bool
    {
        // Keep saved Admin rules after a downgrade from Pro, and saved User Group rules after every user group is deleted.
        if (in_array($rule::class, [AdminConditionRule::class, GroupConditionRule::class], true) && ! $rule::isSelectable()) {
            return $rule::isSelectableForCondition($this) && $this->hasConditionRuleType($rule);
        }

        return parent::validateConfiguredRule($rule);
    }

    #[\Override]
    protected function selectableConditionRules(): array
    {
        $types = array_merge(parent::selectableConditionRules(), [
            AdminConditionRule::class,
            CredentialedConditionRule::class,
            EmailConditionRule::class,
            FirstNameConditionRule::class,
            GroupConditionRule::class,
            LastLoginDateConditionRule::class,
            LastNameConditionRule::class,
        ]);

        if (! Cms::config()->users->useEmailAsUsername) {
            $types[] = UsernameConditionRule::class;
        }

        if (Sites::isMultiSite()) {
            $types[] = AffiliatedSiteConditionRule::class;
        }

        return $types;
    }
}
