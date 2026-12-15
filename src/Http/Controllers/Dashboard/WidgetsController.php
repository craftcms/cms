<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Dashboard;

use CraftCms\Cms\Dashboard\Contracts\WidgetInterface;
use CraftCms\Cms\Dashboard\CustomWidgets;
use CraftCms\Cms\Dashboard\Dashboard;
use CraftCms\Cms\Dashboard\Widgets\Custom;
use CraftCms\Cms\Dashboard\Widgets\Widget;
use CraftCms\Cms\Dashboard\WidgetTypes;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @since 6.0.0
 */
readonly class WidgetsController
{
    use InteractsWithWidgets;

    public function __construct(
        private Dashboard $dashboard,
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
        ]);

        $type = (string) $data['type'];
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

        return $this->saveAndReturnWidget($widget);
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

        // Create a new widget model with the new settings
        $settings = $widget instanceof Custom
            ? $widget->getSettings()
            : $request->input('settings', []);

        Validator::validate($settings, $widget->getRules());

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
     * The dashboard loads it when a widget's settings are opened, and again when a reactive setting changes.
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

            if (! $this->dashboard->isWidgetTypeAvailable($type)) {
                throw ValidationException::withMessages([
                    'type' => 'Invalid widget type.',
                ]);
            }

            /** @var class-string<WidgetInterface> $type */
            $widget = $this->dashboard->createWidget([
                'type' => $type,
                'settings' => $data['settings'] ?? [],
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

        $this->dashboard->changeWidgetColspan($request->input('id'), $request->input('colspan'));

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

    private function saveAndReturnWidget(WidgetInterface $widget): JsonResponse
    {
        if (! $this->dashboard->saveWidget($widget)) {
            throw ValidationException::withMessages(['widget' => 'Couldn’t save widget.']);
        }

        return new JsonResponse(['info' => $this->getWidgetData($widget)]);
    }
}
