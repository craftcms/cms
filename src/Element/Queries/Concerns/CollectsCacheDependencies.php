<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Events\ElementQueryCacheTagsResolving;
use CraftCms\Cms\Release\Models\Release;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * @internal
 */
trait CollectsCacheDependencies
{
    /**
     * @var string[]|null
     *
     * @see getCacheTags()
     */
    private ?array $cacheTags = null;

    protected function initCollectsCacheDependencies(): void
    {
        $this->beforeQuery(static function (ElementQuery $elementQuery): void {
            $elementQuery->cacheTags = null;
        });
    }

    /**
     * Registers this query’s cache tags with the caches being collected, along with the time its result will next
     * change without a save.
     *
     * It’s called when the query is prepared, so it covers every way of running it against the database.
     *
     * @internal
     */
    protected function collectCacheDependencies(): void
    {
        $dependencyCollector = app(CacheDependencyCollector::class);

        if (! $dependencyCollector->isCollecting()) {
            return;
        }

        $dependencyCollector->addTags($this->getCacheTags());

        if (! $dependencyCollector->collectsNextStatusChange()) {
            return;
        }

        // A lookup that fails, such as on a condition that needs a join an event listener adds, leaves the cache to its
        // usual duration rather than breaking the request
        try {
            $date = $this->nextStatusChangeDate();
        } catch (QueryException $e) {
            Log::warning('Couldn’t look up when the results of an element query change status, so caches that use it will only refresh at their usual duration or when elements are saved. The query may depend on a table that an ElementQueryPreparing or ElementQueryPrepared listener joins.', [
                'elementType' => $this->elementType,
                'exception' => $e,
            ]);

            return;
        }

        if ($date) {
            $dependencyCollector->addStatusChangeDate($date);
        }
    }

    /**
     * Registers this query’s cache tags with the caches being collected, without its status changes, such as when
     * preparing the query aborts it and its empty result can only change on a save.
     *
     * @internal
     */
    protected function collectCacheTags(): void
    {
        $dependencyCollector = app(CacheDependencyCollector::class);

        if ($dependencyCollector->isCollecting()) {
            $dependencyCollector->addTags($this->getCacheTags());
        }
    }

    /**
     * @return string[]
     */
    public function getCacheTags(): array
    {
        if (! is_null($this->cacheTags)) {
            return $this->cacheTags;
        }

        $modelClass = $this->elementType;

        $this->cacheTags = [
            'element',
            "element::{$modelClass}",
        ];

        // Drafts join or leave a release without being saved
        if ($this->releaseId !== null) {
            $this->cacheTags[] = Release::CACHE_TAG;
        }

        // If (<= 100) specific IDs were requested, then use those
        if (is_numeric($this->id) ||
            (is_array($this->id) && count($this->id) <= 100 && Arr::isNumeric($this->id))
        ) {
            array_push($this->cacheTags, ...array_map(fn ($id): string => "element::$id", Arr::wrap($this->id)));

            return $this->cacheTags;
        }

        $queryTags = $this->cacheTags();

        event($event = new ElementQueryCacheTagsResolving($this, $queryTags));

        $queryTags = $event->tags;

        if (! empty($queryTags)) {
            if ($this->drafts !== false) {
                $queryTags[] = 'drafts';
            }

            if ($this->revisions !== false) {
                $queryTags[] = 'revisions';
            }
        } else {
            $queryTags[] = '*';
        }

        foreach ($queryTags as $tag) {
            // tags can be provided fully-formed, or relative to the element type
            if (! str_starts_with((string) $tag, 'element::')) {
                $tag = sprintf('element::%s::%s', $this->elementType, $tag);
            }

            $this->cacheTags[] = $tag;
        }

        return $this->cacheTags;
    }

    /**
     * Registers this query’s cache tags, and its elements’ expiry dates, with the caches being collected when its
     * result comes from elements that were already loaded rather than from the database.
     *
     * Unlike [[collectCacheDependencies()]], this doesn’t look up when other elements’ statuses change, such as when a pending
     * entry that would join the result goes live. That would run a query, which loading the elements in advance avoids.
     *
     * @internal
     *
     * @param  iterable<ElementInterface>  $elements
     */
    protected function collectLoadedElementDependencies(iterable $elements): void
    {
        $dependencyCollector = app(CacheDependencyCollector::class);

        if (! $dependencyCollector->isCollecting()) {
            return;
        }

        $dependencyCollector->addTags($this->getCacheTags());

        foreach ($elements as $element) {
            $dependencyCollector->addElementExpiry($element);
        }
    }

    /**
     * Returns when this query’s result will next change without any element being saved, such as when a pending entry
     * goes live, or `null` if it won’t.
     *
     * It’s called while caches are being collected, which expire at the start of that date’s minute, as entry queries
     * treat “now” as the end of the current minute. For element types that compare statuses to the exact time, the
     * cache isn’t stored during the rest of the minute before a change.
     *
     * Look dates up with [[nextColumnDate()]], which keeps a lookup that fails from breaking the query.
     */
    protected function nextStatusChangeDate(): ?DateTimeInterface
    {
        return null;
    }

    /**
     * Returns the earliest value of a date column after the given time among the elements this query could match with
     * the given statuses, on any of the sites it queries, for [[nextStatusChangeDate()]].
     *
     * The lookup leaves out the query’s search, which it would otherwise repeat, and its selects, orders, limit, offset,
     * groups, and unions. So it can find a date for an element that wouldn’t make the result, which only expires a
     * cache early, and it misses elements that only a union adds.
     *
     * The lookup prepares a copy of the query without dispatching its [[ElementQueryPreparing]] and
     * [[ElementQueryPrepared]] events. Params listeners set on the query still apply, but changes they make to the query
     * builder, such as joins and conditions, don’t. When those changes narrow the result, the lookup can find a date
     * for an element that wouldn’t make the result, or fail and leave the cache to its usual duration. When they widen
     * it, such as with an `orWhere()`, the lookup can miss an element that would join the result, leaving the cache
     * stale until its usual duration.
     *
     * @param  string[]  $statuses
     * @param  string  $column  A qualified database column, such as `entries.postDate`
     */
    protected function nextColumnDate(array $statuses, string $column, DateTimeInterface $after): ?DateTimeInterface
    {
        $query = (clone $this)->status($statuses)->search(null)->unique(false);
        $query->preparesSilently = true;

        // The prepared query keeps its own conditions grouped, so the date condition applies to all of them.
        // Ordering by the date lets the database stop at the first match.
        // Subqueries, such as relatedTo() ones, would collect their own cache tags, so nothing is collected.
        $lookUp = function (self $query) use ($column, $after): mixed {
            /** @var Connection $connection */
            $connection = $query->query->getConnection();
            $value = fn () => app(CacheDependencyCollector::class)->withoutCollecting(fn () => $query->toBase()
                ->cloneWithout(['columns', 'orders', 'limit', 'offset', 'groups', 'havings', 'unions', 'unionLimit', 'unionOffset', 'unionOrders', 'lock'])
                ->cloneWithoutBindings(['select', 'order', 'groupBy', 'having', 'union', 'unionOrder'])
                ->where($column, '>', Query::prepareDateForDb($after))
                ->orderBy($column)
                ->value($column));

            // A failed query aborts a Postgres transaction, so run the lookup in a savepoint, released after it
            if (! $connection->isPgsql() || $connection->transactionLevel() === 0) {
                return $value();
            }

            // The savepoint statements count as writes, which would send a sticky connection's later reads to the primary
            $modified = $connection->hasModifiedRecords();
            $connection->unprepared('SAVEPOINT craft_status_lookup');

            try {
                $result = $value();
            } catch (QueryException $e) {
                $connection->unprepared('ROLLBACK TO SAVEPOINT craft_status_lookup');

                throw $e;
            } finally {
                $connection->unprepared('RELEASE SAVEPOINT craft_status_lookup');
                $connection->setRecordModificationState($modified);
            }

            return $result;
        };

        // The structure join keeps MySQL from reading the date index in order, so leave it out when nothing set on
        // the query needs it. A condition a beforeQuery() callback adds can still need it, so if the
        // lookup fails without the join, try again with it.
        $skipsStructure = $query->query->wheres === [] && ! $query->usesStructureParams();

        try {
            $date = $lookUp($skipsStructure ? (clone $query)->withStructure(false) : $query);
        } catch (QueryException $e) {
            if (! $skipsStructure) {
                throw $e;
            }

            $date = $lookUp($query);
        }

        return DateTimeHelper::toDateTime($date) ?: null;
    }

    /**
     * Returns any cache invalidation tags that caches involving this element query should use as dependencies.
     *
     * Use the most specific tag(s) possible to reduce the likelihood of pointless cache clearing.
     *
     * When elements are created/updated/deleted, their [[ElementInterface::getCacheTags()]] method will be called,
     * and any caches that have those tags listed as dependencies will be invalidated.
     *
     * @return string[]
     */
    protected function cacheTags(): array
    {
        return [];
    }
}
