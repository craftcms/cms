<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Invalidates caches by tag. Use {@see CacheDependencyCollector::addTags()} to tag content as it renders.
 *
 * {@see ElementCaches} invalidates element tags when elements change. Integrations can listen for
 * {@see CacheTagsInvalidated} to purge their own caches.
 *
 * @since 6.0.0
 */
#[Singleton]
class CacheInvalidator
{
    /**
     * Limit the retry queue so it can't grow indefinitely while the cache store is down.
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
     * Invalidates the caches tagged with any of the given tags.
     *
     * Fires {@see CacheTagsInvalidated} immediately. Craft waits for the outermost {@see deferInvalidations()}
     * call to finish and any open transaction to commit before clearing the tagged entries.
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

        $this->queueTags($tags);

        event(new CacheTagsInvalidated($tags));

        return $tags;
    }

    /**
     * Clears tagged entries immediately, even inside a transaction or {@see deferInvalidations()}.
     * Use this instead of {@see invalidateTags()} when the caller needs to report a failure to the user.
     *
     * If the cache store fails, the tags stay pending unless they would push the queue past 1,000 tags.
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
     * Batches invalidations during the callback and flushes each tag once, even if the callback throws.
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
                $this->flush();
            }
        }
    }

    /**
     * Checks for pending invalidations among the given tags. Omit the argument to check all tags.
     *
     * Skip reads and writes for entries with pending tags. If a dependency hides its tags, as `AnyDependency`
     * does, treat the entry as stale while any invalidation is pending.
     *
     * @param  string[]|null  $tags
     */
    public function hasPending(?array $tags = null): bool
    {
        if ($this->pendingTags === []) {
            return false;
        }

        return $tags === null || array_any($tags, fn ($tag): bool => isset($this->pendingTags[$tag]));
    }

    /**
     * Marks tags pending and invalidates them now, or once the open database transaction commits or the
     * {@see deferInvalidations()} call returns. Fires no event.
     *
     * @param  list<string>  $tags
     *
     * @internal
     */
    public function queueTags(array $tags): void
    {
        $this->markPending($tags);

        if ($this->deferDepth === 0) {
            $this->flush();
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
    public function flush(): void
    {
        if ($this->pendingTags !== []) {
            DB::afterCommit($this->invalidatePendingTags(...));
        }
    }

    /**
     * Flushes pending tags before the operation's final event. An enclosing {@see deferInvalidations()}
     * call or an open transaction still delays the flush.
     *
     * @internal
     */
    public function flushBeforeFinalEvent(): void
    {
        if ($this->deferDepth <= 1) {
            $this->flush();
        }
    }

    /**
     * Invalidates the pending tags now, whether or not a transaction is open.
     *
     * Report failures without throwing. After a commit, an exception would make a successful save look like
     * a failure. Keep batches of up to 1,000 tags for the next flush.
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
     * Requeues a failed batch if it fits within the retry limit.
     *
     * @param  list<string>  $tags
     */
    private function retryLater(array $tags): void
    {
        if (count($tags) > self::MAX_RETRIED_TAGS) {
            return;
        }

        if (count($this->pendingTags + array_fill_keys($tags, true)) <= self::MAX_RETRIED_TAGS) {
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
            // Flush on early exit or fatal error. Resolve the service at shutdown to avoid retaining an Octane sandbox.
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
        return array_values(array_unique(array_filter(array_map(strval(...), $tags), fn (string $tag): bool => $tag !== '')));
    }
}
