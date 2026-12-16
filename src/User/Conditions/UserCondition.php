<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Conditions;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Support\Facades\Sites;

/**
 * @since 6.0.0
 */
class UserCondition extends ElementCondition
{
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
            PermissionConditionRule::class,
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
