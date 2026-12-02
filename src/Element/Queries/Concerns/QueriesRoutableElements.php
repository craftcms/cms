<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns;

use Closure;
use CraftCms\Cms\Element\Enums\ElementCapability;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Events\RoutableConditionResolving;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Database\Query\Builder;

/**
 * @internal
 */
trait QueriesRoutableElements
{
    /**
     * @var bool|null Whether the elements must be served as elements at their URIs in the queried sites.
     *
     * @used-by routable()
     */
    public ?bool $routable = null;

    /**
     * Applies the `routable` param. Called from `elementQueryBeforeQuery()`, after the query's site has been
     * normalized, so the condition uses the same sites as the `elements_sites.siteId` filter.
     *
     * @param  ElementQuery<*>  $elementQuery
     */
    protected function applyRoutableParams(ElementQuery $elementQuery): void
    {
        if ($elementQuery->routable === null) {
            return;
        }

        $sites = Sites::getAllSites(true);

        // A nested condition can leave the site to the query it's nested in, so it gets a branch for every site.
        if ($elementQuery->appliedSiteId !== null) {
            $sites = $sites->whereIn('id', Arr::wrap($elementQuery->appliedSiteId));
        }

        // Drafts, revisions and trashed elements are never served at their URIs, whatever their type (see Elements::getElementByUri()).
        $condition = fn (Builder $query) => $query
            ->whereNotNull('elements_sites.uri')
            ->whereNull(['elements.draftId', 'elements.revisionId', 'elements.dateDeleted'])
            ->where(function (Builder $query) use ($sites, $elementQuery) {
                $query->whereRaw('1 = 0');

                foreach ($sites as $site) {
                    event($event = new RoutableConditionResolving($elementQuery, $site, $elementQuery->routableCondition($site)));

                    $query->orWhere(fn (Builder $query) => $query
                        ->where('elements_sites.siteId', $site->id)
                        ->where($event->condition));
                }
            });

        if ($elementQuery->routable) {
            $elementQuery->where($condition);
        } else {
            $elementQuery->whereNot($condition);
        }
    }

    /**
     * Narrows the query results to {elements} that Craft serves as {elements} at their URIs in the queried sites.
     *
     * This doesn’t check the {elements}’ statuses; combine it with `status()`. Routes, templates or plugins at the
     * same paths can still answer before the {element} does.
     *
     * It reads the templates and routes configured for the {elements}, so it doesn’t see routes that `SetRoute`
     * listeners add or remove. Those plugins can adjust the condition with a `RoutableConditionResolving` listener.
     */
    #[ElementQueryParam(ElementQueryParamType::NullableBoolean, 'Narrows the query results to {elements} that are served as {elements} at their URIs.', requires: ElementCapability::Uris)]
    #[Gql(exclude: true)]
    public function routable(?bool $value = true): static
    {
        $this->routable = $value;

        return $this;
    }

    /**
     * Returns the condition for {elements} that have a page at their URIs in a site.
     *
     * Element types with URIs override this. By default, no {elements} match.
     *
     * The condition must be true or false for every row, never NULL: `routable(false)` negates it, and SQL's `NOT`
     * leaves NULL as NULL, which drops the row from both results. Guard nullable columns with `whereNotNull()`.
     *
     * @return Closure(Builder): mixed
     */
    protected function routableCondition(Site $site): Closure
    {
        return fn (Builder $query) => $query->whereRaw('1 = 0');
    }
}
