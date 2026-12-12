<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tags and expiry dates for whatever Craft is caching, and invalidation of the caches tagged with them.
 *
 * ```php
 * app(Caches::class)->addTags('my-plugin:nav');
 * ```
 *
 * Element queries add the tags and expiry dates of the elements they return. Tags and expiry dates go to every
 * collection that's open: a `{% cache %}` block, which stores them and adds them again on a cache hit, a GraphQL
 * result, a {@see collect()} call, and the response's collection, which cache integrations read with
 * {@see ResponseCacheability}. Outside any collection, they go nowhere.
 *
 * Craft uses some tags for its own caches: `element`, tags that start with `element::`, `template` and `graphql`.
 * Adding one of them to a cache ties it to Craft's caches, and invalidating one clears far more than intended. Plugins
 * should prefix their tags, such as `my-plugin:nav`.
 *
 * {@see ElementCaches} invalidates element tags when elements change. Every invalidation fires
 * {@see CacheTagsInvalidated}, which cache integrations purge on.
 *
 * @since 6.0.0
 */
#[Singleton]
class Caches
{
    /**
     * The most tags a failed invalidation keeps pending for a retry. Larger batches are dropped, so a cache store
     * that keeps failing doesn't make every later flush retry a growing set.
     */
    private const int MAX_RETRIED_TAGS = 1000;

    private int $deferDepth = 0;

    /**
     * Tags waiting to be invalidated. Caches tagged with them are bypassed until then.
     *
     * @var array<string, true>
     */
    private array $pendingTags = [];

    private static bool $registeredShutdownFlush = false;

    /**
     * Adds tags to every open collection.
     *
     * @param  string|list<string>  $tags
     */
    public function addTags(string|array $tags): void
    {
        $this->collector()->collectTags((array) $tags);
    }

    /**
     * Adds an expiry date to every open collection. Each keeps the earliest one. Dates in the past are ignored.
     *
     * For content that's only valid for this render, call {@see noCache()}.
     */
    public function addExpiryDate(DateTimeInterface $expiryDate): void
    {
        $this->collector()->setExpiryDate($expiryDate);
    }

    /**
     * Keeps every open collection from being stored, like `Cache-Control: no-store`, for content that's only valid for
     * this render, such as a link to an image transform that hasn't been generated yet.
     *
     * It expires the collections now, so it can't be undone. Craft doesn't store a collection that has expired:
     * `{% cache %}` blocks and GraphQL results are skipped, responses on Craft's routes get no-cache headers, and
     * {@see ResponseCacheability::isCacheable()} returns `false`.
     */
    public function noCache(): void
    {
        $this->addExpiryDate(now());
    }

    /**
     * Adds an element's tags, and its expiry date if it has one, to every open collection.
     */
    public function addElement(ElementInterface $element): void
    {
        $this->collector()->collectElement($element);
    }

    /**
     * Runs a callback and returns its result with the tags and earliest expiry date added while it ran.
     *
     * ```php
     * ['result' => $html, 'tags' => $tags, 'expiryDate' => $expiryDate] = app(Caches::class)->collect(
     *     fn () => $this->render(),
     * );
     * ```
     *
     * Collections nest: what an inner collection collects also goes to the ones around it, such as the response's.
     * Collection stops when the callback returns or throws.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  bool  $withNextStatusChange  Whether element queries should run an extra query to find when their results
     *                                      will next change without a save, such as when a pending entry goes live.
     *                                      Pass `false` when the result won't be cached, to skip those queries. The
     *                                      expiry dates of the elements they return still count, and the queries still
     *                                      run when an enclosing collection collects them.
     * @return array{result: T, tags: list<string>, expiryDate: DateTimeImmutable|null}
     */
    public function collect(callable $callback, bool $withNextStatusChange = true): array
    {
        $collector = $this->collector();
        $collector->startCollecting($withNextStatusChange);

        try {
            $result = $callback();
        } finally {
            [$tags, $expiryDate] = $collector->stopCollecting();
        }

        return ['result' => $result, 'tags' => $tags, 'expiryDate' => $expiryDate];
    }

    /**
     * Returns whether any collection is open.
     */
    public function isCollecting(): bool
    {
        return $this->collector()->isCollecting();
    }

    /**
     * Invalidates the caches tagged with any of the given tags.
     *
     * This clears `{% cache %}` blocks and data caches that depend on them, and fires {@see CacheTagsInvalidated} so
     * cache integrations can purge the HTTP caches of the responses tagged with them. Inside a database transaction
     * or a {@see deferInvalidations()} call, the caches are cleared once it ends.
     *
     * @param  string|list<string>  $tags
     * @return list<string> The tags that were invalidated, without empty strings and duplicates
     */
    public function invalidateTags(string|array $tags): array
    {
        $tags = self::normalizeTags((array) $tags);

        if ($tags === []) {
            return [];
        }

        $this->queueInvalidations($tags);

        event(new CacheTagsInvalidated($tags));

        return $tags;
    }

    /**
     * Invalidates the caches tagged with any of the given tags like {@see invalidateTags()}, but right away, even
     * inside a database transaction or a {@see deferInvalidations()} call, and throws if the cache store fails. For
     * places where someone asked for the caches to be cleared and should hear if they weren't.
     *
     * If the cache store fails, the tags stay pending for the next flush, unless there were more than 1,000.
     *
     * @param  string|list<string>  $tags
     *
     * @throws Throwable if the cache store fails
     *
     * @internal
     */
    public function invalidateTagsOrFail(string|array $tags): void
    {
        $tags = self::normalizeTags((array) $tags);

        if ($tags === []) {
            return;
        }

        try {
            TagDependency::invalidate($tags);
        } catch (Throwable $e) {
            $this->retryLater($tags);

            throw $e;
        } finally {
            event(new CacheTagsInvalidated($tags));
        }
    }

    /**
     * Runs a callback, collecting the cache tags it invalidates, and invalidates each one once after it returns.
     *
     * Nested calls defer to the outermost one. Tags are never invalidated while a database transaction is open:
     * they stay pending until it commits. If it rolls back, they stay pending until the next flush or the end of
     * the request or queue job.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function deferInvalidations(callable $callback): mixed
    {
        $this->deferDepth++;

        try {
            return $callback();
        } finally {
            if (--$this->deferDepth === 0) {
                $this->flushPendingInvalidations();
            }
        }
    }

    /**
     * Returns whether any of the given cache tags, or any tags at all when none are given, are waiting to be
     * invalidated.
     *
     * Caches tagged with them are stale, so they shouldn't be read or written until the tags are invalidated. Caches
     * with dependencies whose tags can't be read, such as an `AnyDependency`, may be stale while any tags are pending.
     *
     * @param  string[]|null  $tags
     */
    public function hasPendingInvalidations(?array $tags = null): bool
    {
        if ($this->pendingTags === []) {
            return false;
        }

        return $tags === null || array_any($tags, fn ($tag) => isset($this->pendingTags[$tag]));
    }

    /**
     * Marks tags pending and invalidates them now, or once the open database transaction commits or the
     * {@see deferInvalidations()} call returns. Fires no event.
     *
     * @param  list<string>  $tags
     *
     * @internal
     */
    public function queueInvalidations(array $tags): void
    {
        $this->markPending($tags);

        if ($this->deferDepth === 0) {
            $this->flushPendingInvalidations();
        }
    }

    /**
     * Returns whether a {@see deferInvalidations()} call is collecting invalidations.
     *
     * @internal
     */
    public function isDeferring(): bool
    {
        return $this->deferDepth > 0;
    }

    /**
     * Invalidates the pending tags now, or once the open database transaction commits.
     *
     * @internal
     */
    public function flushPendingInvalidations(): void
    {
        if ($this->pendingTags !== []) {
            // Runs right away unless a transaction is open
            DB::afterCommit($this->invalidatePendingTags(...));
        }
    }

    /**
     * Invalidates the tags collected so far before an operation tells listeners that it has finished, unless a
     * wider {@see deferInvalidations()} call is still collecting. Like every flush, it waits for an open
     * transaction to commit.
     *
     * @internal
     */
    public function flushBeforeFinalEvent(): void
    {
        if ($this->deferDepth <= 1) {
            $this->flushPendingInvalidations();
        }
    }

    /**
     * Invalidates the pending tags now, whether or not a transaction is open.
     *
     * If the cache store fails, the error is reported and, unless there were more than 1,000 tags, they stay
     * pending for the next flush. This often runs after a commit, where throwing would tell the caller that a saved
     * change had failed.
     *
     * @internal
     */
    public function invalidatePendingTags(): void
    {
        if ($this->pendingTags === []) {
            return;
        }

        $tags = array_keys($this->pendingTags);
        $this->pendingTags = [];

        try {
            TagDependency::invalidate($tags);
        } catch (Throwable $e) {
            $this->retryLater($tags);
            report($e);
        }
    }

    /**
     * Resolved each time, because the collector is scoped to the request and this is a singleton.
     */
    private function collector(): DependencyCollector
    {
        return app(DependencyCollector::class);
    }

    /**
     * Keeps tags the cache store failed to clear pending for the next flush, unless there are too many to retry.
     *
     * @param  list<string>  $tags
     */
    private function retryLater(array $tags): void
    {
        if (count($tags) <= self::MAX_RETRIED_TAGS) {
            $this->markPending($tags);
        }
    }

    /**
     * @param  list<string>  $tags
     */
    private function markPending(array $tags): void
    {
        foreach ($tags as $tag) {
            $this->pendingTags[$tag] = true;
        }

        if (! self::$registeredShutdownFlush) {
            // In case the process exits or hits a fatal error before the tags are invalidated. Registered once per
            // process, and resolves the service when it runs, so it doesn't keep Octane sandboxes' instances alive.
            register_shutdown_function(static function (): void {
                try {
                    app(self::class)->invalidatePendingTags();
                } catch (Throwable) {
                    // The app may already be gone
                }
            });
            self::$registeredShutdownFlush = true;
        }
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    private static function normalizeTags(array $tags): array
    {
        return array_values(array_unique(array_filter(array_map(strval(...), $tags), fn (string $tag) => $tag !== '')));
    }
}
