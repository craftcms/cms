<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

use CraftCms\Cms\Dashboard\Data\CustomWidgetDefinition;
use CraftCms\Cms\Dashboard\Widgets\AboutCraft;
use CraftCms\Cms\Dashboard\Widgets\CraftSupport;
use CraftCms\Cms\Dashboard\Widgets\Custom;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;
use Illuminate\Container\Attributes\Singleton;

use function CraftCms\Cms\t;

/**
 * The widgets Craft puts on dashboards by default.
 *
 * Each one has a key that never changes, so dashboard customizations can
 * refer to it. The order of the list is the dashboard's default order.
 *
 * @phpstan-import-type WidgetConfig from DashboardCustomizer
 * @phpstan-import-type TabConfig from DashboardCustomizer
 *
 * @since 6.0.0
 */
#[Singleton]
class DefaultWidgets
{
    public function __construct(
        private readonly CustomWidgets $customWidgets,
    ) {}

    /**
     * Every default widget, keyed by its key, whoever it's for.
     *
     * @return array<string, WidgetConfig>
     */
    public function all(): array
    {
        $widgets = [
            'recent-entries' => ['type' => RecentEntries::class],
            'craft-support' => ['type' => CraftSupport::class],
            'craft-news' => [
                'type' => Feed::class,
                'settings' => [
                    'url' => 'https://craftcms.com/news.rss',
                    'title' => 'Craft News',
                ],
            ],
        ];

        $this->customWidgets->all()
            ->filter(fn (CustomWidgetDefinition $definition): bool => $definition->showByDefault)
            ->each(function (CustomWidgetDefinition $definition) use (&$widgets): void {
                $widgets[self::customWidgetKey($definition)] = [
                    'type' => Custom::class,
                    'settings' => ['definitionId' => $definition->id],
                ];
            });

        // Last, since it also says whether updates are available.
        $widgets['about-craft'] = ['type' => AboutCraft::class];

        return $widgets;
    }

    /**
     * Craft's default tabs, by key, in order. Widgets are on the main one
     * unless they say otherwise.
     *
     * @return array<string, TabConfig>
     */
    public function tabs(): array
    {
        return [DashboardCustomizer::MAIN_TAB => ['name' => t('General')]];
    }

    /**
     * The key of a custom widget's default widget, from its handle or file
     * name. Handles have no hyphens, so the two never clash. Project config
     * paths are dot-separated, so a file name's dots become hyphens, and a
     * hash of the name keeps `team.news.md` and `team-news.md` apart. Keys
     * longer than Settings → Dashboard allows (64 characters) are shortened,
     * with the hash keeping them apart too.
     */
    public static function customWidgetKey(CustomWidgetDefinition $definition): string
    {
        $name = $definition->handle ?: pathinfo($definition->filename, PATHINFO_FILENAME);
        $key = $definition->handle ? "custom-$name" : 'custom-file-'.str_replace('.', '-', $name);

        if (str_contains($name, '.') || strlen($key) > 64) {
            $key = mb_strcut($key, 0, 55, 'UTF-8').'-'.substr(hash('xxh128', $name), 0, 8);
        }

        return $key;
    }
}
