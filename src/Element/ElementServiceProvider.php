<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Activity\DraftActivity;
use CraftCms\Cms\Activity\ElementWriteActivity;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\BulkOp\BulkOpDeferrals;
use CraftCms\Cms\Element\BulkOp\Events\BulkOpCompleted;
use CraftCms\Cms\Element\Commands\DeleteAllOfTypeCommand;
use CraftCms\Cms\Element\Commands\DeleteCommand;
use CraftCms\Cms\Element\Commands\Resave\ResaveAddressesCommand;
use CraftCms\Cms\Element\Commands\Resave\ResaveAllCommand;
use CraftCms\Cms\Element\Commands\Resave\ResaveAssetsCommand;
use CraftCms\Cms\Element\Commands\Resave\ResaveEntriesCommand;
use CraftCms\Cms\Element\Commands\Resave\ResaveUsersCommand;
use CraftCms\Cms\Element\Commands\RestoreCommand;
use CraftCms\Cms\Element\Commands\SyncEloquentElementsCommand;
use CraftCms\Cms\Element\Commands\UpdateElementStatusesCommand;
use CraftCms\Cms\Element\Eloquent\EloquentElements;
use CraftCms\Cms\Element\Listeners\BroadcastElementChanges;
use CraftCms\Cms\Support\Facades\Updates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class ElementServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // From register(), so Eloquent element types' routes come before the Yii adapter's
        // control panel catch-all, which it also adds once the app has booted
        $this->app->booted(fn () => $this->app->make(EloquentElements::class)->registerRoutes());
    }

    public function boot(): void
    {
        Event::subscribe(DraftActivity::class);
        Event::subscribe(ElementWriteActivity::class);
        Event::subscribe(BroadcastElementChanges::class);
        Event::subscribe(ElementStatuses::class);
        Event::listen(BulkOpCompleted::class, fn (BulkOpCompleted $event) => app(BulkOpDeferrals::class)->replay($event->key));

        // Resolved while the app boots, so every Octane sandbox shares this instance and its pending tags, rather than
        // one sandbox creating its own and losing its pending tags when Octane discards it
        app(ElementCaches::class);

        app()->terminating(function () {
            app(ElementCaches::class)->invalidatePendingTags();
            app(BulkOpDeferrals::class)->persistPending();
        });

        // A queue worker only terminates when it stops, and a bulk op can end in a job on another worker.
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function (JobProcessed|JobExceptionOccurred $event): void {
            if (! $event->job instanceof SyncJob) {
                app(ElementCaches::class)->invalidatePendingTags();
                app(BulkOpDeferrals::class)->persistPending();
            }
        });

        // Runs the same code as the craft:update-element-statuses command, in the scheduler’s process
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule
                ->call(fn (): int => app(ElementStatuses::class)->updateScheduled())
                ->when(function (): bool {
                    // Until the migration updates stored statuses, every outdated one would look like a new change
                    if (! Cms::isInstalled() || Updates::isCraftUpdatePending()) {
                        return false;
                    }

                    return Cms::config()->scheduleElementStatusUpdates;
                })
                ->name('craft:update-element-statuses')
                ->everyMinute()
                // Expire the lock after 15 minutes, as the command’s isolation lock does, so a crashed run doesn’t
                // stop updates for a day. A manual run can overlap a scheduled one; the row locks keep that safe.
                ->withoutOverlapping(15);
        });

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            DeleteCommand::class,
            DeleteAllOfTypeCommand::class,
            RestoreCommand::class,
            SyncEloquentElementsCommand::class,
            UpdateElementStatusesCommand::class,
            ResaveAllCommand::class,
            ResaveEntriesCommand::class,
            ResaveAssetsCommand::class,
            ResaveAddressesCommand::class,
            ResaveUsersCommand::class,
        ]);
    }
}
