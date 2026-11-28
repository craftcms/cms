<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard;

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\Events\WidgetDeleted;
use CraftCms\Cms\Dashboard\Events\WidgetDeleting;
use CraftCms\Cms\Dashboard\Events\WidgetSaved;
use CraftCms\Cms\Dashboard\Events\WidgetSaving;
use CraftCms\Cms\Dashboard\Widgets\Custom as CustomWidget;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Models\User;
use DateTimeInterface;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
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
        $user = currentUser() ?? throw new Exception('No logged-in user');

        return once(function () use ($user) {
            $this->resolving = true;

            try {
                return $this->resolveUserWidgets($user);
            } finally {
                $this->resolving = false;
            }
        });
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
     * Puts the current user's dashboard back to the one they inherit.
     */
    public function resetUserWidgets(): void
    {
        $userId = currentUser()->getCraftUserId();

        DB::transaction(function () use ($userId) {
            Models\Widget::query()->where('userId', $userId)->delete();
            User::where('id', $userId)->update(['hasDashboard' => false]);
        });

        Once::flush();
    }

    /**
     * Returns whether the current user is allowed to use widgets of the given type.
     *
     * The type must be registered with {@see WidgetTypes}, and selectable for the current user.
     * Unlike calling `isSelectable()` directly, this ignores whether the user already has a widget of that type,
     * so it can be used to check the user’s existing widgets.
     *
     * @param  string  $type  The widget type
     */
    public function isWidgetTypeAvailable(string $type): bool
    {
        /** @var class-string<WidgetInterface>|null $widgetType */
        $widgetType = $this->widgetTypes->types()->first(fn (string $registered) => $registered === $type);

        if ($widgetType === null) {
            return false;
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

        return $this->getAllWidgets()->contains(fn (WidgetInterface $widget) => $widget::class === $type);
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

        $config = $this->getInheritedWidgets()[$row->inheritedKey]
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

        /**
         * Legacy widgets run validation through the ->validate() method.
         */
        if ($runValidation && ! $widget->validate()) {
            Log::info('Widget not saved due to validation error.', ['widget' => $widget]);

            throw ValidationException::withMessages($widget->getFirstErrors());
        }

        DB::beginTransaction();

        try {
            $widgetModel = $this->getUserWidgetModelById($widget->id);
            $inherited = $widgetModel->inheritedKey === null
                ? null
                : $this->getInheritedWidgets()[$widgetModel->inheritedKey] ?? null;

            if ($inherited !== null) {
                // Only what differs from the inherited widget is kept.
                $inheritedWidget = $this->createWidget($inherited);
                $inheritedSettings = $inheritedWidget->getSettings();
                $widgetModel->color = $widget->color === $inheritedWidget->color ? null : ($widget->color ?? '');
                $widgetModel->settings = array_filter(
                    $widget->getSettings(),
                    fn (mixed $value, string $name) => ! array_key_exists($name, $inheritedSettings) || Json::encode($value) !== Json::encode($inheritedSettings[$name]),
                    ARRAY_FILTER_USE_BOTH,
                ) ?: null;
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
                    $this->reorderWidgets($this->getAllWidgets()->map(fn (WidgetInterface $widget) => $widget->id)->all());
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
     * @return Collection<int, WidgetInterface>
     */
    private function resolveUserWidgets(CraftUser $user): Collection
    {
        $inherited = $this->getInheritedWidgets();
        $rows = $this->getUserWidgetModels($user);

        if ($this->addInheritedWidgetModels($user, $inherited, $rows)) {
            $rows = $this->getUserWidgetModels($user);
        }

        $inheritedOrder = array_flip(array_keys($inherited));

        return $rows
            ->filter(fn (Models\Widget $row) => $row->inheritedKey === null
                || (! $row->hidden && isset($inherited[$row->inheritedKey]) && ! $inherited[$row->inheritedKey]['hidden']))
            // Widgets the user put in order first, then the inherited widgets they haven't, in their inherited order.
            ->sortBy(fn (Models\Widget $row) => [
                $row->sortOrder === null ? 1 : 0,
                $row->sortOrder ?? $inheritedOrder[$row->inheritedKey] ?? PHP_INT_MAX,
                $row->id,
            ])
            ->map(fn (Models\Widget $row) => $row->inheritedKey === null
                ? Widget::fromConfig($row)
                : $this->inheritedWidget($row, $inherited[$row->inheritedKey]))
            ->values();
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
            array_filter($inherited, fn (array $config) => ! $config['hidden']),
            array_flip($rows->pluck('inheritedKey')->filter()->all()),
        );

        if ($new === []) {
            return false;
        }

        $isLegacyDashboard = (bool) User::where('id', $user->getCraftUserId())->value('hasDashboard');
        // The types of the user's own widgets, each of which hides one inherited widget of its type.
        $ownTypes = $rows
            ->whereNull('inheritedKey')
            ->map(fn (Models\Widget $row) => Widget::fromConfig($row)->getType())
            ->all();
        $added = false;

        foreach ($new as $key => $config) {
            $type = $this->createWidget($config)->getType();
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

            Models\Widget::create([
                'userId' => $user->getCraftUserId(),
                'inheritedKey' => $key,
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
        $widget = $this->createWidget([
            'id' => $row->id,
            'type' => $config['type'],
            'settings' => array_replace($config['settings'] ?? [], $row->settings ?? []),
            'colspan' => $row->colspan ?? $config['colspan'] ?? null,
        ]);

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
