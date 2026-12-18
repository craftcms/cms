<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue;

use CraftCms\Cms\Queue\Listeners\StoreCompleted;
use CraftCms\Cms\Queue\Listeners\StoreFailed;
use CraftCms\Cms\Queue\Listeners\StoreJob;
use CraftCms\Cms\Queue\Listeners\StoreReserved;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class QueueServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->ensureRetryAfterExceedsJobTimeout();
    }

    private function ensureRetryAfterExceedsJobTimeout(): void
    {
        /** @var array<string, array<string, mixed>> $connections */
        $connections = config('queue.connections');

        foreach ($connections as $name => $connection) {
            if (! array_key_exists('retry_after', $connection)) {
                continue;
            }

            $connections[$name]['retry_after'] = max(360, (int) $connection['retry_after']);
        }

        config()->set('queue.connections', $connections);
    }

    public function boot(): void
    {
        // SyncJob::getQueue() always returns 'sync', even when pushOn() specified a queue.
        Queue::createPayloadUsing(static fn (?string $connection, ?string $queue): array => $queue !== null && config("queue.connections.$connection.driver") === 'sync'
            ? ['craftQueue' => $queue]
            : []);

        Event::listen(JobQueued::class, StoreJob::class);
        Event::listen(JobRetryRequested::class, StoreJob::class);
        Event::listen(JobProcessing::class, StoreReserved::class);
        Event::listen(JobProcessed::class, StoreCompleted::class);
        Event::listen(JobFailed::class, StoreFailed::class);
        Event::listen(Looping::class, fn (Looping $event) => $this->app->make(QueueWorkerHeartbeat::class)->record($event->connectionName, $event->queue));
    }
}
