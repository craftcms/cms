<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Listeners;

use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\NestedElementManager;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\LinkTypes\BaseElementLinkType;
use CraftCms\Cms\FieldLayout\LayoutElements\Template as TemplateLayoutElement;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Mcp\StdioEventDispatcher;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Route\ProjectConfigRoutes;
use CraftCms\Cms\Site\SiteGroups;
use CraftCms\Cms\Support\Template;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;

/**
 * Resets Craft’s state before Laravel Octane handles the next request, task, or tick.
 *
 * Octane boots the app once per worker and reuses it, while Craft keeps some state for the life of a request, and other
 * workers can change the project config in the meantime. {@see StdioEventDispatcher} also calls {@see prepare()} before
 * each request to the stdio MCP server, which is one long-running command.
 *
 * @internal
 *
 * @since 6.0.0
 */
class PrepareCraftForNextOperation
{
    /**
     * PHP settings that `CraftCms\Cms\maxPowerCaptain()` raises, with the values the process started with.
     *
     * @var array<string, string|false>
     */
    private static array $startingIniValues = [];

    /**
     * Records the PHP settings that {@see prepare()} puts back, once the app has booted.
     */
    public static function rememberStartingIniValues(): void
    {
        self::$startingIniValues = [
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
        ];
    }

    public function handle(RequestReceived|TaskReceived|TickReceived $event): void
    {
        $this->prepare($event->sandbox);

        // Set by Sites::setCurrentSite(), and $_SERVER outlives the request in the worker, unlike the scoped Sites service.
        unset($_SERVER['CRAFT_SITE'], $_SERVER['CRAFT_SITE_UPPER']);

        if ($event instanceof RequestReceived) {
            // Resolved from the root app, so it keeps the booted view finder between requests.
            $event->app->make(TemplateRoots::class)->resetViewFactory($event->sandbox, TemplateMode::forRequest($event->request));
        }
    }

    /**
     * Resets the state that every long-lived process, such as an Octane worker or the stdio MCP server, keeps between
     * the operations it handles.
     */
    public function prepare(Application $app): void
    {
        // Tasks, ticks, and requests to the stdio MCP server don't terminate the app, so cache tags they left pending
        // would otherwise wait for the next flush.
        $app->make(ElementCaches::class)->invalidatePendingTags();

        // Memoized for a request, and they depend on its user, site, or language, or on content that can change.
        Element::forgetSources();
        BaseElementLinkType::forgetFetchedElements();
        NestedElementManager::forgetRenderedPropagationKeys();
        Template::forgetFallbacks();
        TemplateLayoutElement::forgetTwig();

        // Another process may have changed the project config, and the records built from it, since this one loaded them.
        $app->make(ProjectConfig::class)->reset();
        $app->make(Fields::class)->refreshFields();
        $app->make(EntryTypes::class)->refreshEntryTypes();
        $app->make(Volumes::class)->reset();
        $app->make(SiteGroups::class)->refreshGroups();
        $app->make(ImageTransforms::class)->reset();
        Cms::setDefaultTimezone();
        $app->make(ProjectConfigRoutes::class)->refresh();

        // PHP restores INI settings when a request ends, but a long-lived process never ends one.
        foreach (self::$startingIniValues as $name => $value) {
            if (ini_get($name) !== $value) {
                // Fails with a warning while the process uses more memory than its starting memory_limit
                @ini_set($name, $value);
            }
        }
    }
}
