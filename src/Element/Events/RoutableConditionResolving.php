<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Events;

use Closure;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Site\Data\Site;
use Illuminate\Database\Query\Builder;

/**
 * Dispatched for each queried site when an element query applies its `routable` param.
 *
 * Plugins that route elements with `SetRoute` listeners can replace `$condition` to add or remove those elements:
 *
 * ```php
 * Event::listen(function (RoutableConditionResolving $event) use ($sectionId) {
 *     if ($event->query instanceof EntryQuery) {
 *         $condition = $event->condition;
 *         $event->condition = fn (Builder $query) => $query
 *             ->where($condition)
 *             ->orWhere(fn (Builder $query) => $query
 *                 ->whereNotNull('entries.sectionId')
 *                 ->where('entries.sectionId', $sectionId));
 *     }
 * });
 * ```
 *
 * The condition must be true or false for every row, never NULL, because `routable(false)` negates it. Guard
 * nullable columns with `whereNotNull()`.
 *
 * @since 6.0.0
 */
class RoutableConditionResolving
{
    public function __construct(
        /** @var ElementQuery<*> The query the `routable` param is applied to. */
        public ElementQuery $query,

        /** The site the condition applies to. */
        public Site $site,

        /** @var Closure(Builder): mixed The condition for elements that have a page at their URIs in the site. */
        public Closure $condition,
    ) {}
}
