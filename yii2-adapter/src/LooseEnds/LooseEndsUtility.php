<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\LooseEnds;

use Carbon\CarbonImmutable;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Console\TerminalCommands;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Utility\Utility;
use Illuminate\Support\Facades\Cache;
use Override;
use stdClass;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * Shows what in the project still depends on the Yii2 adapter.
 *
 * @internal
 */
class LooseEndsUtility extends Utility
{
    #[Override]
    public static function displayName(): string
    {
        return t('Yii2 Loose Ends', category: 'yii2-adapter');
    }

    #[Override]
    public static function id(): string
    {
        return 'yii2-loose-ends';
    }

    #[Override]
    public static function icon(): string
    {
        return 'hand-shaka';
    }

    #[Override]
    public static function badgeCount(): int
    {
        return app(LooseEndsStore::class)->outstandingCount();
    }

    #[Override]
    public static function contentHtml(): string
    {
        $source = request()->query('source');

        return template('yii2-adapter/_components/utilities/LooseEnds', self::report(is_string($source) ? $source : ''));
    }

    #[Override]
    public static function contentMaxWidth(): bool
    {
        return true;
    }

    /**
     * Runs the checks, and returns the report.
     *
     * @param string $source Which “Templates and Custom Code” items to show: `project` for the project’s own,
     * `plugin:<handle>` for a plugin’s, or anything else for all of them. That’s the only section plugin usage is
     * recorded in, so the other sections are always shown in full.
     * @return array{
     *     sections: list<array{
     *         key: string,
     *         label: string,
     *         intro: string,
     *         items: list<array<string, mixed>>,
     *         filters: list<array{label: string, count: int, icon: string|null, iconSvg: string|null, url: string, current: bool}>,
     *     }>,
     *     outstanding: int,
     *     environment: string,
     *     commands: array{cleanup: string, remove: string},
     * }
     */
    public static function report(string $source = ''): array
    {
        // Saved before the checks run, so they report a failure to save it.
        app(LegacyUsage::class)->flush();

        $findings = app(LooseEndsChecks::class)->run();

        // A failure to read recorded usage is left to surface, as an empty list would claim nothing depends on the adapter.
        $usages = Cms::isInstalled() ? app(LooseEndsStore::class)->usages() : collect();

        Cache::forever(LooseEndsStore::FINDING_COUNT_CACHE_KEY, count($findings));

        $items = [
            ...array_map(fn(Finding $finding): array => self::findingItem($finding), $findings),
            ...$usages->map(fn(stdClass $row): array => self::usageItem($row))->all(),
        ];
        $sections = [];

        foreach (Section::cases() as $section) {
            $sectionItems = array_values(array_filter($items, fn(array $item): bool => $item['section'] === $section));

            if ($sectionItems === []) {
                continue;
            }

            $filters = [];

            if ($section === Section::Code) {
                $sourceFilters = self::sourceFilters($sectionItems);
                $source = isset($sourceFilters[$source]) ? $source : '';

                foreach ($sourceFilters as $value => $filter) {
                    $filters[] = [
                        ...$filter,
                        'url' => route('craft.cp.utilities.show', ['id' => self::id(), ...($value !== '' ? ['source' => $value] : [])]) . '#loose-ends-' . $section->value,
                        'current' => $value === $source,
                    ];
                }

                if ($source !== '') {
                    $sectionItems = array_values(array_filter($sectionItems, fn(array $item): bool => self::itemSource($item) === $source));
                }
            }

            $sections[] = [
                'key' => $section->value,
                'label' => $section->label(),
                'intro' => $section->intro(),
                'items' => $sectionItems,
                'filters' => $filters,
            ];
        }

        return [
            'sections' => $sections,
            'outstanding' => count($items),
            'environment' => app()->environment(),
            'commands' => [
                'cleanup' => app(TerminalCommands::class)->craft('yii2-adapter:cleanup'),
                'remove' => app(TerminalCommands::class)->composer('remove craftcms/yii2-adapter'),
            ],
        ];
    }

    /**
     * Returns the options for filtering a section’s items by where they come from, with how many items each one
     * matches, or nothing when no plugin’s usage is listed. Options that match nothing are left out.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, array{label: string, count: int, icon: string|null, iconSvg: string|null}> Keyed by the
     * `source` value that selects them, which is empty for all items.
     */
    private static function sourceFilters(array $items): array
    {
        $plugins = [];

        foreach ($items as $item) {
            if (isset($item['plugin'])) {
                $plugins['plugin:' . $item['plugin']['handle']] ??= [
                    'label' => $item['plugin']['name'],
                    'count' => 0,
                    'icon' => null,
                    'iconSvg' => $item['plugin']['iconSvg'],
                ];
                $plugins['plugin:' . $item['plugin']['handle']]['count']++;
            }
        }

        if ($plugins === []) {
            return [];
        }

        uasort($plugins, fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        $projectCount = count($items) - array_sum(array_column($plugins, 'count'));

        return [
            '' => ['label' => t('All issues', category: 'yii2-adapter'), 'count' => count($items), 'icon' => 'layer-group', 'iconSvg' => null],
            ...($projectCount > 0 ? ['project' => [
                'label' => t('Project only', category: 'yii2-adapter'),
                'count' => $projectCount,
                'icon' => 'folder',
                'iconSvg' => null,
            ]] : []),
            ...$plugins,
        ];
    }

    /**
     * Returns the `source` value of the filter an item belongs to.
     *
     * @param array<string, mixed> $item
     */
    private static function itemSource(array $item): string
    {
        return isset($item['plugin']) ? 'plugin:' . $item['plugin']['handle'] : 'project';
    }

    /**
     * @return array<string, mixed>
     */
    private static function findingItem(Finding $finding): array
    {
        return [
            'section' => $finding->section,
            'severity' => $finding->severity,
            'title' => $finding->title,
            'fix' => $finding->fix,
            'detail' => $finding->detail,
            'location' => self::location($finding->file, $finding->line),
            'url' => $finding->url,
            'urlLabel' => $finding->urlLabel,
            'iconSvg' => $finding->iconSvg,
            'status' => $finding->status,
            'lastSeen' => null,
            'resolveUrl' => null,
            'action' => self::findingAction($finding),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function usageItem(stdClass $row): array
    {
        $location = self::location($row->file, $row->line !== null ? (int)$row->line : null);
        $plugin = isset($row->plugin) ? self::plugin($row->plugin) : null;

        return [
            'section' => Section::tryFrom($row->section) ?? Section::Code,
            'severity' => Severity::tryFrom($row->severity) ?? Severity::Breaks,
            'title' => $row->message,
            'fix' => null,
            'detail' => null,
            'location' => $location,
            'plugin' => $plugin,
            'url' => null,
            'urlLabel' => null,
            'iconSvg' => null,
            'status' => null,
            'lastSeen' => CarbonImmutable::parse($row->lastSeen, 'UTC'),
            'resolveUrl' => route('craft.cp.utilities.yii2-loose-ends.resolve', ['id' => $row->id]),
            'action' => self::promptAction([
                "Issue: $row->message",
                ...($plugin !== null ? ["Plugin: {$plugin['name']} ($row->plugin), installed from a local path"] : []),
                ...($location !== null ? ['Location: ' . $location . ($plugin !== null ? ', relative to the plugin’s folder' : '') . ' (where it last ran)'] : []),
            ], $plugin !== null
                ? 'The plugin is installed from a local path, so its files count as the project’s own here. Fix it in the plugin, and fix the same pattern anywhere else in the plugin too.'
                : 'Fix the same pattern anywhere else in the project too.', markResolved: true),
        ];
    }

    /**
     * Returns a plugin’s handle, name, and icon, or its handle as its name and no icon if it’s no longer installed.
     *
     * @return array{handle: string, name: string, iconSvg: string|null}
     */
    private static function plugin(string $handle): array
    {
        $plugins = app(Plugins::class);
        $info = $plugins->getComposerPluginInfo($handle);

        return $info !== null
            ? ['handle' => $handle, 'name' => $info['name'] ?? $handle, 'iconSvg' => $plugins->getPluginIconSvg($handle)]
            : ['handle' => $handle, 'name' => $handle, 'iconSvg' => null];
    }

    /**
     * Returns what the user can do to resolve a finding: apply its built-in fix, install the plugin update that drops
     * the adapter, or copy a prompt for an AI agent, in that order, as far as the environment and user allow.
     *
     * @return array<string, mixed>|null
     */
    private static function findingAction(Finding $finding): ?array
    {
        $fixes = app(LooseEndsFixes::class);

        if ($fixes->allowed() && $fixes->canFix($finding->key)) {
            return [
                'type' => 'fix',
                'url' => route('craft.cp.utilities.yii2-loose-ends.fix'),
                'key' => $finding->key,
            ];
        }

        if ($finding->update !== null && self::canUpdate()) {
            return [
                'type' => 'update',
                'url' => route('craft.cp.updates.index'),
                ...$finding->update,
            ];
        }

        $prompt = self::findingPrompt($finding);

        return $prompt !== null ? ['type' => 'prompt', 'prompt' => $prompt] : null;
    }

    /**
     * Returns whether the user can install updates from the control panel, as the Updates utility decides.
     */
    private static function canUpdate(): bool
    {
        return Cms::config()->allowUpdates
            && Cms::config()->allowAdminChanges
            && (currentUser()?->can('performUpdates') ?? false);
    }

    /**
     * Returns a prompt for an AI agent to resolve a finding, or null if it isn’t something an agent can do.
     */
    private static function findingPrompt(Finding $finding): ?string
    {
        if ($finding->status !== null) {
            // Only plugins and packages with an update that drops the adapter can be resolved by the project.
            if ($finding->status !== PackageStatus::UpdateAvailable) {
                return null;
            }

            return self::prompt([
                "Issue: $finding->title needs the adapter.",
                'Composer package: ' . Str::after($finding->key, 'package:'),
                "Suggested fix: $finding->fix",
                ...($finding->detail !== null ? ["Note: $finding->detail"] : []),
            ], 'Update it with Composer, and make any changes its upgrade notes call for.');
        }

        return self::prompt([
            "Issue: $finding->title",
            ...($finding->file !== null ? ['Location: ' . self::location($finding->file, $finding->line)] : []),
            ...($finding->detail !== null ? ["Details:\n$finding->detail"] : []),
            "Suggested fix: $finding->fix",
        ]);
    }

    /**
     * @param list<string> $lines
     * @return array{type: string, prompt: string}
     */
    private static function promptAction(array $lines, ?string $extra = null, bool $markResolved = false): array
    {
        return ['type' => 'prompt', 'prompt' => self::prompt($lines, $extra, $markResolved)];
    }

    /**
     * Wraps the lines describing an item in instructions for an AI agent.
     *
     * The instructions are for the agent, so they aren’t translated.
     *
     * @param list<string> $lines
     * @param bool $markResolved Whether the user has to mark the item resolved once it’s fixed. Otherwise it leaves the
     * report on its own.
     */
    private static function prompt(array $lines, ?string $extra = null, bool $markResolved = false): string
    {
        return implode("\n\n", array_filter([
            'The Yii2 Loose Ends utility found something in this Craft CMS 6 project that still depends on the Yii2 adapter (craftcms/yii2-adapter). Fix it so the project no longer depends on the adapter.',
            implode("\n", $lines),
            $extra,
            'Change only the project’s own files, keep the change as small as possible, and keep the same behavior.',
            $markResolved
                ? 'When you’re done, say what you changed, so I can mark the item resolved in the Yii2 Loose Ends utility.'
                : 'When you’re done, say what you changed.',
        ]));
    }

    private static function location(?string $file, ?int $line): ?string
    {
        if ($file === null || $file === '') {
            return null;
        }

        return $line !== null ? "$file:$line" : $file;
    }
}
