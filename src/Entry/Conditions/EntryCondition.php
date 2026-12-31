<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Conditions;

use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\HasDescendantsRule;
use CraftCms\Cms\Element\Conditions\LevelConditionRule;
use Override;

/**
 * @since 6.0.0
 */
class EntryCondition extends ElementCondition
{
    #[Override]
    protected function validateConfiguredRule(ConditionRuleInterface $rule): bool
    {
        // Keep saved Author Group rules after every user group is deleted.
        if ($rule::class === AuthorGroupConditionRule::class && ! $rule::isSelectable()) {
            return $rule::isSelectableForCondition($this) && $this->hasConditionRuleType($rule);
        }

        return parent::validateConfiguredRule($rule);
    }

    #[Override]
    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            AuthorConditionRule::class,
            AuthorGroupConditionRule::class,
            ExpiryDateConditionRule::class,
            HasDescendantsRule::class,
            LevelConditionRule::class,
            PostDateConditionRule::class,
            SavableConditionRule::class,
            SectionConditionRule::class,
            SectionTypeConditionRule::class,
            FieldConditionRule::class,
            TypeConditionRule::class,
            ViewableConditionRule::class,
        ]);
    }
}
