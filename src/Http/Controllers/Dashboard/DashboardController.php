<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Dashboard;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomWidgets;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Data\CustomWidgetDefinition;
use CraftCms\Cms\Dashboard\Data\WidgetData;
use CraftCms\Cms\Dashboard\Data\WidgetTypeData;
use CraftCms\Cms\Dashboard\Widgets\Custom;
use CraftCms\Cms\Dashboard\Widgets\Markdown;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Shared\Enums\Color;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class DashboardController
{
    use InteractsWithWidgets;

    public function __construct(
        private Dashboard $dashboard,
        private CustomWidgets $customWidgets,
        private WidgetTypes $widgetTypes,
    ) {}

    /**
     * The dashboard, showing one tab's widgets: the `tab` query param's, or
     * the first tab's.
     */
    public function index(Request $request): Response
    {
        $tabs = $this->dashboard->getTabs();
        $selectedTab = array_key_exists((string) $request->query('tab'), $tabs)
            ? (string) $request->query('tab')
            : (string) array_key_first($tabs);

        return Inertia::render('Dashboard', [
            'title' => t('Dashboard'),
            'crumbs' => fn (): array => [
                new ActionItem()->label(t('Dashboard')),
            ],
            // Skip widgets the user is no longer allowed to use
            'widgets' => fn () => collect($tabs[$selectedTab]['widgets'])
                ->filter(fn (WidgetInterface $widget): bool => $this->canUseWidget($widget))
                ->map(fn (WidgetInterface $widget): WidgetData|false => $this->getWidgetData($widget))
                ->filter()
                ->values(),
            // Not `tabs`, which control panel screens use for their own.
            'dashboardTabs' => array_values(array_map(
                fn (string $key, array $tab): array => [
                    'key' => $key,
                    'name' => $tab['name'],
                    'own' => str_starts_with($key, Dashboard::OWN_TAB_PREFIX),
                    // Enough for the widget settings to list each tab's widgets, without rendering them.
                    'widgets' => collect($tab['widgets'])
                        ->filter(fn (WidgetInterface $widget): bool => $this->canUseWidget($widget))
                        ->map(fn (WidgetInterface $widget): array => [
                            'id' => $widget->id,
                            'type' => $widget->getType(),
                            'name' => $widget->getDisplayName(),
                            'title' => $widget->getTitle(),
                            'colspan' => min($widget->colspan ?: 1, $widget->getMaxColspan() ?: 4),
                            'maxColspan' => $widget->getMaxColspan() ?: 4,
                            'color' => Color::tryFrom((string) $widget->color)?->value,
                            'settings' => $widget->getSettings(),
                            // Their settings form loads when it's opened.
                            'hasSettings' => $this->widgetHasSettings($widget),
                        ])
                        ->values()
                        ->all(),
                ],
                array_keys($tabs),
                $tabs,
            )),
            'selectedTab' => $selectedTab,
            'widgetTypes' => $this->widgetTypeInfo(...),
            // Offered for widgets, as for entry types; the color select's own palette is wider.
            'widgetColors' => array_column(Color::cases(), 'value'),
            // Refreshed by every reload, as most changes to the dashboard reload part of it.
            'customized' => Inertia::always(fn (): bool => $this->dashboard->isCustomized()),
        ]);
    }

    public function redirect(): RedirectResponse
    {
        if ($path = Cms::config()->routing->getPostCpLoginRedirect()) {
            return redirect(cp_url($path));
        }

        return redirect(route('craft.cp.dashboard'));
    }

    /** @return Collection<string, WidgetTypeData> */
    private function widgetTypeInfo(): Collection
    {
        $widgets = $this->dashboard->getAllWidgets();

        /** @var Collection<string, class-string<WidgetInterface>|array<string, mixed>> $widgetConfigs */
        $widgetConfigs = Collection::make();

        foreach ($this->widgetTypes->types() as $widgetType) {
            if ($widgetType::isSelectable()) {
                $widgetConfigs->put($widgetType, $widgetType);
            }
        }

        $this->customWidgets->all()
            ->reject(fn (CustomWidgetDefinition $definition) => $widgets->contains(
                fn (WidgetInterface $widget): bool => $widget instanceof Custom && $widget->definitionId === $definition->id,
            ))
            ->each(function (CustomWidgetDefinition $definition) use ($widgetConfigs): void {
                $widgetConfigs->put($definition->type(), [
                    'type' => Custom::class,
                    'settings' => [
                        'definitionId' => $definition->id,
                    ],
                ]);
            });

        // Markdown widgets admins added that the user can have, other than those on their dashboard.
        foreach ($this->dashboard->getAvailableCustomWidgets() as $key => $config) {
            $type = Markdown::class.':'.$key;

            if ($widgets->doesntContain(fn (WidgetInterface $widget): bool => $widget->getType() === $type)) {
                $widgetConfigs->put($type, [...$config, 'settings' => [...$config['settings'] ?? [], 'key' => $key]]);
            }
        }

        /** @var Collection<string, WidgetTypeData> $widgetTypeInfo */
        $widgetTypeInfo = Collection::make();

        foreach ($widgetConfigs as $type => $config) {
            $widget = $this->dashboard->createWidget($config);

            $widgetTypeInfo->put($type, new WidgetTypeData(
                iconSvg: $this->getWidgetIconSvg($widget),
                name: $widget->getDisplayName(),
                maxColspan: $widget->getMaxColspan(),
                selectable: true,
                hasSettings: $this->widgetHasSettings($widget),
            ));
        }

        foreach ($widgets as $widget) {
            if (! $widgetTypeInfo->has($widget->getType())) {
                $widgetTypeInfo->put($widget->getType(), new WidgetTypeData(
                    iconSvg: $this->getWidgetIconSvg($widget),
                    name: $widget->getDisplayName(),
                    maxColspan: $widget->getMaxColspan(),
                    selectable: false,
                    hasSettings: false,
                ));
            }
        }

        return $widgetTypeInfo->sortBy('name');
    }
}
