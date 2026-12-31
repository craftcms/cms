<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Conditions\Contracts;

use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;

/**
 * Marks element condition rules that depend on the current user.
 *
 * They count as met in conditions whose `ElementCondition::$currentUserRulesMet` is true.
 *
 * @since 6.0.0
 */
interface CurrentUserConditionRuleInterface extends ConditionRuleInterface {}
