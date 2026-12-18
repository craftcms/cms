<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\Events\WidgetDeleted;
use CraftCms\Cms\Dashboard\Events\WidgetDeleting;
use CraftCms\Cms\Dashboard\Events\WidgetSaved;
use CraftCms\Cms\Dashboard\Events\WidgetSaving;
use CraftCms\Cms\Dashboard\Widgets\Custom as CustomWidget;
use CraftCms\Cms\Dashboard\Widgets\Markdown as MarkdownWidget;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Models\User;
use DateTimeInterface;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;
use Tpetry\QueryExpressions\Language\CaseGroup;
use Tpetry\QueryExpressions\Language\CaseRule;
use Tpetry\QueryExpressions\Operator\Comparison\Equal;
use Tpetry\QueryExpressions\Value\Value;

use function CraftCms\Cms\currentUser;

/**
 * Each user's dashboard is the dashboard they inherit, Craft's default
 * widgets with the default dashboard's changes over them, and their user
 * group's dashboard's over that, with their own changes over it all.
 *
 * A user's changes are rows in the `widgets` table. Rows with an
 * `inheritedKey` stand for an inherited widget, and hold only what the user
 * changed: the settings they changed, and `colspan` and `color` when set. A
 * hidden one is an inherited widget they removed. Rows without one are
 * widgets they added themselves.
 *
 * The first time a user's dashboard has an inherited widget, it gets a row,
 * so every widget on it has an ID. That row is hidden when the user already
 * has a widget of the same type, or when it's one of the
 * {@see LEGACY_DEFAULTS} and their dashboard was made before dashboards were
 * inherited, which copied those widgets into it.
 *
 * Dashboards have tabs, which users change the same way: rows in the
 * `dashboardtabs` table hold a user's changes to an inherited tab, or a tab
 * of their own, whose key starts with {@see OWN_TAB_PREFIX}. A widget row's
 * `tab` is set when the user moved it to another tab. Tabs an admin hides
 * stay hidden.
 *
 * @phpstan-import-type WidgetConfig from DashboardCustomizer
 *
 * @since 6.0.0
 */
#[Singleton]
class Dashboard
{
    /**
     * The default widgets that dashboards made before they were inherited got
     * copies of. Users whose dashboard was made then (`users.hasDashboard`)
     * don't inherit them, so the ones they removed stay removed.
     */
    private const array LEGACY_DEFAULTS = ['recent-entries', 'craft-support', 'craft-news', 'about-craft'];

    /** What the keys of tabs users add start with, so they're never mistaken for inherited ones. */
    public const string OWN_TAB_PREFIX = 'u-';

    /** Whether the current user's dashboard is being worked out. */
    private bool $resolving = false;

    /**
     * The widget type that {@see doesUserHaveWidget()} reports the user doesn’t have,
     * while {@see isWidgetTypeAvailable()} checks it.
     */
    private ?string $availabilityCheckType = null;

    public function __construct(
        private readonly DefaultWidgets $defaultWidgets,
        private readonly CustomDashboards $customDashboards,
        private readonly DashboardCustomizer $customizer,
        private readonly WidgetTypes $widgetTypes,
    ) {}

    /**
     * Creates a widget with a given config.
     *
     * @template T of WidgetInterface
     *
     * @param  class-string<T>|array{type: class-string<T>, id?: int, colspan?: int, color?: string|null, settings?: array<string, mixed>, forProjectConfig?: bool, dateCreated?: DateTimeInterface, dateUpdated?: DateTimeInterface}  $config  The widget’s class name, or its config, with a `type` value and optionally a `settings` value.
     * @return T
     */
    public function createWidget(string|array $config): WidgetInterface
    {
        if (is_string($config)) {
            $config = ['type' => $config];
        }

        return Widget::fromConfig($config);
    }

    /**
     * Returns the dashboard widgets for the current user, in order.
     *
     * @return Collection<int, WidgetInterface> The widgets
     *
     * @throws Exception if no user is logged-in
     */
    public function getAllWidgets(): Collection
    {
        return $this->resolveDashboard()['widgets'];
    }

    /**
     * Returns the current user's dashboard tabs, in order, by key, each with
     * its widgets, in order. Hidden tabs are left out, with their widgets.
     *
     * @return array<string, array{name: string, widgets: list<WidgetInterface>}>
     *
     * @throws Exception if no user is logged-in
     */
    public function getTabs(): array
    {
        $dashboard = $this->resolveDashboard();
        $tabs = array_map(fn (array $tab): array => ['name' => $tab['name'], 'widgets' => []], $dashboard['tabs']);

        foreach ($dashboard['widgets'] as $widget) {
            $tabs[$dashboard['widgetTabs'][$widget->id]]['widgets'][] = $widget;
        }

        return $tabs;
    }

    /**
     * The tabs the current user inherits, in order, by key. Hidden ones are included.
     *
     * @return array<string, array{name: string, hidden: bool}>
     */
    public function getInheritedTabs(): array
    {
        return $this->customizer->resolveTabs($this->defaultWidgets->tabs(), ...$this->customDashboards->layersFor(currentUser()));
    }

    /**
     * Adds a tab of the current user's own, after their other tabs.
     *
     * @return string The tab's key
     */
    public function createTab(string $name): string
    {
        $key = self::OWN_TAB_PREFIX.Str::lower(Str::random(8));

        Models\DashboardTab::create([
            'userId' => currentUser()->getCraftUserId(),
            'key' => $key,
            'name' => $name,
        ]);
        Once::flush();

        return $key;
    }

    /**
     * Renames one of the current user's tabs. Giving an inherited tab its
     * inherited name back makes it follow that name again.
     */
    public function renameTab(string $key, string $name): void
    {
        $this->requireTab($key);
        $inheritedName = str_starts_with($key, self::OWN_TAB_PREFIX) ? null : $this->getInheritedTabs()[$key]['name'];

        $this->tabModel($key)->fill(['name' => $name === $inheritedName ? null : $name])->save();
        Once::flush();
    }

    /**
     * Puts the current user's tabs in order. Tabs left out follow, in their
     * inherited order.
     *
     * @param  list<string>  $keys
     */
    public function reorderTabs(array $keys): void
    {
        $keys = array_values(array_intersect($keys, array_keys($this->getTabs())));

        DB::transaction(function () use ($keys): void {
            foreach ($keys as $sortOrder => $key) {
                $this->tabModel($key)->fill(['sortOrder' => $sortOrder])->save();
            }
        });
        Once::flush();
    }

    /**
     * Removes one of the current user's tabs. A tab of their own is deleted
     * with the widgets they added to it, and widgets they moved onto it go
     * back to their inherited tab. An inherited tab is hidden, with its
     * widgets. The main tab can't be removed.
     *
     * @throws InvalidArgumentException if the user has no such tab, or it's the main tab
     */
    public function deleteTab(string $key): void
    {
        $this->requireTab($key);

        if ($key === DashboardCustomizer::MAIN_TAB) {
            throw new InvalidArgumentException('The main tab can’t be removed.');
        }

        $userId = currentUser()->getCraftUserId();

        DB::transaction(function () use ($key, $userId): void {
            if (! str_starts_with($key, self::OWN_TAB_PREFIX)) {
                $this->tabModel($key)->fill(['hidden' => true])->save();

                return;
            }

            Models\DashboardTab::query()->where('userId', $userId)->where('key', $key)->delete();
            $widgets = Models\Widget::query()->where('userId', $userId)->where('tab', $key);
            (clone $widgets)->whereNull('inheritedKey')->delete();
            $widgets->update(['tab' => null]);
        });
        Once::flush();
    }

    /**
     * Moves one of the current user's widgets to another of their tabs.
     *
     * @throws InvalidArgumentException if the user has no such tab
     */
    public function moveWidgetToTab(int $widgetId, string $tab): void
    {
        $this->requireTab($tab);
        $row = $this->getUserWidgetModelById($widgetId);
        $inheritedTab = $row->inheritedKey === null
            ? DashboardCustomizer::MAIN_TAB
            : $this->resolvableWidgets()[$row->inheritedKey]['tab'] ?? DashboardCustomizer::MAIN_TAB;

        $row->update(['tab' => $tab === $inheritedTab ? null : $tab]);
        Once::flush();
    }

    /**
     * The widgets the current user inherits, in order, by key. Hidden ones are included.
     *
     * @return array<string, WidgetConfig>
     */
    public function getInheritedWidgets(): array
    {
        return $this->customizer->resolve($this->defaultWidgets->all(), ...$this->customDashboards->layersFor(currentUser()));
    }

    /**
     * Whether the current user's dashboard can have an inherited widget.
     *
     * @param  WidgetConfig  $config
     */
    public function canInheritWidget(string $key, array $config): bool
    {
        $user = currentUser();

        return match (true) {
            $user === null => false,
            // Everyone can see Craft's version, but it's only a default for those who can update it.
            $key === 'about-craft' => $user->isAdmin() || $user->can('performUpdates'),
            $config['type'] === CustomWidget::class => true,
            default => $this->isWidgetTypeAvailable($config['type']),
        };
    }

    /**
     * The Markdown widgets admins added that the current user can have, by
     * key: those added to the default dashboard, and to the dashboards of
     * any of the user's groups (Craft Pro and up), even ones other than the
     * group whose dashboard they get. Each is as the user would get it, and
     * ones an admin hid from them are left out.
     *
     * @return array<string, WidgetConfig>
     */
    public function getAvailableCustomWidgets(): array
    {
        $user = currentUser();
        $available = [];
        $collect = function (array $layer, array $resolved) use (&$available): void {
            foreach ($layer['widgets'] ?? [] as $key => $diff) {
                if (
                    is_a($diff['type'] ?? '', MarkdownWidget::class, true)
                    && isset($resolved[$key])
                    && ! ($resolved[$key]['hidden'] ?? false)
                ) {
                    $available[$key] ??= $resolved[$key];
                }
            }
        };

        $default = $this->customDashboards->getDefault();
        $collect($default, $this->getInheritedWidgets());

        foreach ($this->customDashboards->groupDashboardsFor($user) as $group) {
            $collect($group['dashboard'], $this->customizer->resolve($this->defaultWidgets->all(), $default, $group['dashboard']));
        }

        return $available;
    }

    /**
     * The widgets the current user's widget rows can stand for, by key: the
     * ones they inherit, and the custom widgets they can add from their other
     * groups' dashboards.
     *
     * @return array<string, WidgetConfig>
     */
    private function resolvableWidgets(): array
    {
        return $this->getInheritedWidgets() + $this->getAvailableCustomWidgets();
    }

    /**
     * A widget config with its dashboard key, for widgets that are a type of
     * their own for each key, as Markdown widgets are.
     *
     * @param  WidgetConfig  $config
     * @return WidgetConfig
     */
    private function withKey(string $key, array $config): array
    {
        if (is_a($config['type'], MarkdownWidget::class, true)) {
            $config['settings'] = [...$config['settings'] ?? [], 'key' => $key];
        }

        return $config;
    }

    /**
     * Adds a custom widget the current user can have, by its key, to their
     * dashboard: a deleted inherited one comes back, and one from another of
     * their groups' dashboards gets a row of its own.
     *
     * @return WidgetInterface|null The widget, or `null` if the user can't add it
     */
    public function addCustomWidget(string $key): ?WidgetInterface
    {
        $config = $this->getAvailableCustomWidgets()[$key] ?? null;

        if ($config === null || $this->getAllWidgets()->contains(fn (WidgetInterface $widget): bool => $widget->getType() === MarkdownWidget::class.':'.$key)) {
            return null;
        }

        $userId = currentUser()->getCraftUserId();
        $row = Models\Widget::query()->where('userId', $userId)->where('inheritedKey', $key)->first();

        if ($row !== null) {
            $row->update(['hidden' => false]);
            Once::flush();

            return $this->getWidgetById($row->id);
        }

        // It goes after the widgets the user sees now.
        $this->reorderWidgets($this->getAllWidgets()->map(fn (WidgetInterface $widget): int|string|null => $widget->id)->all());
        $row = Models\Widget::createOrFirst(['userId' => $userId, 'inheritedKey' => $key], [
            'type' => $config['type'],
            'color' => null,
            'sortOrder' => Models\Widget::query()->where('userId', $userId)->max('sortOrder') + 1,
        ]);
        Once::flush();

        return $this->getWidgetById($row->id);
    }

    /**
     * Puts the current user's dashboard back to the one they inherit.
     *
     * @return array{userId: int, hasDashboard: bool, widgets: list<array<string, mixed>>, tabs: list<array<string, mixed>>} What was
     *                                                                                                                       removed, for {@see restoreUserWidgets()} to put back.
     */
    public function resetUserWidgets(): array
    {
        $userId = currentUser()->getCraftUserId();

        $snapshot = DB::transaction(function () use ($userId): array {
            $snapshot = [
                'userId' => $userId,
                'hasDashboard' => (bool) User::where('id', $userId)->value('hasDashboard'),
                'widgets' => $this->userRows(Table::WIDGETS, $userId),
                'tabs' => $this->userRows(Table::DASHBOARD_TABS, $userId),
            ];

            Models\Widget::query()->where('userId', $userId)->delete();
            Models\DashboardTab::query()->where('userId', $userId)->delete();
            User::where('id', $userId)->update(['hasDashboard' => false]);

            return $snapshot;
        });

        Once::flush();

        return $snapshot;
    }

    /**
     * Puts back the dashboard {@see resetUserWidgets()} removed, replacing any changes the user has made since.
     *
     * @param  array{userId: int, hasDashboard: bool, widgets: list<array<string, mixed>>, tabs: list<array<string, mixed>>}  $snapshot
     */
    public function restoreUserWidgets(array $snapshot): void
    {
        $userId = currentUser()->getCraftUserId();

        if ($snapshot['userId'] !== $userId) {
            throw new InvalidArgumentException('The dashboard snapshot belongs to another user.');
        }

        DB::transaction(function () use ($userId, $snapshot): void {
            Models\Widget::query()->where('userId', $userId)->delete();
            Models\DashboardTab::query()->where('userId', $userId)->delete();
            DB::table(Table::WIDGETS)->insert($snapshot['widgets']);
            DB::table(Table::DASHBOARD_TABS)->insert($snapshot['tabs']);
            User::where('id', $userId)->update(['hasDashboard' => $snapshot['hasDashboard']]);
        });

        Once::flush();
    }

    /**
     * Returns whether the current user's dashboard differs from the one they inherit, so resetting it would change it.
     */
    public function isCustomized(): bool
    {
        $userId = currentUser()->getCraftUserId();

        if (User::where('id', $userId)->value('hasDashboard')) {
            return true;
        }

        if (Models\DashboardTab::query()->where('userId', $userId)->exists()) {
            return true;
        }

        // Inherited widgets get rows of their own as they're shown, which only count once they hold a change.
        return Models\Widget::query()
            ->where('userId', $userId)
            ->where(fn (Builder $query) => $query
                ->whereNull('inheritedKey')
                ->orWhere('hidden', true)
                ->orWhereNotNull('tab')
                ->orWhereNotNull('sortOrder')
                ->orWhereNotNull('colspan')
                ->orWhereNotNull('color')
                ->orWhereNotNull('settings'))
            ->exists();
    }

    /**
     * Returns a user's rows in a dashboard table, as stored.
     *
     * @return list<array<string, mixed>>
     */
    private function userRows(string $table, int $userId): array
    {
        return DB::table($table)
            ->where('userId', $userId)
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->values()
            ->all();
    }

    /**
     * Returns whether the current user is allowed to use widgets of the given type.
     *
     * The type must be registered with {@see WidgetTypes}, and selectable for the current user, unless only admins
     * can add it in Settings → Dashboard ({@see Widget::isProjectConfigOnly()}), in which case everyone can use the
     * ones they add. Unlike calling `isSelectable()` directly, this ignores whether the user already has a widget of
     * that type, so it can be used to check the user’s existing widgets.
     *
     * @param  string  $type  The widget type
     */
    public function isWidgetTypeAvailable(string $type): bool
    {
        /** @var class-string<WidgetInterface>|null $widgetType */
        $widgetType = $this->widgetTypes->types()->first(fn (string $registered): bool => $registered === $type);

        if ($widgetType === null) {
            return false;
        }

        if (is_subclass_of($widgetType, Widget::class) && $widgetType::isProjectConfigOnly()) {
            return true;
        }

        $this->availabilityCheckType = $widgetType;

        try {
            return $widgetType::isSelectable();
        } finally {
            $this->availabilityCheckType = null;
        }
    }

    /**
     * Returns whether the current user has a widget of the given type.
     *
     * @param  class-string<WidgetInterface>  $type  The widget type
     * @return bool Whether the current user has a widget of the given type
     */
    public function doesUserHaveWidget(string $type): bool
    {
        // Asked while the dashboard is worked out, by a widget type checking whether it's available.
        if ($type === $this->availabilityCheckType || $this->resolving) {
            return false;
        }

        return $this->getAllWidgets()->contains(fn (WidgetInterface $widget): bool => $widget::class === $type);
    }

    /**
     * Returns a widget by its ID.
     *
     * @param  int  $id  The widget’s ID
     * @return WidgetInterface The widget
     *
     * @throws ModelNotFoundException if it doesn't exist
     */
    public function getWidgetById(int $id): WidgetInterface
    {
        $row = $this->getUserWidgetModelById($id);

        if ($row->inheritedKey === null) {
            return Widget::fromConfig($row);
        }

        $config = $this->resolvableWidgets()[$row->inheritedKey]
            ?? throw new ModelNotFoundException()->setModel(Models\Widget::class, [$id]);

        return $this->inheritedWidget($row, $config);
    }

    /**
     * Saves a widget for the current user.
     *
     * @param  WidgetInterface  $widget  The widget to be saved
     * @param  bool  $runValidation  Whether the widget should be validated
     * @return bool Whether the widget was saved successfully
     *
     * @throws ValidationException if widget data is invalid
     */
    public function saveWidget(WidgetInterface $widget, bool $runValidation = true): bool
    {
        $isNewWidget = ! $widget->id;

        event($event = new WidgetSaving($widget, $isNewWidget));

        if (! $event->isValid) {
            return false;
        }

        $widget = $event->widget;

        if (! $widget->beforeSave($isNewWidget)) {
            return false;
        }

        $widgetModel = $this->getUserWidgetModelById($widget->id);
        $inherited = $widgetModel->inheritedKey === null
            ? null
            : $this->resolvableWidgets()[$widgetModel->inheritedKey] ?? null;
        $inheritedWidget = $inherited === null ? null : $this->createWidget($inherited);
        $changedSettings = null;

        // Only what differs from the inherited widget is kept.
        if ($inheritedWidget !== null) {
            $inheritedSettings = $inheritedWidget->getSettings();
            $changedSettings = array_filter(
                $widget->getSettings(),
                fn (mixed $value, string $name): bool => ! array_key_exists($name, $inheritedSettings) || ! $this->customizer->same($value, $inheritedSettings[$name]),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        /**
         * Legacy widgets run validation through the ->validate() method. Inherited settings were validated where
         * they were set, which may allow more, such as templates in project config.
         */
        if ($runValidation && ! $widget->validate($changedSettings === null ? null : array_keys($changedSettings))) {
            Log::info('Widget not saved due to validation error.', ['widget' => $widget]);

            throw ValidationException::withMessages($widget->getFirstErrors());
        }

        DB::beginTransaction();

        try {
            if ($inheritedWidget !== null && $changedSettings !== null) {
                $widgetModel->color = $widget->color === $inheritedWidget->color ? null : ($widget->color ?? '');
                $widgetModel->settings = $changedSettings ?: null;
            } else {
                $widgetModel->type = $widget::class;
                $widgetModel->color = $widget->color;
                $widgetModel->settings = $widget->getSettings();
            }

            if ($isNewWidget) {
                $userId = currentUser()->getCraftUserId();

                // Inherited widgets have no place of their own until the user
                // gives them one. They get their current one, so a new widget
                // goes after them.
                if (Models\Widget::query()->where('userId', $userId)->where('hidden', false)->whereNull('sortOrder')->exists()) {
                    $this->reorderWidgets($this->getAllWidgets()->map(fn (WidgetInterface $widget): int|string|null => $widget->id)->all());
                }

                $widgetModel->sortOrder = Models\Widget::query()->where('userId', $userId)->max('sortOrder') + 1;
            }

            $widgetModel->save();

            $widget->id = $widgetModel->id;

            $widget->afterSave($isNewWidget);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        event(new WidgetSaved($widget, $isNewWidget));

        return true;
    }

    /**
     * Deletes a widget by its ID.
     *
     * @param  int  $widgetId  The widget’s ID
     * @return bool Whether the widget was deleted successfully
     */
    public function deleteWidgetById(int $widgetId): bool
    {
        return $this->deleteWidget($this->getWidgetById($widgetId));
    }

    /**
     * Deletes a widget.
     *
     * @param  WidgetInterface  $widget  The widget to be deleted
     * @return bool Whether the widget was deleted successfully
     *
     * @throws Throwable if reasons
     */
    public function deleteWidget(WidgetInterface $widget): bool
    {
        event($event = new WidgetDeleting($widget));

        if (! $event->isValid) {
            return false;
        }

        if (! $widget->beforeDelete()) {
            return false;
        }

        DB::beginTransaction();

        try {
            $widgetRecord = $this->getUserWidgetModelById($widget->id);

            // An inherited widget is hidden rather than deleted, or it would come back.
            if ($widgetRecord->inheritedKey !== null) {
                $widgetRecord->update(['hidden' => true]);
            } else {
                $widgetRecord->delete();
            }

            $widget->afterDelete();
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        event(new WidgetDeleted($widget));

        return true;
    }

    /**
     * Brings back an inherited widget the current user deleted, so it gets
     * changes to the inherited widget again.
     *
     * @return WidgetInterface|null The widget, or `null` if the ID isn't one of the user's deleted inherited widgets
     */
    public function restoreInheritedWidget(int $widgetId): ?WidgetInterface
    {
        $row = Models\Widget::query()
            ->where('id', $widgetId)
            ->where('userId', currentUser()->getCraftUserId())
            ->whereNotNull('inheritedKey')
            ->where('hidden', true)
            ->first();

        if ($row === null || ! isset($this->getInheritedWidgets()[$row->inheritedKey])) {
            return null;
        }

        $row->update(['hidden' => false]);
        Once::flush();

        return $this->getWidgetById($widgetId);
    }

    /**
     * Reorders widgets.
     *
     * @param  int[]  $widgetIds  The widget IDs
     * @return bool Whether the widgets were reordered successfully
     *
     * @throws Throwable if reasons
     */
    public function reorderWidgets(array $widgetIds): bool
    {
        $cases = [];

        foreach ($widgetIds as $index => $id) {
            $cases[] = new CaseRule(new Value($index), new Equal('id', new Value($id)));
        }

        DB::table((new Models\Widget)->getTable())
            ->whereIn('id', $widgetIds)
            ->update([
                'sortOrder' => new CaseGroup($cases),
            ]);

        return true;
    }

    /**
     * Changes the colspan of a widget.
     */
    public function changeWidgetColspan(int $widgetId, int $colspan): bool
    {
        $this->getUserWidgetModelById($widgetId)->update([
            'colspan' => $colspan,
        ]);

        return true;
    }

    /**
     * Changes the color of a widget.
     *
     * @param  Color|null  $color  The widget’s new color, or `null` for none
     */
    public function changeWidgetColor(int $widgetId, ?Color $color): bool
    {
        $widgetModel = $this->getUserWidgetModelById($widgetId);

        $widgetModel->update([
            // An inherited widget's `null` means it has its inherited color.
            'color' => $color->value ?? ($widgetModel->inheritedKey === null ? null : ''),
        ]);

        return true;
    }

    /**
     * The current user's dashboard: its visible widgets, in order, its
     * visible tabs, and the tab each widget is on, by widget ID.
     *
     * @return array{widgets: Collection<int, WidgetInterface>, tabs: array<string, array{name: string, hidden: bool}>, widgetTabs: array<int, string>}
     *
     * @throws Exception if no user is logged-in
     */
    private function resolveDashboard(): array
    {
        $user = currentUser() ?? throw new Exception('No logged-in user');

        return once(function () use ($user): array {
            $this->resolving = true;

            try {
                return $this->resolveUserDashboard($user);
            } finally {
                $this->resolving = false;
            }
        });
    }

    /**
     * @return array{widgets: Collection<int, WidgetInterface>, tabs: array<string, array{name: string, hidden: bool}>, widgetTabs: array<int, string>}
     */
    private function resolveUserDashboard(CraftUser $user): array
    {
        $rows = $this->getUserWidgetModels($user);

        if ($this->addInheritedWidgetModels($user, $this->getInheritedWidgets(), $rows)) {
            $rows = $this->getUserWidgetModels($user);
        }

        $inherited = $this->resolvableWidgets();

        $tabs = $this->resolveUserTabs($user);
        $inheritedOrder = array_flip(array_keys($inherited));
        // A widget whose tab is gone is on the main tab.
        $tabFor = function (Models\Widget $row) use ($inherited, $tabs): string {
            $tab = $row->tab ?? $inherited[$row->inheritedKey]['tab'] ?? DashboardCustomizer::MAIN_TAB;

            return isset($tabs[$tab]) ? $tab : DashboardCustomizer::MAIN_TAB;
        };

        $rows = $rows
            ->filter(fn (Models\Widget $row): bool => ($row->inheritedKey === null
                || (! $row->hidden && isset($inherited[$row->inheritedKey]) && ! $inherited[$row->inheritedKey]['hidden']))
                && ! $tabs[$tabFor($row)]['hidden'])
            // Widgets the user put in order first, then the inherited widgets they haven't, in their inherited order.
            ->sortBy(fn (Models\Widget $row): array => [
                $row->sortOrder === null ? 1 : 0,
                $row->sortOrder ?? $inheritedOrder[$row->inheritedKey] ?? PHP_INT_MAX,
                $row->id,
            ]);

        $widgets = new Collection;
        $widgetTabs = [];

        foreach ($rows as $row) {
            $widgets->push($row->inheritedKey === null
                ? Widget::fromConfig($row)
                : $this->inheritedWidget($row, $inherited[$row->inheritedKey]));
            $widgetTabs[$row->id] = $tabFor($row);
        }

        return [
            'widgets' => $widgets,
            'tabs' => array_filter($tabs, fn (array $tab): bool => ! $tab['hidden']),
            'widgetTabs' => $widgetTabs,
        ];
    }

    /**
     * The user's tabs, with their changes over the inherited ones, in order.
     * Hidden ones are included. Rows for inherited tabs that are gone are
     * skipped, and the user can't bring back a tab an admin hides.
     *
     * @return array<string, array{name: string, hidden: bool}>
     */
    private function resolveUserTabs(CraftUser $user): array
    {
        $inherited = $this->getInheritedTabs();
        $rows = Models\DashboardTab::query()->where('userId', $user->getCraftUserId())->get();
        $changes = [];

        foreach ($rows as $row) {
            if (str_starts_with($row->key, self::OWN_TAB_PREFIX) || isset($inherited[$row->key])) {
                $changes[$row->key] = array_filter(
                    ['name' => $row->name, 'hidden' => $row->hidden ?: null],
                    fn (mixed $value): bool => $value !== null,
                );
            }
        }

        return $this->customizer->resolveTabs($inherited, [
            'tabs' => $changes,
            'tabOrder' => $rows->whereNotNull('sortOrder')->sortBy('sortOrder')->pluck('key')->values()->all(),
        ]);
    }

    /**
     * @throws InvalidArgumentException if the current user has no such visible tab
     */
    private function requireTab(string $key): void
    {
        if (! isset($this->getTabs()[$key])) {
            throw new InvalidArgumentException("No dashboard tab “{$key}”.");
        }
    }

    private function tabModel(string $key): Models\DashboardTab
    {
        return Models\DashboardTab::query()->firstOrNew([
            'userId' => currentUser()->getCraftUserId(),
            'key' => $key,
        ]);
    }

    /**
     * Adds rows for the inherited widgets the user's dashboard has no row for
     * yet, other than those the user can't use yet.
     *
     * @param  array<string, WidgetConfig>  $inherited
     * @param  Collection<int, Models\Widget>  $rows
     * @return bool Whether any were added
     */
    private function addInheritedWidgetModels(CraftUser $user, array $inherited, Collection $rows): bool
    {
        $new = array_diff_key(
            array_filter($inherited, fn (array $config): bool => ! $config['hidden']),
            array_flip($rows->pluck('inheritedKey')->filter()->all()),
        );

        if ($new === []) {
            return false;
        }

        $isLegacyDashboard = (bool) User::where('id', $user->getCraftUserId())->value('hasDashboard');
        // The types of the user's own widgets, each of which hides one inherited widget of its type.
        $ownTypes = $rows
            ->whereNull('inheritedKey')
            ->map(fn (Models\Widget $row): string => Widget::fromConfig($row)->getType())
            ->all();
        $added = false;

        foreach ($new as $key => $config) {
            $type = $this->createWidget($this->withKey($key, $config))->getType();
            $duplicate = array_search($type, $ownTypes, true);

            if ($isLegacyDashboard && in_array($key, self::LEGACY_DEFAULTS, true)) {
                $hidden = true;
            } elseif ($duplicate !== false) {
                unset($ownTypes[$duplicate]);
                $hidden = true;
            } else {
                $hidden = false;

                if (! $this->canInheritWidget($key, $config)) {
                    continue;
                }
            }

            // Another request may have just added it.
            Models\Widget::createOrFirst(['userId' => $user->getCraftUserId(), 'inheritedKey' => $key], [
                'type' => $config['type'],
                'color' => null,
                'hidden' => $hidden,
            ]);
            $added = true;
        }

        return $added;
    }

    /**
     * An inherited widget, with the user's changes from its row.
     *
     * @param  WidgetConfig  $config
     */
    private function inheritedWidget(Models\Widget $row, array $config): WidgetInterface
    {
        $widget = $this->createWidget($this->withKey((string) $row->inheritedKey, [
            'id' => $row->id,
            'type' => $config['type'],
            'settings' => array_replace($config['settings'] ?? [], $row->settings ?? []),
            'colspan' => $row->colspan ?? $config['colspan'] ?? null,
        ]));

        if ($row->color !== null) {
            $widget->color = $row->color === '' ? null : $row->color;
        } elseif (array_key_exists('color', $config)) {
            $widget->color = $config['color'];
        }

        return $widget;
    }

    private function getUserWidgetModelById(?int $widgetId = null): Models\Widget
    {
        $userId = currentUser()->getAuthIdentifier();

        if ($widgetId !== null) {
            return Models\Widget::query()
                ->where('id', $widgetId)
                ->where('userId', $userId)
                ->firstOrFail();
        }

        $widgetModel = new Models\Widget;
        $widgetModel->userId = $userId;

        return $widgetModel;
    }

    /**
     * @return Collection<int, Models\Widget>
     */
    private function getUserWidgetModels(CraftUser $user): Collection
    {
        return Models\Widget::query()
            ->where('userId', $user->getCraftUserId())
            ->get();
    }
}
