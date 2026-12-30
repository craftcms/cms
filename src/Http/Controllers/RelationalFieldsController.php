<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Cp\Enums\ChipThumbSize;
use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Validation\Rules\ElementTypeRule;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @since 6.0.0
 */
readonly class RelationalFieldsController
{
    public function structuredInputHtml(
        Request $request,
        Drafts $drafts,
        Structures $structures,
    ): JsonResponse {
        $request->validate([
            'elementType' => ['required', 'string', new ElementTypeRule],
            'elementIds' => ['nullable', 'array'],
            'siteId' => ['nullable'],
            'branchLimit' => ['nullable', 'integer'],
            'containerId' => ['nullable'],
            'name' => ['nullable'],
            'selectionLabel' => ['nullable'],
        ]);

        $html = FormFields::elementSelectHtml([
            'elements' => $this->normalizedElements($request, $structures, $drafts),
            'id' => $request->input('containerId'),
            'name' => $request->input('name'),
            'selectionLabel' => $request->input('selectionLabel'),
            'elementType' => $request->input('elementType'),
            'maintainHierarchy' => true,
        ]);

        return new JsonResponse([
            'html' => $html,
            'headHtml' => HtmlStack::headHtml(),
            'bodyHtml' => HtmlStack::bodyHtml(),
        ]);
    }

    /**
     * The selection of a relation field that maintains hierarchy, in structure
     * order with any missing ancestors filled in and the branch limit applied,
     * in the shape the {@see ElementSelect} control draws from, for its view mode.
     */
    public function structuredElements(Request $request, Structures $structures, Drafts $drafts): JsonResponse
    {
        $request->validate([
            'elementType' => ['required', 'string', new ElementTypeRule],
            'elementIds' => ['nullable', 'array'],
            'elementIds.*' => ['integer'],
            'siteId' => ['nullable', 'integer'],
            'branchLimit' => ['nullable', 'integer'],
            'thumbSize' => ['nullable', Rule::enum(ChipThumbSize::class)],
            'viewMode' => ['nullable', Rule::in(ElementSelect::viewModes())],
        ]);
        $thumbSize = $request->enum('thumbSize', ChipThumbSize::class);
        $viewMode = $request->input('viewMode') ?? ElementSelect::VIEW_MODE_LIST;

        return new JsonResponse([
            'elements' => array_map(
                fn (ElementInterface $element): array => ElementSelect::presentation($element, $viewMode, $thumbSize),
                $this->normalizedElements($request, $structures, $drafts),
            ),
        ]);
    }

    /** @return list<ElementInterface> */
    private function normalizedElements(Request $request, Structures $structures, Drafts $drafts): array
    {
        /** @var class-string<ElementInterface> $elementType */
        $elementType = $request->input('elementType');
        $elementIds = $request->input('elementIds', []);

        if (empty($elementIds)) {
            return [];
        }

        $elements = $elementType::find()
            ->id($elementIds)
            ->siteId($request->input('siteId'))
            ->status(null)
            ->withStructure()
            ->all();

        // Fill in the gaps
        $structures->fillGapsInElements($elements);

        // Enforce the branch limit
        if ($branchLimit = $request->integer('branchLimit')) {
            $structures->applyBranchLimitToElements($elements, $branchLimit);
        }

        $drafts->loadProvisionalChanges($elements);

        return array_values($elements);
    }
}
