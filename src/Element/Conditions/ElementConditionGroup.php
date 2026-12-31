<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Conditions;

use Closure;
use CraftCms\Cms\Condition\BaseConditionGroup;
use CraftCms\Cms\Condition\Enums\GroupOperator;
use CraftCms\Cms\Element\Conditions\Contracts\CurrentUserConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * @property Collection<int, self|ElementConditionRuleInterface|ElementQueryConditionRuleInterface> $rules
 *
 * @since 6.0.0
 */
class ElementConditionGroup extends BaseConditionGroup
{
    private static bool $currentUserRulesMet = false;

    /**
     * Calls the callback with every rule that implements `CurrentUserConditionRuleInterface` treated as met, in queries
     * it runs and elements it matches, and returns what the callback returns.
     *
     * Imports use this when looking up related elements, as they usually run without a user.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function withCurrentUserRulesMet(Closure $callback): mixed
    {
        $previous = self::$currentUserRulesMet;
        self::$currentUserRulesMet = true;

        try {
            return $callback();
        } finally {
            self::$currentUserRulesMet = $previous;
        }
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        $method = $this->operator === GroupOperator::And ? 'where' : 'orWhere';

        foreach ($this->getRules() as $rule) {
            $query->{$method}(function (Builder $query) use ($elementQuery, $rule): void {
                if (self::$currentUserRulesMet && $rule instanceof CurrentUserConditionRuleInterface) {
                    // a met rule must still count in an `or` group, so it can't just be left out
                    $query->whereRaw('1 = 1');

                    return;
                }

                try {
                    /** @var self|ElementQueryConditionRuleInterface $rule */
                    $rule->modifyQuery($query, $elementQuery);
                } catch (RuntimeException) {
                    // The rule is misconfigured
                }
            });
        }
    }

    public function matchElement(ElementInterface $element): bool
    {
        $method = $this->operator === GroupOperator::And ? 'array_all' : 'array_any';

        return $method($this->getRules(), fn (self|ElementConditionRuleInterface $rule): bool => (self::$currentUserRulesMet && $rule instanceof CurrentUserConditionRuleInterface) || $rule->matchElement($element));
    }
}
