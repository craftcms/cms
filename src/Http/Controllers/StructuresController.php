<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Auth\Concerns\EnforcesPermissions;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Structure\Data\Structure;
use CraftCms\Cms\Structure\Models\StructureElement;
use CraftCms\Cms\Structure\Structures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class StructuresController
{
    use EnforcesPermissions;
    use RespondsWithFlash;

    private ?Structure $structure;

    private ?ElementInterface $element;

    public function __construct(
        private Request $request,
        private Structures $structures,
        Elements $elements,
    ) {
        $request->validate([
            'structureId' => ['required', 'integer'],
            'elementId' => ['required', 'integer'],
            'siteId' => ['required', 'integer'],
        ]);

        // The `integer` rule accepts a numeric string and leaves it a string,
        // so cast rather than passing it to an `int` parameter.
        $structureId = $request->integer('structureId');
        $elementId = $request->integer('elementId');
        $siteId = $request->integer('siteId');

        $this->requireSessionAuthorization("editStructure:$structureId");

        abort_if(
            ($this->structure = $structures->getStructureById($structureId)) === null,
            404,
            'Structure not found.'
        );

        abort_if(
            ($elementType = $elements->getElementTypeById($elementId)) === null,
            404,
            'Element not found.'
        );

        $this->element = $elementType::find()
            ->drafts(null)
            ->provisionalDrafts(null)
            ->id($elementId)
            ->siteId($siteId)
            ->status(null)
            ->structureId($structureId)
            ->one();

        abort_if(! isset($this->element), 404, 'Element not found.');
        abort_unless($this->isInStructure($elementId), 400, "Invalid element ID: $elementId");
    }

    public function getElementLevelDelta(): JsonResponse
    {
        return new JsonResponse([
            'delta' => $this->structures->getElementLevelDelta($this->structure->id, $this->element),
        ]);
    }

    public function moveElement(Elements $elements): Response
    {
        $this->request->validate([
            'prevId' => ['nullable', 'integer'],
            'parentId' => ['nullable', 'integer'],
        ]);

        $parentElementId = $this->request->integer('parentId');
        $prevElementId = $this->request->integer('prevId');

        if ($prevElementId) {
            $prevElement = $this->structureElement($elements, $prevElementId);
            $success = $this->structures->moveAfter($this->structure->id, $this->element, $prevElement);
        } elseif ($parentElementId) {
            $parentElement = $this->structureElement($elements, $parentElementId);
            $success = $this->structures->prepend($this->structure->id, $this->element, $parentElement);
        } else {
            $success = $this->structures->prependToRoot($this->structure->id, $this->element);
        }

        if ($success) {
            return $this->asSuccess();
        }

        return $this->asFailure();
    }

    /**
     * Returns an element in the structure being edited, or aborts with a 400.
     */
    private function structureElement(Elements $elements, int $elementId): ElementInterface
    {
        $element = $elements->getElementById($elementId, null, $this->element->siteId);

        abort_if(
            $element === null || ! $this->isInStructure($elementId),
            400,
            "Invalid element ID: $elementId",
        );

        return $element;
    }

    /**
     * Returns whether an element has a node in the structure being edited.
     *
     * The element query's `structureId` param only left-joins the structure,
     * so it doesn't filter out elements outside of it.
     */
    private function isInStructure(int $elementId): bool
    {
        return StructureElement::query()
            ->where('structureId', $this->structure->id)
            ->where('elementId', $elementId)
            ->exists();
    }
}
