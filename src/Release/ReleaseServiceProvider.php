<?php

declare(strict_types=1);

namespace CraftCms\Cms\Release;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Update\Updates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class ReleaseServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule
                ->call(fn (): int => app(Releases::class)->publishDue())
                ->when(fn (): bool => Cms::isInstalled()
                    && Edition::get()->supportsReleases()
                    && ! app(Updates::class)->isUpdatePending()
                    && app(Releases::class)->hasDue())
                ->name('craft:publish-releases')
                ->everyMinute()
                // A killed scheduler process leaves its lock behind until it expires, so keep it short. Runs that
                // overlap once it expires are safe: publishRelease() locks each release and checks it's still
                // scheduled, so a later run waits for the earlier one and skips what it published. Run
                // `schedule:clear-cache` to release a stuck lock sooner.
                ->withoutOverlapping(5);
        });
    }
}
