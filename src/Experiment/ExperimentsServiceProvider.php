<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use CraftCms\Cms\Gql\Events\GqlTypeFieldsResolving;
use CraftCms\Cms\Gql\Interfaces\Elements\Entry as EntryInterface;
use CraftCms\Cms\Import\Import;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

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
            handle: 'structuredData',
            name: 'JSON-LD and Open Graph',
            description: 'Front-end pages get a JSON-LD graph in their `<head>`, built from new Structured Data tabs on sites and entry types, and templates can add Open Graph and X card tags with the `og` global. Entries also get `jsonLd`, `breadcrumbs` and `openGraph` GraphQL fields. The Structured Data settings are saved to project config, so they deploy to environments that haven’t installed the experiment.',
            migrationsPath: __DIR__.'/Migrations/StructuredData',
            links: [
                'JSON-LD documentation' => 'https://github.com/craftcms/cms/blob/feature/json-ld/docs/development/json-ld.md',
                'Open Graph documentation' => 'https://github.com/craftcms/cms/blob/feature/json-ld/docs/development/open-graph.md',
                'Share feedback' => 'https://github.com/craftcms/cms/pull/22429',
            ],
        ));
        Event::listen(GqlTypeFieldsResolving::class, function (GqlTypeFieldsResolving $event) use ($experiments): void {
            if ($event->typeName === EntryInterface::getName() && ! $experiments->isInstalled('structuredData')) {
                unset($event->fields['jsonLd'], $event->fields['breadcrumbs'], $event->fields['openGraph']);
            }
        });

        $experiments->register(new Experiment(
            handle: 'markdownResponses',
            name: 'Markdown responses',
            description: 'Serve front-end pages as Markdown at their `.md` URLs, to `Accept: text/markdown` requests, and to AI crawlers. Turn it on with the `markdownResponses` config setting, such as `CRAFT_MARKDOWN_RESPONSES_ENABLED=true`.',
            links: [
                'Documentation' => 'https://github.com/craftcms/cms/blob/feature/markdown-responses/docs/development/markdown-responses.md',
                'Share feedback' => 'https://github.com/craftcms/cms/pull/22430',
            ],
        ));
    }
}
