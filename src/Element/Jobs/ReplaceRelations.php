<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Jobs;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Queue\BatchedElementJob;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Contracts\Database\Query\Builder;
use Override;
use Throwable;

/**
 * @since 6.0.0
 */
class ReplaceRelations extends BatchedElementJob
{
    public function __construct(
        /** @var class-string<ElementInterface> */
        public string $sourceElementType,

        /** @var class-string<ElementInterface> */
        public string $targetElementType,

        /** @var int[] */
        public array $sourceIds,

        /** @var int[] */
        public array $oldTargetIds,

        public int $newTargetId,
    ) {
        parent::__construct();
    }

    /**
     * Creates a job that replaces relations to elements with another element, in the relation fields and Table field
     * relation columns of every element of a type that relates to them, including drafts and disabled elements.
     *
     * Create it before the elements are deleted, while their relations can still be found.
     *
     * @param  class-string<ElementInterface>  $sourceElementType  The element type that contains the relations
     * @param  class-string<ElementInterface>  $targetElementType  The element type that is being related
     * @param  int[]  $oldTargetIds  The element IDs to replace
     * @param  int  $newTargetId  The element ID to use as a replacement
     */
    public static function create(string $sourceElementType, string $targetElementType, array $oldTargetIds, int $newTargetId): self
    {
        return new self(
            sourceElementType: $sourceElementType,
            targetElementType: $targetElementType,
            sourceIds: $sourceElementType::find()
                ->siteId('*')
                ->unique()
                ->relatedTo(['targetElement' => $oldTargetIds])
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->ids(),
            oldTargetIds: $oldTargetIds,
            newTargetId: $newTargetId,
        );
    }

    #[Override]
    protected function getQuery(): Builder
    {
        return $this->sourceElementType::find()
            ->id($this->sourceIds)
            ->siteId('*')
            // Drafts and disabled elements are collected as sources too. Revisions are left as they were saved.
            ->drafts(null)
            ->provisionalDrafts(null)
            ->status(null)
            ->orderBy('elements.id')
            ->orderBy('elements_sites.siteId');
    }

    protected function processElement(ElementInterface $element): void
    {
        $customFields = collect($element->getFieldLayout()?->getCustomFields());

        $relationFields = $customFields->filter(fn (FieldInterface $field): bool => (
            $field instanceof BaseRelationField &&
            $field::elementType() === $this->targetElementType
        ));
        $tableFields = $customFields->filter(fn (FieldInterface $field): bool => $field instanceof Table);

        if ($relationFields->isEmpty() && $tableFields->isEmpty()) {
            return;
        }

        $saveElement = false;

        foreach ($relationFields as $field) {
            $this->processRelationField($element, $field, $saveElement);
        }

        foreach ($tableFields as $field) {
            /** @var Table $field */
            if ($field->replaceRelations($element, $this->oldTargetIds, $this->newTargetId)) {
                $saveElement = true;
            }
        }

        if ($saveElement) {
            $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
            $element->resaving = true;

            try {
                Elements::saveElement($element, false, false);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function processRelationField(ElementInterface $element, BaseRelationField $field, bool &$saveElement): void
    {
        /** @var Element $element */
        $value = $element->getCustomFieldRawValue($field->handle);

        // avoid a DB query if we can
        if (! is_array($value)) {
            /** @var ElementQueryInterface $value */
            $value = $element->getFieldValue($field->handle);
            $value = $value
                ->site('*')
                ->unique()
                ->status(null)
                ->drafts(null)
                ->withProvisionalDrafts()
                ->revisions(null)
                ->trashed(null)
                ->ids();
        }

        $value = array_map(fn ($id): int => (int) $id, array_values(array_filter($value)));

        $newValue = array_values(array_unique(
            array_map(fn ($id) => in_array($id, $this->oldTargetIds) ? $this->newTargetId : $id, $value)
        ));

        if ($value !== $newValue) {
            $element->setFieldValue($field->handle, $newValue);
            $saveElement = true;
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Replacing {type} relations', [
            'type' => $this->targetElementType::lowerDisplayName(),
        ]);
    }
}
