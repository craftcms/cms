<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue;

use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\Queue\Listeners\InjectQueueRunner;
use CraftCms\Cms\Queue\Listeners\StoreCompleted;
use CraftCms\Cms\Queue\Listeners\StoreFailed;
use CraftCms\Cms\Queue\Listeners\StoreJob;
use CraftCms\Cms\Queue\Listeners\StoreReserved;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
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

        // A queue worker runs many jobs in one process, and other processes can change the project config between them.
        // Sync jobs run inside the request or command that queued them, which still has unsaved changes.
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            if (! $event->job instanceof SyncJob) {
                app(PrepareCraftForNextOperation::class)->prepare(app());
            }
        });

        Event::listen(JobQueued::class, StoreJob::class);
        Event::listen(JobRetryRequested::class, StoreJob::class);
        Event::listen(JobProcessing::class, StoreReserved::class);
        Event::listen(JobProcessed::class, StoreCompleted::class);
        Event::listen(JobFailed::class, StoreFailed::class);
        Event::listen(RequestHandled::class, InjectQueueRunner::handle(...));

        // `queue:listen` runs each job in a `queue:work` child process with its own connections, and doesn’t query the
        // database itself. Close the connections Craft opened while booting so each worker doesn’t hold one idle.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if ($event->command !== 'queue:listen') {
                return;
            }

            foreach (DB::getConnections() as $connection) {
                if ($connection->transactionLevel() === 0) {
                    $connection->disconnect();
                }
            }
        });
    }
}
