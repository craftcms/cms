<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Events\ElementEditorPayloadResolving;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Elements\Concerns\SavesElement;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\ViewModels\AssetEditViewModel;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders the Inertia asset edit screen.
 *
 * The legacy `EditElementController` still serves slideouts and the element
 * types that haven't been ported.
 *
 * @since 6.0.0
 */
class EditAssetController
{
    use SavesElement;

    public function __construct(
        protected readonly ElementRequest $request,
    ) {}

    public function __invoke(): Response|InertiaResponse
    {
        $element = $this->request->element(
            ['id' => $this->request->route('id') ?? $this->request->integer('elementId')],
            strictSite: false,
        );

        if ($element instanceof Response) {
            return $element;
        }

        if (! $element instanceof Asset) {
            abort(400, 'No asset was identified by the request.');
        }

        $this->applyParamsToElement($element);

        // Relation fields that validate related elements open them prevalidated.
        if ($this->request->boolean('prevalidate') && $element->enabled && $element->getEnabledForSite()) {
            $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
            $element->validate();
        }

        $viewModel = new AssetEditViewModel(
            asset: $element,
            request: $this->request,
            canSave: $this->canSave($element, $this->request->craftUser()),
        );

        event($event = new ElementEditorPayloadResolving($element, $viewModel->toArray(), 'main-form'));

        return Inertia::render('assets/Edit', $event->data);
    }
}
