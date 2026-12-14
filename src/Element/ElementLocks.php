<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Cache\Lock;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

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
     * @var array<string,Lock> The locks this process holds, by name
     */
    private array $locks = [];

    /**
     * @var array<string,DatabaseTransactionRecord> The transactions that locks are held until the end of
     */
    private array $lockTransactions = [];

    /**
     * Runs a callback while holding an element’s lock.
     *
     * Pass the element being written. To write a canonical element from one of its drafts or revisions,
     * pass the canonical element or its ID. Unsaved elements have nothing to lock, so the callback runs
     * right away.
     *
     * When called inside a database transaction, the lock is held until the transaction commits or rolls
     * back, so other processes don’t read the element’s uncommitted state.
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

        if ($id === null) {
            return $callback();
        }

        $name = "element:$id";

        if (! $this->acquireLock($name, $id, $waitSeconds)) {
            return $callback();
        }

        $lock = $this->locks[$name];

        try {
            return $callback();
        } finally {
            $release = function () use ($name, $lock) {
                if (($this->locks[$name] ?? null) === $lock) {
                    $this->releaseLock($name);
                }
            };

            // Register on the root transaction itself, since DB::afterRollBack() would register on the
            // innermost one, and rolling back a savepoint would then release the lock too early.
            if ($transaction = $this->rootTransaction()) {
                $this->lockTransactions[$name] = $transaction;
                $transaction->addCallback($release);
                $transaction->addCallbackForRollback($release);
            } else {
                $release();
            }
        }
    }

    /**
     * Gets a lock or throws, unless this process already holds it.
     *
     * @return bool Whether this call acquired the lock, and must release it
     */
    private function acquireLock(string $name, int $id, int $waitSeconds): bool
    {
        if (isset($this->locks[$name])) {
            // A transaction-scoped lock outlives its transaction when an earlier after-commit callback throws,
            // as Laravel then skips the rest, so release it once the transaction it was held for has ended.
            $transaction = $this->lockTransactions[$name] ?? null;

            if ($transaction === null || $this->rootTransaction() === $transaction) {
                $this->ensureStillHeld($name, $id);

                return false;
            }

            $this->releaseLock($name);
        }

        /** @var Lock $lock */
        $lock = Cache::lock($name, self::TTL);

        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException $exception) {
            throw new LockTimeoutException("Could not acquire a lock to save the element: $id.", previous: $exception);
        }

        $this->locks[$name] = $lock;

        return true;
    }

    /**
     * Extends a held lock, or throws if it expired, since another process may have taken it since.
     */
    private function ensureStillHeld(string $name, int $id): void
    {
        $lock = $this->locks[$name];

        try {
            $held = $lock->refresh();
        } catch (RuntimeException) {
            // Not every cache store can extend a lock
            $held = $lock->isOwnedByCurrentProcess();
        }

        if (! $held) {
            throw new LockTimeoutException("The lock to save the element expired before saving finished: $id.");
        }
    }

    /**
     * Returns the outermost open transaction whose commit runs after-commit callbacks.
     */
    private function rootTransaction(): ?DatabaseTransactionRecord
    {
        $connection = DB::connection()->getName();

        return app('db.transactions')
            ->callbackApplicableTransactions()
            ->first(fn (DatabaseTransactionRecord $transaction) => $transaction->connection === $connection);
    }

    private function releaseLock(string $name): void
    {
        $this->locks[$name]->release();
        unset($this->locks[$name], $this->lockTransactions[$name]);
    }
}
