<?php

declare(strict_types=1);

namespace CraftCms\Cms\Canary;

use CraftCms\Cms\Canary\Commands\AutoUpdateCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the parts of Craft CMS Canary that `craftcms/cms` doesn't have.
 *
 * @internal
 *
 * @since 6.0.0
 */
class CanaryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule
                ->command(AutoUpdateCommand::class)
                ->name('craft:canary:auto-update')
                ->everyFiveMinutes()
                ->when(fn (): bool => $this->app->make(AutoUpdater::class)->isEnabled())
                // The update holds its own lock, so this only keeps the scheduler from starting a second process
                ->withoutOverlapping(30)
                ->runInBackground();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([AutoUpdateCommand::class]);
        }
    }
}
