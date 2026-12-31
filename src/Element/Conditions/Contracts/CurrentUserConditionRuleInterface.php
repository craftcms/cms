<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Conditions\Contracts;

use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;

/**
 * CurrentUserConditionRuleInterface marks element condition rules whose result depends on the current user, such as
 * whether they may view or save the element.
 *
 * Within `ElementConditionGroup::withCurrentUserRulesMet()`, these rules are treated as met. Imports use it when looking up
 * related elements, whether or not a user is signed in, as they ignore which sources the current user may view.
 *
 * @since 6.0.0
 */
interface CurrentUserConditionRuleInterface extends ConditionRuleInterface {}
