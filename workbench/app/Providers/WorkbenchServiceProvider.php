<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Data\NotificationButtonData;
use CraftCms\Cms\Cp\Events\CpNavItemsResolving;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Notification\ChannelTypes;
use CraftCms\Cms\Notification\Data\NotificationMessage;
use CraftCms\Cms\Notification\NotificationTypes;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\TestClasses\TestPlugin\src\Notifications\ImportFinishedNotificationType;
use CraftCms\Cms\Workflow\WorkflowStageTypes;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\AiManager;
use Workbench\App\Ai\WorkbenchAiProvider;
use Workbench\App\Http\Controllers\ErrorPagesController;
use Workbench\App\Http\Controllers\HealthController;
use Workbench\App\Http\Controllers\PortedPagesController;
use Workbench\App\Http\Controllers\SpecialPagesController;
use Workbench\App\Notifications\WebhookChannel;
use Workbench\App\Ui\UiKitchenSink;
use Workbench\App\Widgets\HtmlExample;
use Workbench\App\Widgets\LayoutSlotsDemo;
use Workbench\App\Workflow\AutomaticApprovalStage;

use function Orchestra\Testbench\package_path;
use function Orchestra\Testbench\workbench_path;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $composer = Json::decode(
            file_get_contents(package_path('composer.json')),
        );

        AliasLoader::getInstance(
            $composer['extra']['laravel']['aliases'] ?? [],
        );

        // Site templates live in the repo rather than in the Testbench app.
        if (! $this->app->runningUnitTests()) {
            Aliases::set('@templates', workbench_path('resources/views'));
        }
    }

    public function boot(): void
    {
        $this->app->booted(
            fn () => app(WorkflowStageTypes::class)->register(
                AutomaticApprovalStage::class,
            ),
        );

        if (! $this->app->runningUnitTests()) {
            app(WidgetTypes::class)->register(HtmlExample::class);
            app(WidgetTypes::class)->register(LayoutSlotsDemo::class);
        }

        Event::listen(function (CommandStarting $event): void {
            if (! str_starts_with($event->command, 'boost:')) {
                return;
            }

            app()->setBasePath(package_path());
            app()->useAppPath(package_path('src'));
        });

        // A scripted AI provider, so the AI features can be tried without an API key.
        if (! $this->app->runningUnitTests()) {
            config(['ai.providers.workbench' => ['driver' => 'workbench']]);
            $this->callAfterResolving(AiManager::class, fn (AiManager $manager) => $manager->extend(
                'workbench',
                fn (Application $app, array $config) => new WorkbenchAiProvider($config, $app->make(Dispatcher::class)),
            ));
        }

        // A notification type from the installed Test Plugin, so the Notifications page shows one a plugin registered.
        if (! $this->app->runningUnitTests()) {
            app(NotificationTypes::class)->register(ImportFinishedNotificationType::class);
        }

        // A channel type defined the way a project would for a Laravel channel package, without a plugin.
        // Its JSON has `text` and `content` keys, so Slack and Discord incoming webhooks accept it too.
        if (! $this->app->runningUnitTests()) {
            app(ChannelTypes::class)->extend(
                handle: 'webhook',
                label: 'Webhook',
                channel: WebhookChannel::class,
                settings: ['url' => 'Webhook URL'],
                message: fn (NotificationMessage $message): array => [
                    'text' => $text = implode("\n", array_filter([
                        "*{$message->title}*",
                        $message->message,
                        ...array_map(fn (NotificationButtonData $action): string => "{$action->label}: {$action->url}", $message->actions()),
                    ])),
                    'content' => $text,
                    'type' => $message->typeLabel,
                    'title' => $message->title,
                    'message' => $message->message,
                    'url' => $message->url,
                ],
                icon: 'webhook',
            );
        }

        app(Plugins::class)->addViteConfig('workbench', [
            'hotFile' => CmsAssets::resourcesPath('hot'),
            'buildDirectory' => 'vendor/craft/build',
            'input' => ['workbench/resources/js/cp.ts'],
        ]);

        Event::listen(function (CpNavItemsResolving $event): void {
            $subnav = [];

            foreach (UiKitchenSink::COMPONENTS as $type => $components) {
                foreach ($components as $slug => $component) {
                    $label = Str::headline(class_basename($component));
                    $subnav[] = new NavItem()
                        ->label("{$label} ".Str::singular($type))
                        ->href("workbench/ui/{$type}/{$slug}");
                }
            }

            $event->navItems[] = new NavItem()
                ->label('Debug')
                ->group(true)
                ->subnav([
                    new NavItem()
                        ->label('Kitchen Sink')
                        ->href('workbench/ui')
                        ->icon('flask')
                        ->subnav($subnav),
                    new NavItem()
                        ->label('Headings')
                        ->href('workbench/headings')
                        ->icon('heading'),
                    new NavItem()
                        ->label('Tab Spacing')
                        ->href('workbench/tab-spacing')
                        ->icon('ruler-vertical'),
                    new NavItem()
                        ->label('Layout Slots')
                        ->href('workbench/layout-slots')
                        ->icon('table-layout'),
                    new NavItem()
                        ->label('Health')
                        ->href('workbench/health')
                        ->icon('heart-pulse')
                        ->subnav(collect(HealthController::STATES)
                            ->map(fn (string $label, string $state) => new NavItem()
                                ->label($label)
                                ->href("workbench/health/{$state}"))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Special Pages')
                        ->href('workbench/special-pages')
                        ->icon('clock-rotate-left')
                        ->subnav(collect(SpecialPagesController::GROUPS)
                            ->map(fn (array $pages, string $group) => new NavItem()
                                ->label($group)
                                ->group(true)
                                ->subnav(collect($pages)
                                    ->map(fn (string $label, string $page) => new NavItem()
                                        ->label($label)
                                        ->href("workbench/special-pages/{$page}"))
                                    ->values()
                                    ->all()))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Error Pages')
                        ->href('workbench/error-pages')
                        ->icon('triangle-exclamation')
                        ->subnav(collect(ErrorPagesController::PAGES)
                            ->map(fn (string $label, int|string $page) => new NavItem()
                                ->label($label)
                                ->href("workbench/error-pages/{$page}"))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Ported Pages')
                        ->href('workbench/ported-pages')
                        ->icon('arrow-right-arrow-left')
                        ->subnav(collect(PortedPagesController::PAGES)
                            ->map(fn (string $label, string $page) => new NavItem()
                                ->label($label)
                                ->href("workbench/ported-pages/{$page}"))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Plugin Store cart')
                        ->href('plugin-store/buy/seomatic')
                        ->icon('cart-shopping'),
                ]);
        });
    }
}
