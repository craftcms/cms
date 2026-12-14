<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Elements;

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Elements\Concerns\CreatesElement;
use CraftCms\Cms\Http\Controllers\Elements\Concerns\SavesElement;
use CraftCms\Cms\Http\Controllers\Elements\Concerns\UpdatesFieldLayout;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\Responses\ElementResponse;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Users;
use CraftCms\Cms\View\DeltaRegistry;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class UpdateFieldLayoutController
{
    use CreatesElement;
    use SavesElement;
    use UpdatesFieldLayout;

    public function __construct(
        protected ElementRequest $request,
        private DeltaRegistry $deltaRegistry,
    ) {}

    public function __invoke(): Response
    {
        if ($this->request->has('elementId') || $this->request->has('elementUid')) {
            $element = $this->request->element();
        } else {
            $element = $this->createElement();
        }

        // Prevalidate?
        $invalidNestedElementIds = null;
        if ($this->request->boolean('prevalidate') && $element->enabled && $element->getEnabledForSite()) {
            $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
            $element->validate();
            $invalidNestedElementIds = $element->getInvalidNestedElementIds();
        }

        /**
         * see https://github.com/craftcms/cms/issues/14635#issuecomment-2349006694 for details
         *
         * @var Element|Response|null $element
         */
        if ($element instanceof Response) {
            return $element;
        }

        if (! $element || $element->getIsRevision()) {
            abort(400, 'No element was identified by the request.');
        }

        Gate::authorize('view', $element);

        $this->applyParamsToElement($element);

        // Show the photo picked in a user’s Photo field. `users/save-user` sets it, or a copy of it, as their photo on save.
        if ($element instanceof User && $this->shouldApplyParams() && is_array($photo = $this->request->input('photo')) && array_is_list($photo)) {
            $element->setPhoto(app(Users::class)->selectedPhoto($element, $photo));
        }

        // Make sure nothing just changed that would prevent the user from saving
        Gate::authorize('view', $element);

        $data = $this->fieldLayoutData($element);
        if ($invalidNestedElementIds !== null) {
            $data['invalidNestedElementIds'] = $invalidNestedElementIds;
        }

        $data += [
            'initialDeltaValues' => $this->deltaRegistry->getInitialValues(),
            'uiLabel' => $element->getUiLabel(),
            // Lets the editor re-baseline its activity poll after changes it made itself,
            // such as nested elements saved into the element, which bump its `dateUpdated`
            'updatedTimestamp' => $element->dateUpdated?->getTimestamp(),
            'canonicalUpdatedTimestamp' => $element->getCanonical()->dateUpdated?->getTimestamp(),
        ];

        return new ElementResponse()->success($element, 'Field layout updated.', $data, true);
    }
}
