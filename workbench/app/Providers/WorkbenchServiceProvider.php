<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Events\CpNavItemsResolving;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Http\Controllers\Import\ImportRunsController;
use CraftCms\Cms\Import\Events\ItemImporting;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Workflow\WorkflowStageTypes;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Sleep;
use Laravel\Ai\AiManager;
use RuntimeException;
use Workbench\App\Ai\WorkbenchAiProvider;
use Workbench\App\Http\Controllers\ErrorPagesController;
use Workbench\App\Http\Controllers\ImportRunPagesController;
use Workbench\App\Http\Controllers\PortedPagesController;
use Workbench\App\Http\Controllers\SpecialPagesController;
use Workbench\App\Http\Controllers\WorkbenchImportRunsController;
use Workbench\App\Import\GuidePlans;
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

            // the import run workbench's made-up runs are asked for their items at the real runs' URLs
            $this->app->bind(ImportRunsController::class, WorkbenchImportRunsController::class);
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
            GuidePlans::register();
        }

        Event::listen(function (CommandStarting $event): void {
            if (! str_starts_with($event->command, 'boost:')) {
                return;
            }

            app()->setBasePath(package_path());
            app()->useAppPath(package_path('src'));
        });

        // Acts on what the workbench's import data marks: `skip` skips an item, as a plugin can, and `delay` (ms) and
        // `fail` give a run something to show its progress and failures with.
        Event::listen(function (ItemImporting $event): void {
            if (! $event->importer->previewing) {
                Sleep::usleep((int) ($event->data['delay'] ?? 0) * 1000);

                if (isset($event->data['fail'])) {
                    throw new RuntimeException($event->data['fail']);
                }
            }

            if (($event->data['skip'] ?? false) === true) {
                $event->isValid = false;
            }
        });

        // A scripted AI provider, so the AI features can be tried without an API key.
        if (! $this->app->runningUnitTests()) {
            config(['ai.providers.workbench' => ['driver' => 'workbench']]);
            $this->callAfterResolving(AiManager::class, fn (AiManager $manager) => $manager->extend(
                'workbench',
                fn (Application $app, array $config): WorkbenchAiProvider => new WorkbenchAiProvider($config, $app->make(Dispatcher::class)),
            ));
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
                        ->label('Special Pages')
                        ->href('workbench/special-pages')
                        ->icon('clock-rotate-left')
                        ->subnav(collect(SpecialPagesController::GROUPS)
                            ->map(fn (array $pages, string $group): NavItem => new NavItem()
                                ->label($group)
                                ->group(true)
                                ->subnav(collect($pages)
                                    ->map(fn (string $label, string $page): NavItem => new NavItem()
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
                            ->map(fn (string $label, int|string $page): NavItem => new NavItem()
                                ->label($label)
                                ->href("workbench/error-pages/{$page}"))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Ported Pages')
                        ->href('workbench/ported-pages')
                        ->icon('arrow-right-arrow-left')
                        ->subnav(collect(PortedPagesController::PAGES)
                            ->map(fn (string $label, string $page): NavItem => new NavItem()
                                ->label($label)
                                ->href("workbench/ported-pages/{$page}"))
                            ->values()
                            ->all()),
                    new NavItem()
                        ->label('Import')
                        ->href('workbench/import-run')
                        ->icon('arrow-down-to-bracket')
                        ->subnav(collect(ImportRunPagesController::PAGES)
                            ->map(fn (string $label, string $page): NavItem => new NavItem()
                                ->label($label)
                                ->href("workbench/import-run/{$page}"))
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
