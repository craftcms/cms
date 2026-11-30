<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\BulkOp;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\BulkOp\Events\BulkOpCompleted;
use CraftCms\Cms\Element\BulkOp\Events\BulkOpStarting;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\ConnectionInterface;

/**
 * @since 6.0.0
 */
#[Scoped]
class BulkOps
{
    /**
     * @var list<string>
     */
    private array $activeKeys = [];

    /**
     * Keys that were ended and not started again. This relies on the service being scoped,
     * so it's reset between queued jobs and requests.
     *
     * @var array<string, true>
     */
    private array $endedKeys = [];

    public function __construct(
        private readonly ConnectionInterface $connection,
    ) {}

    /**
     * @return string[]
     */
    public function activeKeys(): array
    {
        return $this->activeKeys;
    }

    public function start(?string $key = null): string
    {
        $key ??= Str::random(10);
        unset($this->endedKeys[$key]);

        event(new BulkOpStarting($key));

        $this->resume($key);

        return $key;
    }

    public function resume(string $key): void
    {
        if (in_array($key, $this->activeKeys, true)) {
            return;
        }

        $this->activeKeys[] = $key;
    }

    public function end(string $key): void
    {
        // Ending a key that's already ended, and not started again, does nothing
        if (isset($this->endedKeys[$key])) {
            return;
        }

        $this->endedKeys[$key] = true;
        $this->activeKeys = Arr::exceptValues($this->activeKeys, $key, true);

        event(new BulkOpCompleted($key));

        if ($this->shouldBypassPersistence()) {
            return;
        }

        $this->connection
            ->table(Table::ELEMENTS_BULKOPS)
            ->where('key', $key)
            ->delete();
    }

    public function trackElement(ElementInterface $element): void
    {
        if (empty($this->activeKeys)) {
            return;
        }

        if ($this->shouldBypassPersistence()) {
            return;
        }

        $timestamp = Query::prepareDateForDb(now());

        foreach ($this->activeKeys() as $key) {
            $this->connection
                ->table(Table::ELEMENTS_BULKOPS)
                ->upsert([
                    'elementId' => $element->id,
                    'key' => $key,
                    'timestamp' => $timestamp,
                ], ['elementId', 'key']);
        }
    }

    public function ensure(callable $callback): mixed
    {
        if (! empty($this->activeKeys)) {
            return $callback();
        }

        $key = $this->start();

        try {
            return $callback();
        } finally {
            $this->end($key);
            // Its key is random, so it won't be ended again
            unset($this->endedKeys[$key]);
        }
    }

    public function defer(string $event, callable $handler, mixed $data = null, ?string $watchKey = null): void
    {
        app(BulkOpDeferrals::class)->defer($event, $handler, $data, $watchKey);
    }

    private function shouldBypassPersistence(): bool
    {
        if (app()->runningInConsole()) {
            return false;
        }

        return request()->actionSegments() === ['app', 'update'];
    }
}
