<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Conditions\Contracts;

use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;

/**
 * FieldLayoutConditionRuleInterface is implemented by element condition rules that limit which field layouts
 * the matching elements can have, such as a section or entry type rule.
 *
 * @since 6.0.0
 */
interface FieldLayoutConditionRuleInterface extends ElementQueryConditionRuleInterface
{
    /**
     * Limits the field layouts that an element query’s `getFieldLayouts()` returns to the ones elements matching this rule can have.
     *
     * The query is only used for its field layouts, so the rule can set params, such as `sectionId`, that would
     * change more than the results on a real query.
     *
     * @param  ElementQueryInterface  $elementQuery  The element query
     * @return bool Whether any elements can match the rule. If not, the query’s field layouts are ignored.
     */
    public function modifyFieldLayoutQuery(ElementQueryInterface $elementQuery): bool;
}
