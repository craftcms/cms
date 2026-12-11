<?php

declare(strict_types=1);

namespace CraftCms\Cms\Update;

use CraftCms\Cms\License\LicenseInfoRefresh;
use CraftCms\Cms\Update\Commands\ComposerInstallCommand;
use CraftCms\Cms\Update\Commands\InfoCommand;
use CraftCms\Cms\Update\Commands\UpdateCommand;
use Illuminate\Support\ServiceProvider;

/**
 * @internal
 *
 * @since 6.0.0
 */
class UpdatesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Resolved when the request ends, as the refresh is request-scoped
        $this->app->terminating(fn () => $this->app->make(LicenseInfoRefresh::class)->refreshIfPending());

        $this->commands([
            ComposerInstallCommand::class,
            UpdateCommand::class,
            InfoCommand::class,
        ]);
    }
}
