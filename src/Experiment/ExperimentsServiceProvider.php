<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use CraftCms\Cms\Import\Import;
use CraftCms\Cms\Mcp\Events\DiscoveringCapability;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Mcp\Server\Capability\Registry\ToolReference;

use function CraftCms\Cms\t;

/**
 * Registers Craft’s own experiments.
 *
 * Each one’s migrations live in `Migrations/{Name}`, under the filenames they’ll have in `src/Database/Migrations` once
 * the experiment graduates, so sites that installed it don’t run them twice.
 *
 * @internal
 *
 * @since 6.0.0
 */
class ExperimentsServiceProvider extends ServiceProvider
{
    public function boot(Experiments $experiments): void
    {
        $experiments->register(new Experiment(
            handle: 'import',
            name: 'Content importing',
            description: 'Import entries, assets, users and system messages from JSON, CSV or XML files and URLs, with import plans you create and run from Import in the control panel.',
            migrationsPath: __DIR__.'/Migrations/Import',
            links: [
                'Documentation' => 'https://github.com/craftcms/cms/blob/feature/import/docs/system/importing.md',
                'Share feedback' => 'https://github.com/craftcms/cms/pull/19612',
            ],
            // queued and running imports would fail once their tables are dropped, some after saving content. Runs that
            // stopped without finishing don't count, as they've let go of their plan's lock.
            uninstallBlocker: fn (): ?string => app(Import::class)->runningImports() !== []
                ? t('Wait for the running imports to finish before uninstalling “Content importing”.')
                : null,
        ));

        $experiments->register(new Experiment(
            handle: 'layoutGroups',
            name: 'Layout groups',
            description: 'Group fields in field layouts with the new Layout Group element.',
            migrationsPath: __DIR__.'/Migrations/LayoutGroups',
            links: [
                'Share feedback' => 'https://github.com/craftcms/cms/pull/22411',
            ],
        ));

        $experiments->register(new Experiment(
            handle: 'sitemaps',
            name: 'XML sitemaps',
            description: 'Serve XML sitemaps at `sitemap.xml` for every section with URLs, and choose the sections, volumes and entries they include from Settings → Sitemaps. Those settings are saved to project config, so they deploy to environments that haven’t installed the experiment.',
            links: [
                'Documentation' => 'https://github.com/craftcms/cms/blob/feature/sitemaps/docs/system/sitemaps.md',
                'Share feedback' => 'https://github.com/craftcms/cms/pull/22431',
            ],
        ));
        Event::listen(DiscoveringCapability::class, function (DiscoveringCapability $event) use ($experiments): void {
            if (
                $event->reference instanceof ToolReference &&
                in_array($event->reference->tool->name, ['sitemaps_get', 'sitemaps_update'], true) &&
                ! $experiments->isInstalled('sitemaps')
            ) {
                $event->allowed = false;
            }
        });
    }
}
