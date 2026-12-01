<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Support\Facades\Updates;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class HealthServiceProvider extends ServiceProvider
{
    public function boot(NotificationTypes $notificationTypes): void
    {
        // Checks declare their notification types so administrators can route them without each plugin registering both
        $notificationTypes->defer(function (NotificationTypes $notificationTypes): void {
            $notificationTypes->register(...app(HealthCheckTypes::class)->types()
                ->map(fn (string $check): ?string => $check::notificationType())
                ->filter()
                ->unique()
                ->values()
                ->all());
        });

        // Each check runs on its own schedule
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            foreach (app(HealthCheckTypes::class)->types() as $check) {
                $check::schedule($schedule
                    ->call(fn () => app(HealthChecks::class)->run($check))
                    ->name('craft:health-checks:'.$check::handle()))
                    ->withoutOverlapping()
                    // Results are saved in a table that doesn’t exist until Craft is installed and up to date
                    ->when(fn (): bool => Cms::isInstalled() && ! Updates::isCraftUpdatePending());
            }
        });
    }
}
