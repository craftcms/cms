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
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Shared\Enums\Color;
use Illuminate\Http\RedirectResponse;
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

    public function index(): Response
    {
        $widgets = $this->dashboard->getAllWidgets();

        /** @var Collection<string, class-string<WidgetInterface>|array{type: class-string<Custom>, settings: array{definitionId: string}}> $widgetConfigs */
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

        /** @var Collection<string, array<string, mixed>> $widgetTypeInfo */
        $widgetTypeInfo = Collection::make();

        foreach ($widgetConfigs as $type => $config) {
            $widget = $this->dashboard->createWidget($config);

            $widgetTypeInfo->put($type, [
                'iconSvg' => $this->getWidgetIconSvg($widget),
                'name' => $widget->getDisplayName(),
                'maxColspan' => $widget->getMaxColspan(),
                'selectable' => true,
                'hasSettings' => $this->widgetHasSettings($widget),
            ]);
        }

        foreach ($widgets as $widget) {
            if (! $widgetTypeInfo->has($widget->getType())) {
                $widgetTypeInfo->put($widget->getType(), [
                    'iconSvg' => $this->getWidgetIconSvg($widget),
                    'name' => $widget->getDisplayName(),
                    'maxColspan' => $widget->getMaxColspan(),
                    'hasSettings' => false,
                    'selectable' => false,
                ]);
            }
        }

        $widgetTypeInfo = $widgetTypeInfo->sortBy(fn (array $info): mixed => $info['name']);

        return Inertia::render('Dashboard', [
            'title' => t('Dashboard'),
            'crumbs' => fn (): array => [
                new ActionItem()->label(t('Dashboard')),
            ],
            // Skip widgets the user is no longer allowed to use
            'widgets' => fn () => $widgets
                ->filter(fn (WidgetInterface $widget): bool => $this->canUseWidget($widget))
                ->map(fn (WidgetInterface $widget): WidgetData|false => $this->getWidgetData($widget))
                ->filter()
                ->values(),
            'widgetTypes' => $widgetTypeInfo->map(fn (array $info): WidgetTypeData => new WidgetTypeData(...$info)),
            // Offered for widgets, as for entry types; the color select's own palette is wider.
            'widgetColors' => array_column(Color::cases(), 'value'),
        ]);
    }

    public function redirect(): RedirectResponse
    {
        if ($path = Cms::config()->routing->getPostCpLoginRedirect()) {
            return redirect(cp_url($path));
        }

        return redirect(route('craft.cp.dashboard'));
    }
}
