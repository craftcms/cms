<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Listeners;

use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\FieldLayout\LayoutElements\Template as TemplateLayoutElement;
use CraftCms\Cms\Gql\RouteRegistrar as GqlRouteRegistrar;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Mcp\RouteRegistrar as McpRouteRegistrar;
use CraftCms\Cms\Mcp\StdioEventDispatcher;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Queue\QueueServiceProvider;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Site\SiteGroups;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\Update\Updates;
use CraftCms\Cms\User\UserGroups;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Once;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;

/**
 * Resets Craft’s state before Laravel Octane handles the next request, task, or tick.
 *
 * Octane boots the app once per worker and reuses it, while Craft keeps some state for the life of a request, and other
 * workers can change the project config in the meantime. {@see StdioEventDispatcher} also calls {@see prepare()} before
 * each request to the stdio MCP server, which is one long-running command, and {@see QueueServiceProvider} calls it
 * before each job a queue worker runs.
 *
 * @internal
 *
 * @since 6.0.0
 */
class PrepareCraftForNextOperation
{
    /**
     * PHP settings that `CraftCms\Cms\maxPowerCaptain()` raises, with the values they had before the first operation.
     *
     * @var array<string, string|false>|null
     */
    private static ?array $startingIniValues = null;

    public function handle(RequestReceived|TaskReceived|TickReceived $event): void
    {
        $this->prepare($event->sandbox);
        $this->restoreIniSettings();

        // The router outlives the sandbox, but rebuilt routes are only bound in the sandbox, so the next operation's
        // sandbox, cloned from the root app, would match the new routes and generate URLs from the old ones.
        $routes = $event->sandbox->make(Router::class)->getRoutes();

        if ($event->app->bound('routes') && $event->app->make('routes') !== $routes) {
            $event->app->instance('routes', $routes);
        }

        // Set by Sites::setCurrentSite(), and $_SERVER outlives the request in the worker, unlike the scoped Sites service.
        unset($_SERVER['CRAFT_SITE'], $_SERVER['CRAFT_SITE_UPPER']);

        if ($event instanceof RequestReceived) {
            // Resolved from the root app, so it keeps the booted view finder between requests.
            $event->app->make(TemplateRoots::class)->resetViewFactory($event->sandbox, TemplateMode::forRequest($event->request));
        }
    }

    /**
     * Resets the state that every long-lived process, such as an Octane worker, the stdio MCP server, or a queue worker,
     * keeps between the operations it handles.
     */
    public function prepare(Application $app): void
    {
        // Tasks, ticks, and requests to the stdio MCP server don't terminate the app, so cache tags they left pending
        // would otherwise wait for the next flush.
        $app->make(CacheInvalidator::class)->invalidatePendingTags();

        // Memoized for a request, and they depend on its user, site, or language, or on content that can change.
        // Octane flushes once() values itself, but queue workers and the stdio MCP server don’t.
        Once::flush();
        Element::forgetSources();
        BaseElementLinkType::forgetFetchedElements();
        NestedElementManager::forgetRenderedPropagationKeys();
        Template::forgetFallbacks();
        TemplateLayoutElement::forgetTwig();

        // Save changes made since the last save, such as while the process booted or during an Octane task or tick,
        // which the reset would otherwise drop.
        if (Cms::isInstalled()) {
            $app->make(ProjectConfig::class)->flushChanges();
        }

        // Another process may have changed the project config, and the records built from it, since this one loaded them.
        $app->make(ProjectConfig::class)->reset();
        $app->make(Fields::class)->refreshFields();
        $app->make(EntryTypes::class)->refreshEntryTypes();
        $app->make(Volumes::class)->reset();
        $app->make(SiteGroups::class)->refreshGroups();
        $app->make(UserGroups::class)->refreshGroups();
        $app->make(ImageTransforms::class)->reset();
        $app->make(Plugins::class)->refreshPlugins();
        Cms::setDefaultTimezone();

        // Another process, such as `craft:up` after a deploy, may have run the pending migrations.
        $app->make(Updates::class)->reset();

        // Before the Settings → Routes routes, which yield to the endpoints these register
        $app->make(GqlRouteRegistrar::class)->refresh();
        $app->make(McpRouteRegistrar::class)->refresh();
        $app->make(ProjectConfigRoutes::class)->refresh();
    }

    /**
     * Restores the PHP settings that `CraftCms\Cms\maxPowerCaptain()` raises to the values they had before the first
     * operation.
     *
     * PHP restores INI settings when a request ends, but a long-lived process never ends one. Queue jobs don’t call
     * this, since a worker can run in-process after raising them for its jobs, as the control panel’s queue runner does.
     */
    public function restoreIniSettings(): void
    {
        // Recorded on the first operation rather than at boot, because Octane's FrankenPHP worker applies its request
        // timeout after booting.
        self::$startingIniValues ??= [
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
        ];

        foreach (self::$startingIniValues as $name => $value) {
            if (ini_get($name) !== $value) {
                // Fails with a warning while the process uses more memory than its starting memory_limit
                @ini_set($name, $value);
            }
        }
    }
}
