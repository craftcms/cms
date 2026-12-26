<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Dashboard;

use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomWidgets;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\DashboardCustomizer;
use CraftCms\Cms\Dashboard\Widgets\Custom;
use CraftCms\Cms\Dashboard\Widgets\Markdown;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @since 6.0.0
 */
readonly class WidgetsController
{
    use InteractsWithWidgets;

    /** Where {@see reset()} keeps the dashboard it removed. */
    private const string RESET_SESSION_KEY = 'dashboard.reset';

    public function __construct(
        private Dashboard $dashboard,
        private DashboardCustomizer $customizer,
        private CustomWidgets $customWidgets,
        private WidgetTypes $widgetTypes,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string'],
            'settings' => ['nullable', 'array'],
            // Restoring a deleted widget passes its color back; a new widget is gray unless given one.
            'color' => ['sometimes', 'nullable', Rule::enum(Color::class)],
            // Restoring a deleted inherited widget passes its ID, so it's brought back rather than copied.
            'id' => ['sometimes', 'nullable', 'integer'],
            // The tab a new widget goes on, if not the first one.
            'tab' => ['sometimes', 'nullable', 'string', Rule::in($request->filled('tab') ? array_keys($this->dashboard->getTabs()) : [])],
        ]);

        if (isset($data['id'])) {
            // Rolled back if the user can't use it anymore.
            $restored = DB::transaction(function () use ($data): ?WidgetInterface {
                $widget = $this->dashboard->restoreInheritedWidget((int) $data['id']);
                abort_if($widget && ! $this->canUseWidget($widget), 403, 'User not authorized to use this widget.');

                return $widget;
            });

            if ($restored) {
                return new JsonResponse(['info' => $this->getWidgetData($restored), 'restored' => true]);
            }
        }

        $type = (string) $data['type'];

        // A Markdown widget admins added, by its key.
        if (str_starts_with($type, Markdown::class.':')) {
            $widget = $this->dashboard->addCustomWidget(substr($type, strlen(Markdown::class) + 1))
                ?? throw ValidationException::withMessages(['type' => 'This widget cannot be added.']);

            if (isset($data['tab'])) {
                $this->dashboard->moveWidgetToTab((int) $widget->id, $data['tab']);
            }

            return new JsonResponse(['info' => $this->getWidgetData($widget)]);
        }

        $widgetType = $this->widgetTypes->types()->first(fn (string $widgetType): bool => $widgetType === $type);
        $customDefinition = $widgetType ? null : $this->customWidgets->fromType($type);

        if (! $widgetType && ! $customDefinition) {
            throw ValidationException::withMessages([
                'type' => 'Invalid widget type.',
            ]);
        }

        $selectable = $widgetType
            ? $widgetType::isSelectable()
            : $this->dashboard->getAllWidgets()->doesntContain(
                fn (WidgetInterface $widget): bool => $widget instanceof Custom && $widget->definitionId === $customDefinition->id,
            );

        if (! $selectable) {
            throw ValidationException::withMessages(['type' => 'This widget cannot be added.']);
        }

        $settings = $data['settings'] ?? [];

        $widget = $customDefinition
            ? $this->dashboard->createWidget([
                'type' => Custom::class,
                'settings' => [
                    'definitionId' => $customDefinition->id,
                ],
            ])
            : $this->dashboard->createWidget([
                'type' => $widgetType,
                'settings' => $settings,
            ]);

        if (array_key_exists('color', $data)) {
            $widget->color = $data['color'];
        }

        $response = $this->saveAndReturnWidget($widget);

        if (isset($data['tab'])) {
            $this->dashboard->moveWidgetToTab((int) $widget->id, $data['tab']);
        }

        return $response;
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'settings' => ['sometimes', 'array'],
            'widgetId' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
        ]);

        $widget = $this->dashboard->getWidgetById($request->integer('widgetId'));

        abort_unless($this->canUseWidget($widget), 403, 'User not authorized to use this widget.');

        // Create a new widget model with the new settings. File-based widgets and widgets only Settings → Dashboard
        // can add, like Markdown widgets, keep the settings they're given there.
        $settings = $widget instanceof Custom || ($widget instanceof Widget && $widget::isProjectConfigOnly())
            ? $widget->getSettings()
            : $request->input('settings', []);

        // Settings left as they were were validated where they were set, which may allow more, such as templates in
        // project config.
        $current = $widget->getSettings();
        Validator::validate($settings, array_filter(
            $widget->getRules(),
            fn (mixed $rules, string $name): bool => ! array_key_exists($name, $settings)
                || ! array_key_exists($name, $current)
                || ! $this->customizer->same($settings[$name], $current[$name]),
            ARRAY_FILTER_USE_BOTH,
        ));

        $widget = $this->dashboard->createWidget([
            'id' => $widget->id,
            'colspan' => $widget->colspan,
            'color' => $widget->color,
            'type' => $widget::class,
            'settings' => $settings,
        ]);

        return $this->saveAndReturnWidget($widget);
    }

    /**
     * Returns a widget's settings UI: a saved widget's, with its saved settings, or a widget type's, with the given
     * settings.
     *
     * The dashboard loads it when a widget's settings are opened, and again when a reactive setting changes. Settings
     * that will be kept in project config, as in Settings → Dashboard, are `forProjectConfig`, for widget types that
     * support it.
     */
    public function refreshSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'widgetId' => [
                'nullable',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
            'type' => ['required_without:widgetId', 'nullable', 'string'],
            'settings' => ['nullable', 'array'],
            'namespace' => ['required', 'string'],
            'forProjectConfig' => ['boolean'],
        ]);

        if (isset($data['widgetId'])) {
            $widget = $this->dashboard->getWidgetById((int) $data['widgetId']);

            if (! $this->canUseWidget($widget)) {
                throw ValidationException::withMessages([
                    'type' => 'Invalid widget type.',
                ]);
            }
        } else {
            $type = (string) $data['type'];

            $forProjectConfig = (bool) ($data['forProjectConfig'] ?? false);

            if (
                ! $this->dashboard->isWidgetTypeAvailable($type)
                || ($forProjectConfig && ! is_subclass_of($type, ProjectConfigCompatible::class))
            ) {
                throw ValidationException::withMessages([
                    'type' => 'Invalid widget type.',
                ]);
            }

            /** @var class-string<WidgetInterface> $type */
            $widget = $this->dashboard->createWidget([
                'type' => $type,
                'settings' => $data['settings'] ?? [],
                'forProjectConfig' => $forProjectConfig,
            ]);

            // The settings UI evaluates the posted condition, so check it as saving would
            Validator::validate($data['settings'] ?? [], Arr::only($widget->getRules(), ['condition']));
        }

        return new JsonResponse([
            'ui' => $this->getWidgetSettingsUi($widget, $data['namespace']),
        ]);
    }

    public function updateColspan(Request $request): JsonResponse
    {
        $request->validate([
            'id' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
            'colspan' => ['required', 'integer', 'min:1', 'max:4'],
        ]);

        $this->dashboard->changeWidgetColspan($request->integer('id'), $request->integer('colspan'));

        return new JsonResponse;
    }

    public function updateColor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
            'color' => ['present', 'nullable', Rule::enum(Color::class)],
        ]);

        $this->dashboard->changeWidgetColor((int) $data['id'], Color::tryFrom((string) $data['color']));

        return new JsonResponse;
    }

    public function reorder(Request $request): JsonResponse
    {
        $ids = Json::decode($request->input('ids'));

        Validator::validate(['ids' => $ids], [
            'ids' => ['required', 'array'],
            'ids.*' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
        ]);

        $this->dashboard->reorderWidgets($ids);

        return new JsonResponse;
    }

    public function delete(Request $request): JsonResponse
    {
        $request->validate([
            'id' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
        ]);

        if (! $this->dashboard->deleteWidgetById($request->integer('id'))) {
            throw ValidationException::withMessages(['widget' => 'Couldn’t delete widget.']);
        }

        return new JsonResponse;
    }

    /**
     * Puts the user's dashboard back to the one they inherit, keeping what was removed for {@see undoReset()}.
     */
    public function reset(Request $request): JsonResponse
    {
        $request->session()->put(self::RESET_SESSION_KEY, $this->dashboard->resetUserWidgets());

        return new JsonResponse;
    }

    /**
     * Puts back the dashboard the user last reset.
     */
    public function undoReset(Request $request): JsonResponse
    {
        $snapshot = $request->session()->pull(self::RESET_SESSION_KEY);

        if (! is_array($snapshot) || $snapshot['userId'] !== $request->craftUser()?->getCraftUserId()) {
            throw ValidationException::withMessages(['dashboard' => 'There’s no dashboard reset to undo.']);
        }

        $this->dashboard->restoreUserWidgets($snapshot);

        return new JsonResponse;
    }

    private function saveAndReturnWidget(WidgetInterface $widget): JsonResponse
    {
        if (! $this->dashboard->saveWidget($widget)) {
            throw ValidationException::withMessages(['widget' => 'Couldn’t save widget.']);
        }

        return new JsonResponse(['info' => $this->getWidgetData($widget)]);
    }
}
