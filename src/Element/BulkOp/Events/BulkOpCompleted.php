<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\BulkOp\Events;

/**
 * Batched element jobs also dispatch it when they're cancelled or fail partway through, including
 * when their first batch fails before its BulkOpStarting event. If a failed job is retried from the
 * Queue Manager, BulkOpStarting and BulkOpCompleted can be dispatched again for the same key.
 *
 * @since 6.0.0
 */
class BulkOpCompleted
{
    public function __construct(
        public string $key,
    ) {}
}
