<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;

use function CraftCms\Cms\t;

/**
 * Applies dashboard customizations over Craft's default widgets, and works
 * out the customization a builder's edits amount to.
 *
 * A customization is never a copy of the dashboard. It's keyed by widget key
 * and holds only what changed, so widgets added to the defaults later turn
 * up on their own, and entries for widgets that have gone away are skipped:
 *
 * ```php
 * [
 *     // Only where the order changed. Unlisted widgets follow in the order
 *     // they had before this customization.
 *     'order' => ['craft-news', 'w-7f3a2c', 'recent-entries'],
 *     'widgets' => [
 *         'craft-support' => ['hidden' => true],
 *         'recent-entries' => ['colspan' => 2, 'settings' => ['limit' => 5]],
 *         'w-7f3a2c' => ['type' => QuickPost::class, 'settings' => ['sectionUid' => '…']],
 *     ],
 * ]
 * ```
 *
 * Customizations are layered, such as the default dashboard's, then a user
 * group's over it. Each holds only what it changes from the layers beneath,
 * including undoing them, such as `'hidden' => false` for a widget the
 * default dashboard hides. A widget's `settings` are merged key by key, so a
 * customization that changes one setting still gets later changes to the
 * others. A setting whose value is an array is replaced as one value.
 *
 * Dashboards have tabs, which customizations change the same way, under
 * `tabs` and `tabOrder`. Each widget is on one tab, its `tab`, or the main
 * tab, which is always there and can't be hidden:
 *
 * ```php
 * [
 *     'tabOrder' => ['main', 't-4c1e'],
 *     'tabs' => [
 *         'main' => ['name' => 'Content'],
 *         't-4c1e' => ['name' => 'Commerce'],
 *     ],
 *     'widgets' => [
 *         'craft-news' => ['tab' => 't-4c1e'],
 *     ],
 * ]
 * ```
 *
 * A hidden tab hides its widgets along with it, without hiding them
 * themselves, so they come back with the tab. A widget whose tab is gone
 * goes to the main tab.
 *
 * @phpstan-type WidgetConfig array{type: class-string<WidgetInterface>, settings?: array<string, mixed>, colspan?: int|null, color?: string|null, hidden?: bool, tab?: string}
 * @phpstan-type TabConfig array{name: string, hidden?: bool}
 * @phpstan-type DashboardDiff array{order?: list<string>, widgets?: array<string, array<string, mixed>>, tabOrder?: list<string>, tabs?: array<string, array{name?: string, hidden?: bool}>}
 *
 * @since 6.0.0
 */
class DashboardCustomizer
{
    /** What the keys of widgets a customization adds look like. */
    public const string CREATED_KEY_PATTERN = '/^w-[a-z0-9]+$/';

    /** What the keys of tabs a customization adds look like. */
    public const string CREATED_TAB_KEY_PATTERN = '/^t-[a-z0-9]+$/';

    /** The tab every dashboard has, which widgets are on unless they're moved. */
    public const string MAIN_TAB = 'main';

    /** What a customization may change about a widget besides its settings. */
    private const array ATTRIBUTES = ['colspan', 'color', 'hidden', 'tab'];

    /**
     * The widgets with customizations applied over them, in order. Hidden
     * widgets are kept, with `hidden` set, so builders can show them.
     *
     * @param  array<string, WidgetConfig>  $widgets  Craft's default widgets, by key
     * @param  DashboardDiff  ...$diffs  The customizations, from the bottom layer up
     * @return array<string, WidgetConfig>
     */
    public function resolve(array $widgets, array ...$diffs): array
    {
        $widgets = array_map(fn (array $widget): array => $widget + ['settings' => [], 'hidden' => false, 'tab' => self::MAIN_TAB], $widgets);

        foreach ($diffs as $diff) {
            $widgets = $this->applyDiff($widgets, $diff);
        }

        return $widgets;
    }

    /**
     * The tabs with customizations applied over them, in order. Hidden tabs
     * are kept, with `hidden` set, so builders can show them.
     *
     * @param  array<string, TabConfig>  $tabs  Craft's default tabs, by key
     * @param  DashboardDiff  ...$diffs  The customizations, from the bottom layer up
     * @return array<string, array{name: string, hidden: bool}>
     */
    public function resolveTabs(array $tabs, array ...$diffs): array
    {
        $tabs = array_map(fn (array $tab): array => $tab + ['hidden' => false], $tabs);

        foreach ($diffs as $diff) {
            foreach ($diff['tabs'] ?? [] as $key => $config) {
                if (isset($tabs[$key])) {
                    $tabs[$key] = [...$tabs[$key], ...Arr::only($config, ['name', 'hidden'])];
                } elseif (is_string($config['name'] ?? null)) {
                    $tabs[$key] = ['name' => $config['name'], 'hidden' => (bool) ($config['hidden'] ?? false)];
                }
            }

            $tabs = array_replace(array_intersect_key(array_flip($diff['tabOrder'] ?? []), $tabs), $tabs);
        }

        if (isset($tabs[self::MAIN_TAB])) {
            $tabs[self::MAIN_TAB]['hidden'] = false;
        }

        return $tabs;
    }

    /**
     * The visible widgets on each visible tab, by tab, in order. Widgets on a
     * hidden tab are left out with it, and widgets whose tab is gone are on
     * the main tab.
     *
     * @param  array<string, WidgetConfig>  $widgets  The widgets as {@see resolve()} gives them
     * @param  array<string, array{name: string, hidden: bool}>  $tabs  The tabs as {@see resolveTabs()} gives them
     * @return array<string, array<string, WidgetConfig>>
     */
    public function byTab(array $widgets, array $tabs): array
    {
        $byTab = array_map(fn (): array => [], array_filter($tabs, fn (array $tab): bool => ! $tab['hidden']));
        $byTab[self::MAIN_TAB] ??= [];

        foreach ($widgets as $key => $widget) {
            $tab = $widget['tab'] ?? self::MAIN_TAB;

            if (! isset($tabs[$tab])) {
                $tab = self::MAIN_TAB;
            }

            if (empty($widget['hidden']) && isset($byTab[$tab])) {
                $byTab[$tab][$key] = $widget;
            }
        }

        return $byTab;
    }

    /**
     * The customization that turns the inherited widgets into the builder's
     * edited ones.
     *
     * Only what differs from the inherited widgets is kept, so entries for
     * widgets they no longer have are pruned. The builder posts every widget
     * it shows, hidden ones included; a widget it leaves out keeps its
     * inherited config. Values are compared as given, so both sides need the
     * same defaults filled in, such as each widget's full settings.
     *
     * Tabs work the same way, when the builder posts them. A widget moved to
     * a tab that's gone, such as one this customization added and then
     * removed, stays on its inherited tab.
     *
     * @param  array<string, WidgetConfig>  $inherited  The widgets as {@see resolve()} gives them, with the layers beneath this one
     * @param  list<array<string, mixed>>  $edited  The builder's widgets, in order, each with its `key`
     * @param  array<string, array{name: string, hidden: bool}>  $inheritedTabs  The tabs as {@see resolveTabs()} gives them, with the layers beneath this one
     * @param  list<array<string, mixed>>|null  $editedTabs  The builder's tabs, in order, each with its `key`, or `null` to leave them as inherited
     * @return DashboardDiff
     */
    public function diff(array $inherited, array $edited, array $inheritedTabs = [], ?array $editedTabs = null): array
    {
        [$tabs, $tabOrder] = $this->tabsDiff($inheritedTabs, $editedTabs ?? []);
        $tabKeys = [self::MAIN_TAB, ...array_keys($inheritedTabs), ...array_keys($tabs)];
        $widgets = [];
        $order = [];

        foreach ($edited as $widget) {
            $key = $widget['key'] ?? null;

            if (! is_string($key) || in_array($key, $order, true) || isset($widgets[$key])) {
                continue;
            }

            if (isset($inherited[$key])) {
                $changes = $this->changes($inherited[$key], $widget);

                if ($changes !== []) {
                    $widgets[$key] = $changes;
                }
            } elseif (
                preg_match(self::CREATED_KEY_PATTERN, $key)
                && is_string($widget['type'] ?? null)
                && empty($widget['hidden'])
            ) {
                $widgets[$key] = array_filter(
                    Arr::only($widget, ['type', 'settings', 'colspan', 'color', 'tab']),
                    fn (mixed $value, string $attribute): bool => $value !== []
                        && ($value !== null || $attribute === 'color')
                        && ($attribute !== 'tab' || $value !== self::MAIN_TAB),
                    ARRAY_FILTER_USE_BOTH,
                );
            } else {
                continue;
            }

            if (isset($widgets[$key]['tab']) && ! in_array($widgets[$key]['tab'], $tabKeys, true)) {
                unset($widgets[$key]['tab']);

                if ($widgets[$key] === []) {
                    unset($widgets[$key]);
                }
            }

            if (empty($widget['hidden'])) {
                $order[] = $key;
            }
        }

        $currentOrder = array_keys(array_filter(
            $this->resolve($inherited, ['widgets' => $widgets]),
            fn (array $widget): bool => ! $widget['hidden'],
        ));

        // Kept where it differs, and always where the customization adds
        // widgets: project config may hand `widgets` back in another order.
        $keepOrder = $order !== array_values(array_intersect($currentOrder, $order))
            || array_any($widgets, fn (array $widget): bool => isset($widget['type']));

        return array_filter([
            'order' => $keepOrder ? $order : [],
            'widgets' => $widgets,
            'tabOrder' => $tabOrder,
            'tabs' => $tabs,
        ]);
    }

    /**
     * A short summary of what a customization changes, such as “1 added, 2 removed”.
     *
     * @param  DashboardDiff  $customization
     */
    public function summarize(array $customization): string
    {
        $counts = collect($customization['widgets'] ?? [])
            ->map(fn (array $widget): string => match (true) {
                isset($widget['type']) => 'added',
                ! empty($widget['hidden']) => 'removed',
                isset($widget['hidden']) => 'restored',
                default => 'edited',
            })
            ->countBy();

        $tabChanges = count($customization['tabs'] ?? []);
        $parts = array_filter([
            $counts->has('added') ? t('{num, number} added', ['num' => $counts['added']]) : null,
            $counts->has('removed') ? t('{num, number} removed', ['num' => $counts['removed']]) : null,
            $counts->has('restored') ? t('{num, number} restored', ['num' => $counts['restored']]) : null,
            $counts->has('edited') ? t('{num, number} edited', ['num' => $counts['edited']]) : null,
            $tabChanges ? t('{num, number} {num, plural, =1{tab} other{tabs}} changed', ['num' => $tabChanges]) : null,
        ]);

        if ($parts !== []) {
            return implode(', ', $parts);
        }

        return empty($customization['order']) && empty($customization['tabOrder']) ? t('No changes') : t('Reordered');
    }

    /**
     * The tabs and tab order that turn the inherited tabs into the builder's
     * edited ones. The order is kept where it differs, and always where tabs
     * are added, as with widgets.
     *
     * @param  array<string, array{name: string, hidden: bool}>  $inherited
     * @param  list<array<string, mixed>>  $edited
     * @return array{array<string, array{name?: string, hidden?: bool}>, list<string>}
     */
    private function tabsDiff(array $inherited, array $edited): array
    {
        $tabs = [];
        $order = [];

        foreach ($edited as $tab) {
            $key = $tab['key'] ?? null;
            $name = is_string($tab['name'] ?? null) && trim($tab['name']) !== '' ? trim($tab['name']) : null;
            $hidden = $key !== self::MAIN_TAB && ! empty($tab['hidden']);

            if (! is_string($key) || in_array($key, $order, true) || isset($tabs[$key])) {
                continue;
            }

            if (isset($inherited[$key])) {
                $changes = array_filter([
                    'name' => $name !== null && $name !== $inherited[$key]['name'] ? $name : null,
                    'hidden' => $hidden !== $inherited[$key]['hidden'] ? $hidden : null,
                ], fn (mixed $value): bool => $value !== null);

                if ($changes !== []) {
                    $tabs[$key] = $changes;
                }
            } elseif (preg_match(self::CREATED_TAB_KEY_PATTERN, $key) && $name !== null && ! $hidden) {
                $tabs[$key] = ['name' => $name];
            } else {
                continue;
            }

            if (! $hidden) {
                $order[] = $key;
            }
        }

        $currentOrder = array_keys(array_filter(
            $this->resolveTabs($inherited, ['tabs' => $tabs]),
            fn (array $tab): bool => ! $tab['hidden'],
        ));
        $keepOrder = $order !== array_values(array_intersect($currentOrder, $order))
            || array_any(array_keys($tabs), fn (string $key): bool => ! isset($inherited[$key]));

        return [$tabs, $keepOrder ? $order : []];
    }

    /**
     * @param  array<string, WidgetConfig>  $widgets
     * @param  DashboardDiff  $diff
     * @return array<string, WidgetConfig>
     */
    private function applyDiff(array $widgets, array $diff): array
    {
        foreach ($diff['widgets'] ?? [] as $key => $config) {
            if (isset($widgets[$key])) {
                $widgets[$key] = [
                    ...$widgets[$key],
                    ...Arr::only($config, self::ATTRIBUTES),
                    'settings' => array_replace($widgets[$key]['settings'] ?? [], (array) ($config['settings'] ?? [])),
                ];
            } elseif (is_string($config['type'] ?? null)) {
                $widgets[$key] = [
                    ...Arr::only($config, ['type', ...self::ATTRIBUTES]),
                    'settings' => (array) ($config['settings'] ?? []),
                    'hidden' => (bool) ($config['hidden'] ?? false),
                ];
            }
        }

        $ordered = array_intersect_key(array_flip($diff['order'] ?? []), $widgets);

        return array_replace($ordered, $widgets);
    }

    /**
     * What an edited widget changes from its inherited config.
     *
     * @param  WidgetConfig  $inherited
     * @param  array<string, mixed>  $edited
     * @return array<string, mixed>
     */
    private function changes(array $inherited, array $edited): array
    {
        $changes = [];
        $edited['hidden'] = (bool) ($edited['hidden'] ?? false);

        foreach (self::ATTRIBUTES as $attribute) {
            if (array_key_exists($attribute, $edited) && ! $this->same($edited[$attribute], $inherited[$attribute] ?? null)) {
                $changes[$attribute] = $edited[$attribute];
            }
        }

        $inheritedSettings = $inherited['settings'] ?? [];
        $settings = array_filter(
            (array) ($edited['settings'] ?? []),
            fn (mixed $value, string $name): bool => ! array_key_exists($name, $inheritedSettings) || ! $this->same($value, $inheritedSettings[$name]),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($settings !== []) {
            $changes['settings'] = $settings;
        }

        return $changes;
    }

    /**
     * Whether two widget attribute or setting values are the same. Condition rules get new UIDs each time a widget is
     * created from a config without them, so their UIDs are ignored.
     */
    public function same(mixed $a, mixed $b): bool
    {
        return Json::encode($this->withoutRuleUids($a)) === Json::encode($this->withoutRuleUids($b));
    }

    /**
     * A setting without the UIDs of the condition rules nested in it. Other UIDs are kept, as they can be what a
     * setting selects.
     */
    public function withoutRuleUids(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (is_string($value['class'] ?? null) && is_subclass_of($value['class'], ConditionRuleInterface::class)) {
            unset($value['uid']);
        }

        return array_map($this->withoutRuleUids(...), $value);
    }
}
