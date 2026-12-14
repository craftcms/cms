<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cache;

use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Collects cache tags and expiry dates and invalidates caches by tag.
 *
 * ```php
 * app(Caches::class)->addTags('my-plugin:nav');
 * ```
 *
 * Element queries add tags and expiry dates to every open collection. Template blocks and GraphQL results
 * replay those dependencies on cache hits. HTTP cache integrations read them from {@see ResponseCacheability}.
 *
 * Prefix plugin tags to avoid invalidating Craft's own caches (`element`, `element::*`, `template` and `graphql`).
 *
 * {@see ElementCaches} invalidates element tags when elements change. Integrations can listen for
 * {@see CacheTagsInvalidated} to purge their own caches.
 *
 * @since 6.0.0
 */
#[Singleton]
class Caches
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
     * Adds tags to every open collection.
     *
     * @param  string|list<string>  $tags
     */
    public function addTags(string|array $tags): void
    {
        $this->collections()->collectTags((array) $tags);
    }

    /**
     * Adds an expiry date to every open collection. Each keeps the earliest one. Dates in the past are ignored.
     *
     * For content that's only valid for this render, call {@see noCache()}.
     */
    public function addExpiryDate(DateTimeInterface $expiryDate): void
    {
        $this->collections()->setExpiryDate($expiryDate);
    }

    /**
     * Expires all open collections immediately. Use this for content that's only valid for this render,
     * such as a temporary image transform URL. A later expiry date can't undo it.
     *
     * Craft skips storing the template block or GraphQL result. For an expired response,
     * {@see ResponseCacheability::isCacheable()} returns `false` and Craft routes send no-cache headers.
     */
    public function noCache(): void
    {
        $this->collections()->noCache();
    }

    /**
     * Adds an element's tags, and its expiry date if it has one, to every open collection.
     */
    public function addElement(ElementInterface $element): void
    {
        $this->collections()->collectElement($element);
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
     * Enclosing collections also receive these dependencies. Collection stops when the callback returns or throws.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  bool  $withNextStatusChange  Whether to query for the next status change, such as a pending entry going live.
     *                                      Pass `false` to skip the lookup unless an enclosing collection needs it.
     *                                      Expiry dates on loaded elements still count.
     * @return array{result: T, tags: list<string>, expiryDate: DateTimeImmutable|null}
     */
    public function collect(callable $callback, bool $withNextStatusChange = true): array
    {
        $collections = $this->collections();
        $collection = $collections->start($withNextStatusChange);

        try {
            $result = $callback();
        } finally {
            $collections->end($collection);
        }

        return ['result' => $result, 'tags' => $collection->getTags(), 'expiryDate' => $collection->getExpiryDate()];
    }

    /**
     * Returns whether any collection is open.
     */
    public function isCollecting(): bool
    {
        return $this->collections()->isCollecting();
    }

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

        $this->queueInvalidations($tags);

        event(new CacheTagsInvalidated($tags));

        return $tags;
    }

    /**
     * Clears tagged entries immediately, even inside a transaction or {@see deferInvalidations()}.
     * Use this instead of {@see invalidateTags()} when the caller needs to report a failure to the user.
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
                $this->flushPendingInvalidations();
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
            $this->flushPendingInvalidations();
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
     * Resolve the request's collections on each call because this service is a singleton.
     */
    private function collections(): DependencyCollections
    {
        return app(DependencyCollections::class);
    }

    /**
     * Requeues a failed batch if it fits within the retry limit.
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
        return array_values(array_unique(array_filter(array_map(strval(...), $tags), fn (string $tag) => $tag !== '')));
    }
}
