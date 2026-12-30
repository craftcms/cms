<?php

declare(strict_types=1);

namespace CraftCms\Cms\Plugin;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Plugin\Commands\DisableCommand;
use CraftCms\Cms\Plugin\Commands\EnableCommand;
use CraftCms\Cms\Plugin\Commands\InstallCommand;
use CraftCms\Cms\Plugin\Commands\ListCommand;
use CraftCms\Cms\Plugin\Commands\UninstallCommand;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * @since 6.0.0
 */
class PluginServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->app->booted(fn () => $this->app->make(Plugins::class)->loadPlugins());
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'vendor:publish' && ! Cms::isInstalled()) {
                $this->app->make(Plugins::class)->registerPublishablesFromProjectConfigFiles();
            }
        });

        $this->commands([
            ListCommand::class,
            InstallCommand::class,
            UninstallCommand::class,
            EnableCommand::class,
            DisableCommand::class,
        ]);
    }
}
