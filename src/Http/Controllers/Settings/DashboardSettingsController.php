<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Settings;

use Closure;
use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomDashboards;
use CraftCms\Cms\Dashboard\CustomWidgets;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\DashboardCustomizer;
use CraftCms\Cms\Dashboard\Data\WidgetData;
use CraftCms\Cms\Dashboard\Data\WidgetTypeData;
use CraftCms\Cms\Dashboard\DefaultWidgets;
use CraftCms\Cms\Dashboard\Widgets\Custom;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Dashboard\InteractsWithWidgets;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\UserGroups;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\View\HtmlFragment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * The default dashboard, which every user's dashboard builds on, and those
 * for user groups, which build on the default one.
 *
 * Their builders show each widget with its real content, rendered for the
 * admin editing the default dashboard or for a group's members, and save
 * only what differs from the dashboard they build on.
 *
 * @phpstan-import-type WidgetConfig from DashboardCustomizer
 * @phpstan-import-type DashboardDiff from DashboardCustomizer
 *
 * @since 6.0.0
 */
class DashboardSettingsController
{
    use InteractsWithWidgets;
    use RespondsWithFlash;

    private bool $readOnly;

    public function __construct(
        private readonly CustomDashboards $customDashboards,
        private readonly DashboardCustomizer $customizer,
        private readonly DefaultWidgets $defaultWidgets,
        private readonly CustomWidgets $customWidgets,
        private readonly Dashboard $dashboard,
        private readonly WidgetTypes $widgetTypes,
        private readonly UserGroups $userGroups,
        private readonly UserPermissions $userPermissions,
        private readonly UiResolver $uiResolver,
        GeneralConfig $generalConfig,
    ) {
        $this->readOnly = ! $generalConfig->allowAdminChanges;
    }

    /**
     * The default dashboard's builder, which is also where user group
     * dashboards are listed, in a tab beside it, on editions that have them.
     */
    public function index(): CpScreenResponse
    {
        return $this->form(null);
    }

    /** A user group's dashboard, or a new one for a group without one yet. */
    public function edit(string $groupUid): CpScreenResponse
    {
        return $this->form($this->userGroups->getGroupByUid($groupUid) ?? abort(404));
    }

    public function updateDefault(Request $request): Response
    {
        $this->customDashboards->saveDefault($this->postedDiff($request, null));

        return $this->asSuccess(
            t('Dashboard saved.'),
            redirect: $this->getPostedRedirectUrl() ?? route('craft.cp.settings.dashboard.index'),
        );
    }

    public function update(Request $request, string $groupUid): Response
    {
        $group = $this->userGroups->getGroupByUid($groupUid) ?? abort(404);

        $this->customDashboards->saveGroupDashboard($group, $this->postedDiff($request, $group));

        return $this->asSuccess(
            t('Dashboard saved.'),
            redirect: $this->getPostedRedirectUrl() ?? route('craft.cp.settings.dashboard.edit', ['groupUid' => $groupUid]),
        );
    }

    public function destroy(string $groupUid): Response
    {
        $this->customDashboards->deleteGroupDashboard($groupUid);

        return $this->asSuccess(t('Dashboard deleted.'), redirect: route('craft.cp.settings.dashboard.index'));
    }

    public function reorder(Request $request): Response
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['string']])['ids'];

        $this->customDashboards->reorderGroupDashboards(array_values($ids));

        return $this->asSuccess(t('New order saved.'));
    }

    /**
     * A widget as the builder has it, unsaved, rendered with its content, such
     * as a widget just added or one whose settings were just changed. A user
     * group's builder renders it as the group's members get it.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'key' => ['required', 'string'],
            'type' => ['required', 'string'],
            'settings' => ['nullable', 'array'],
            'colspan' => ['nullable', 'integer', 'min:1', 'max:4'],
            'color' => ['nullable', Rule::enum(Color::class)],
            'groupUid' => ['nullable', 'string'],
        ]);

        $group = isset($data['groupUid']) ? ($this->userGroups->getGroupByUid($data['groupUid']) ?? abort(404)) : null;
        $config = $this->widgetConfig($data);
        $widget = $this->widget($config);

        Validator::validate($widget->getSettings(), $widget->getRules());

        return new JsonResponse([
            'info' => $this->asGroup($group, fn () => $this->builderWidget($widget, (int) $data['id'], $data['key'], false, false))['widget'],
        ]);
    }

    /**
     * The builder for the default dashboard, or a user group's. A group's
     * starts from the default dashboard, and is rendered with the group's
     * permissions, so it shows what its members get, and only offers widgets
     * they can use.
     */
    private function form(?UserGroup $group): CpScreenResponse
    {
        $title = $group === null ? t('Dashboard') : (string) $group->name;
        $base = $this->baseLayers($group);
        $own = $group === null
            ? $this->customDashboards->getDefault()
            : $this->customDashboards->getGroupDashboard((string) $group->uid)['dashboard'] ?? [];
        $defaults = $this->defaultWidgets->all();
        $defaultTabs = $this->defaultWidgets->tabs();
        $tabs = $this->customizer->resolveTabs($defaultTabs, ...[...$base, $own]);
        $inheritedTabs = $this->customizer->resolveTabs($defaultTabs, ...$base);

        $response = new CpScreenResponse()
            ->title($title)
            ->addCrumb(t('Settings'), 'settings');

        if ($group !== null) {
            $response->addCrumb(t('Dashboard'), 'settings/dashboard#dashboard-groups');
        }

        return $response
            ->addCrumb($title)
            ->inertiaPage('settings/dashboard/Edit', [
                'isDefault' => $group === null,
                'groupName' => $group?->name,
                'widgets' => fn () => $this->asGroup($group, fn () => $this->builderWidgets($this->customizer->resolve($defaults, ...[...$base, $own]), $tabs)),
                'defaultWidgets' => fn () => $this->asGroup($group, fn () => $this->builderWidgets($this->customizer->resolve($defaults, ...$base), $inheritedTabs)),
                'dashboardTabs' => $this->builderTabs($tabs),
                'defaultDashboardTabs' => $this->builderTabs($inheritedTabs),
                'widgetTypes' => fn () => $this->asGroup($group, fn () => $this->widgetTypeInfo()),
                'widgetColors' => array_column(Color::cases(), 'value'),
                'readOnly' => $this->readOnly,
                'saveUrl' => $group === null
                    ? route('craft.cp.settings.dashboard.update-default')
                    : route('craft.cp.settings.dashboard.update', ['groupUid' => $group->uid]),
                'previewUrl' => route('craft.cp.settings.dashboard.preview'),
                'groupUid' => $group?->uid,
                'hasUserGroups' => Edition::isAtLeast(Edition::Pro) && $this->userGroups->getAllGroups()->isNotEmpty(),
                // Group dashboards get a tab beside the default one's builder.
                'groupsTable' => $group === null && Edition::isAtLeast(Edition::Pro)
                    ? $this->groupsTable(...)
                    : null,
            ])
            ->redirectUrl($group === null ? 'settings/dashboard' : 'settings/dashboard#dashboard-groups');
    }

    /**
     * The customizations a dashboard builds on: none for the default one, and
     * the default one for a group's.
     *
     * @return list<DashboardDiff>
     */
    private function baseLayers(?UserGroup $group): array
    {
        return $group === null ? [] : [$this->customDashboards->getDefault()];
    }

    /**
     * Runs a callback with a group's permissions, and nobody else's, or as
     * the admin for the default dashboard.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asGroup(?UserGroup $group, Closure $callback): mixed
    {
        return $group === null ? $callback() : $this->userPermissions->actingAsGroup($group, $callback);
    }

    /**
     * The customization the builder's posted widgets amount to.
     *
     * @return DashboardDiff
     */
    private function postedDiff(Request $request, ?UserGroup $group): array
    {
        $posted = $request->validate([
            'widgets' => ['present', 'array', 'max:200'],
            'widgets.*.key' => ['required', 'string', 'max:64'],
            'widgets.*.type' => ['required', 'string'],
            'widgets.*.settings' => ['nullable', 'array'],
            'widgets.*.colspan' => ['nullable', 'integer', 'min:1', 'max:4'],
            'widgets.*.color' => ['nullable', Rule::enum(Color::class)],
            'widgets.*.hidden' => ['boolean'],
            'widgets.*.tab' => ['nullable', 'string', 'max:64'],
            'tabs' => ['sometimes', 'array', 'max:50'],
            'tabs.*.key' => ['required', 'string', 'max:64'],
            'tabs.*.name' => ['nullable', 'string', 'max:255'],
            'tabs.*.hidden' => ['boolean'],
        ]);
        $editedTabs = $posted['tabs'] ?? null;
        $posted = $posted['widgets'];

        $edited = [];

        foreach ($posted as $widget) {
            $config = $this->widgetConfig($widget);

            if (empty($widget['hidden'])) {
                $instance = $this->widget($config);
                Validator::validate($instance->getSettings(), $instance->getRules());
            }

            $edited[] = [
                ...$this->normalize($config),
                'key' => $widget['key'],
                'hidden' => (bool) ($widget['hidden'] ?? false),
                'tab' => $widget['tab'] ?? DashboardCustomizer::MAIN_TAB,
            ];
        }

        $inherited = array_map(
            $this->normalize(...),
            $this->customizer->resolve($this->defaultWidgets->all(), ...$this->baseLayers($group)),
        );

        $inheritedTabs = $this->customizer->resolveTabs($this->defaultWidgets->tabs(), ...$this->baseLayers($group));

        return $this->customizer->diff($inherited, $edited, $inheritedTabs, $editedTabs);
    }

    /**
     * The user group dashboards, as a table that lists them in the order
     * they apply.
     */
    private function groupsTable(): UiPayload
    {
        $groupDashboards = $this->customDashboards->getGroupDashboards();
        $taken = $groupDashboards->map(fn (array $dashboard) => $dashboard['userGroup']->uid)->all();
        $newItems = $this->userGroups->getAllGroups()
            ->reject(fn (UserGroup $group) => in_array($group->uid, $taken, true))
            ->map(fn (UserGroup $group) => [
                'label' => $group->name,
                'url' => route('craft.cp.settings.dashboard.edit', ['groupUid' => $group->uid]),
            ])
            ->values()
            ->all();

        $rows = $groupDashboards->map(fn (array $dashboard): array => [
            'id' => $dashboard['userGroup']->uid,
            'name' => [
                'label' => $dashboard['userGroup']->name,
                'url' => route('craft.cp.settings.dashboard.edit', ['groupUid' => $dashboard['userGroup']->uid]),
            ],
            'changes' => $this->customizer->summarize($dashboard['dashboard']),
            ...($this->readOnly ? [] : [
                '_deleteUrl' => route('craft.cp.settings.dashboard.destroy', ['groupUid' => $dashboard['userGroup']->uid]),
                '_deleteConfirmMessage' => t('Are you sure you want to delete the dashboard for “{name}”?', ['name' => $dashboard['userGroup']->name]),
            ]),
        ]);

        return $this->uiResolver->resolve(Ui::make([
            Table::make('dashboards')
                ->columns([
                    ['key' => 'name', 'label' => t('User group')],
                    ['key' => 'changes', 'label' => t('Changes')],
                ])
                ->rows($rows)
                ->emptyMessage(t('No user groups have their own dashboard yet.'))
                ->appearance(TableAppearance::Aligned)
                ->unless($this->readOnly, fn (Table $table) => $table
                    ->when($newItems !== [], fn (Table $table) => $table->createActionMenu(t('New dashboard'), $newItems))
                    ->when(
                        $groupDashboards->count() > 1,
                        fn (Table $table) => $table->reorderable(route('craft.cp.settings.dashboard.reorder'), t('New order saved.')),
                    )
                    ->when($groupDashboards->isNotEmpty(), fn (Table $table) => $table->deletable())),
        ]), new UiContext);
    }

    /**
     * A posted widget's config. A custom widget is posted with its
     * definition's type, as the dashboard knows it. Only widgets whose
     * settings can be kept in project config are accepted.
     *
     * @param  array<string, mixed>  $widget
     * @return WidgetConfig
     */
    private function widgetConfig(array $widget): array
    {
        $type = (string) $widget['type'];
        $definition = $this->customWidgets->fromType($type);

        if ($definition !== null) {
            return [
                'type' => Custom::class,
                'settings' => ['definitionId' => $definition->id],
                'colspan' => $widget['colspan'] ?? null,
                'color' => $widget['color'] ?? null,
            ];
        }

        if (
            ($this->widgetTypes->types()->doesntContain($type) && $type !== Custom::class)
            || ! is_subclass_of($type, ProjectConfigCompatible::class)
        ) {
            throw ValidationException::withMessages(['type' => 'Invalid widget type.']);
        }

        /** @var class-string<WidgetInterface&ProjectConfigCompatible> $type */
        return [
            'type' => $type,
            'settings' => (array) ($widget['settings'] ?? []),
            'colspan' => $widget['colspan'] ?? null,
            'color' => $widget['color'] ?? null,
        ];
    }

    /**
     * A widget's config with everything the widget fills in itself, such as
     * its default settings, so the builder's widgets and the inherited ones
     * compare alike.
     *
     * @param  WidgetConfig  $config
     * @return array{type: class-string<WidgetInterface>, settings: array<string, mixed>, colspan: int, color: string|null, hidden: bool, tab: string}
     */
    private function normalize(array $config): array
    {
        $widget = $this->widget($config);

        return [
            'type' => $config['type'],
            'settings' => array_map($this->withoutUids(...), $widget->getSettings()),
            'colspan' => $widget->colspan ?: 1,
            'color' => $widget->color,
            'hidden' => (bool) ($config['hidden'] ?? false),
            'tab' => $config['tab'] ?? DashboardCustomizer::MAIN_TAB,
        ];
    }

    /**
     * A setting without the UIDs nested in it, such as condition rules',
     * which are new each time a widget is made, so they'd never compare alike.
     */
    private function withoutUids(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        unset($value['uid']);

        return array_map($this->withoutUids(...), $value);
    }

    /**
     * @param  array<string, array{name: string, hidden: bool}>  $tabs
     * @return list<array{key: string, name: string, hidden: bool}>
     */
    private function builderTabs(array $tabs): array
    {
        return array_values(array_map(
            fn (string $key, array $tab) => ['key' => $key, 'name' => $tab['name'], 'hidden' => $tab['hidden']],
            array_keys($tabs),
            $tabs,
        ));
    }

    /**
     * The widgets for the builder, each with its tab. A widget whose tab is
     * gone is on the main tab, as on people's dashboards.
     *
     * @param  array<string, WidgetConfig>  $widgets
     * @param  array<string, array{name: string, hidden: bool}>  $tabs
     * @return list<array{key: string, hidden: bool, unavailable: bool, tab: string, widget: WidgetData}>
     */
    private function builderWidgets(array $widgets, array $tabs): array
    {
        $builderWidgets = [];
        $id = 1;

        foreach ($widgets as $key => $config) {
            $tab = $config['tab'] ?? DashboardCustomizer::MAIN_TAB;
            $builderWidget = $this->builderWidget(
                $this->widget($config),
                $id++,
                $key,
                $config['hidden'] ?? false,
                ! $this->dashboard->canInheritWidget($key, $config),
            );
            $builderWidgets[] = [
                ...Arr::except($builderWidget, ['widget']),
                'tab' => isset($tabs[$tab]) ? $tab : DashboardCustomizer::MAIN_TAB,
                'widget' => $builderWidget['widget'],
            ];
        }

        return $builderWidgets;
    }

    /**
     * A widget for the builder, with its content. The builder keeps widgets
     * by their keys; the ID only tells its widgets apart on the page. A widget
     * the dashboard's users can't have isn't rendered.
     *
     * @return array{key: string, hidden: bool, unavailable: bool, widget: WidgetData}
     */
    private function builderWidget(WidgetInterface $widget, int $id, string $key, bool $hidden, bool $unavailable): array
    {
        $widget->id = $id;

        return [
            'key' => $key,
            'hidden' => $hidden,
            'unavailable' => $unavailable,
            // A widget with nothing to show, such as a custom widget whose file is gone, still shows as itself.
            'widget' => ($unavailable ? false : $this->getWidgetData($widget)) ?: new WidgetData(
                id: $id,
                type: $widget->getType(),
                colspan: min($widget->colspan ?: 1, $widget->getMaxColspan() ?: 4),
                maxColspan: $widget->getMaxColspan() ?: 4,
                color: Color::tryFrom((string) $widget->color),
                title: $widget->getTitle(),
                subtitle: $widget->getSubtitle(),
                name: $widget->getDisplayName(),
                settings: $widget->getSettings(),
                component: null,
                data: null,
                fragment: new HtmlFragment,
                hasSettings: false,
            ),
        ];
    }

    /**
     * The widget types the builder can add, by type, and whether there can be
     * more than one of each. Only widgets whose settings can be kept in
     * project config can be added.
     *
     * @return array<string, array{info: WidgetTypeData, single: bool}>
     */
    private function widgetTypeInfo(): array
    {
        $info = [];
        $add = function (string $type, WidgetInterface $widget, bool $single) use (&$info): void {
            $info[$type] = [
                'info' => new WidgetTypeData(
                    iconSvg: $this->getWidgetIconSvg($widget),
                    name: $widget->getDisplayName(),
                    maxColspan: $widget->getMaxColspan(),
                    selectable: true,
                    hasSettings: $this->widgetHasSettings($widget),
                ),
                'single' => $single,
            ];
        };

        foreach ($this->widgetTypes->types() as $type) {
            if (is_subclass_of($type, ProjectConfigCompatible::class) && $this->dashboard->isWidgetTypeAvailable($type)) {
                $add($type, $this->widget($type), ! $this->allowsMultipleInstances($type));
            }
        }

        foreach ($this->customWidgets->all() as $definition) {
            $add($definition->type(), $this->widget([
                'type' => Custom::class,
                'settings' => ['definitionId' => $definition->id],
            ]), true);
        }

        uasort($info, fn (array $a, array $b) => strcasecmp($a['info']->name, $b['info']->name));

        return $info;
    }

    /**
     * A widget as the dashboards here keep it, in project config.
     *
     * @param  class-string<WidgetInterface>|WidgetConfig  $config
     */
    private function widget(string|array $config): WidgetInterface
    {
        return $this->dashboard->createWidget([
            ...(is_string($config) ? ['type' => $config] : $config),
            'forProjectConfig' => true,
        ]);
    }

    /** @param class-string<WidgetInterface> $type */
    private function allowsMultipleInstances(string $type): bool
    {
        if (! is_subclass_of($type, Widget::class)) {
            return true;
        }

        return Closure::bind(fn (): bool => $type::allowMultipleInstances(), null, $type)();
    }
}
