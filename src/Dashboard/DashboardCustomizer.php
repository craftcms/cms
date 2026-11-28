<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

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
 * @phpstan-type WidgetConfig array{type: class-string<WidgetInterface>, settings?: array<string, mixed>, colspan?: int|null, color?: string|null, hidden?: bool}
 * @phpstan-type DashboardDiff array{order?: list<string>, widgets?: array<string, array<string, mixed>>}
 *
 * @since 6.0.0
 */
class DashboardCustomizer
{
    /** What the keys of widgets a customization adds look like. */
    public const string CREATED_KEY_PATTERN = '/^w-[a-z0-9]+$/';

    /** What a customization may change about a widget besides its settings. */
    private const array ATTRIBUTES = ['colspan', 'color', 'hidden'];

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
        $widgets = array_map(fn (array $widget) => $widget + ['settings' => [], 'hidden' => false], $widgets);

        foreach ($diffs as $diff) {
            $widgets = $this->applyDiff($widgets, $diff);
        }

        return $widgets;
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
     * @param  array<string, WidgetConfig>  $inherited  The widgets as {@see resolve()} gives them, with the layers beneath this one
     * @param  list<array<string, mixed>>  $edited  The builder's widgets, in order, each with its `key`
     * @return DashboardDiff
     */
    public function diff(array $inherited, array $edited): array
    {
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
                    Arr::only($widget, ['type', 'settings', 'colspan', 'color']),
                    fn (mixed $value, string $attribute) => $value !== [] && ($value !== null || $attribute === 'color'),
                    ARRAY_FILTER_USE_BOTH,
                );
            } else {
                continue;
            }

            if (empty($widget['hidden'])) {
                $order[] = $key;
            }
        }

        $currentOrder = array_keys(array_filter(
            $this->resolve($inherited, ['widgets' => $widgets]),
            fn (array $widget) => ! $widget['hidden'],
        ));

        // Kept where it differs, and always where the customization adds
        // widgets: project config may hand `widgets` back in another order.
        $keepOrder = $order !== array_values(array_intersect($currentOrder, $order))
            || array_any($widgets, fn (array $widget) => isset($widget['type']));

        return array_filter([
            'order' => $keepOrder ? $order : [],
            'widgets' => $widgets,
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
            ->map(fn (array $widget) => match (true) {
                isset($widget['type']) => 'added',
                ! empty($widget['hidden']) => 'removed',
                isset($widget['hidden']) => 'restored',
                default => 'edited',
            })
            ->countBy();

        $parts = array_filter([
            $counts->has('added') ? t('{num, number} added', ['num' => $counts['added']]) : null,
            $counts->has('removed') ? t('{num, number} removed', ['num' => $counts['removed']]) : null,
            $counts->has('restored') ? t('{num, number} restored', ['num' => $counts['restored']]) : null,
            $counts->has('edited') ? t('{num, number} edited', ['num' => $counts['edited']]) : null,
        ]);

        if ($parts !== []) {
            return implode(', ', $parts);
        }

        return empty($customization['order']) ? t('No changes') : t('Reordered');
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
            fn (mixed $value, string $name) => ! array_key_exists($name, $inheritedSettings) || ! $this->same($value, $inheritedSettings[$name]),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($settings !== []) {
            $changes['settings'] = $settings;
        }

        return $changes;
    }

    private function same(mixed $a, mixed $b): bool
    {
        return Json::encode($a) === Json::encode($b);
    }
}
