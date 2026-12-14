<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Serializes writes to an element across requests, queue jobs, and console commands.
 *
 * Craft holds an element’s lock while it saves the element, and holds the canonical element’s lock while it
 * applies a draft, reverts to a revision, or merges canonical changes into a draft. Wrap your own writes in
 * [[withLock()]] to coordinate with them:
 *
 * ```php
 * app(ElementLocks::class)->withLock($entry, fn () => Elements::saveElement($entry), waitSeconds: 10);
 * ```
 *
 * A process can take a lock it already holds, so calling Craft APIs that lock the same element from within
 * the callback is safe.
 *
 * @since 6.0.0
 */
#[Scoped]
class ElementLocks
{
    /**
     * @var int How many seconds a lock lasts if its holder dies without releasing it
     */
    private const int TTL = 60;

    /**
     * @var array<string,true> The lock names this process holds
     */
    private array $held = [];

    /**
     * Runs a callback while holding an element’s lock.
     *
     * Pass the element being written. To write a canonical element from one of its drafts or revisions,
     * pass the canonical element or its ID. Unsaved elements have nothing to lock, so the callback runs
     * right away.
     *
     * @template T
     *
     * @param  ElementInterface|int|null  $element  The element or element ID
     * @param  callable(): T  $callback
     * @param  int  $waitSeconds  How long to wait for another process to release the lock
     * @return T
     *
     * @throws LockTimeoutException if the lock isn’t released in time
     */
    public function withLock(ElementInterface|int|null $element, callable $callback, int $waitSeconds = 0): mixed
    {
        $id = $element instanceof ElementInterface ? $element->id : $element;
        $name = "element:$id";

        if ($id === null || isset($this->held[$name])) {
            return $callback();
        }

        $acquired = false;

        try {
            return Cache::lock($name, self::TTL)->block($waitSeconds, function () use ($name, $callback, &$acquired) {
                $acquired = true;
                $this->held[$name] = true;

                try {
                    return $callback();
                } finally {
                    unset($this->held[$name]);
                }
            });
        } catch (LockTimeoutException $exception) {
            if ($acquired) {
                throw $exception;
            }

            throw new LockTimeoutException("Could not acquire a lock to save the element: $id.", previous: $exception);
        }
    }
}
