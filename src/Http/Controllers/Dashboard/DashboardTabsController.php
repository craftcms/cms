<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Dashboard;

use CraftCms\Cms\Dashboard\Dashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The current user's changes to their dashboard's tabs.
 *
 * @since 6.0.0
 */
readonly class DashboardTabsController
{
    public function __construct(
        private Dashboard $dashboard,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);

        return new JsonResponse(['key' => $this->dashboard->createTab(trim($data['name']))]);
    }

    public function rename(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', $this->visibleTab()],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $this->dashboard->renameTab($data['key'], trim($data['name']));

        return new JsonResponse;
    }

    public function reorder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keys' => ['required', 'array'],
            'keys.*' => ['required', 'string', $this->visibleTab()],
        ]);

        $this->dashboard->reorderTabs($data['keys']);

        return new JsonResponse;
    }

    public function delete(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', $this->visibleTab()]]);

        try {
            $this->dashboard->deleteTab($data['key']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['key' => $e->getMessage()]);
        }

        return new JsonResponse;
    }

    public function moveWidget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => [
                'required',
                'integer',
                Rule::exists('widgets', 'id')->where('userId', $request->craftUser()?->getCraftUserId()),
            ],
            'tab' => ['required', 'string', $this->visibleTab()],
        ]);

        $this->dashboard->moveWidgetToTab((int) $data['id'], $data['tab']);

        return new JsonResponse;
    }

    private function visibleTab(): In
    {
        return Rule::in(array_keys($this->dashboard->getTabs()));
    }
}
