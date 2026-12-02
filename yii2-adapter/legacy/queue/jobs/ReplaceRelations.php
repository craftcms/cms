<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue\jobs;

use Craft;
use craft\base\Batchable;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\behaviors\CustomFieldBehavior;
use craft\db\QueryBatcher;
use craft\elements\db\ElementQueryInterface;
use craft\fields\BaseRelationField;
use craft\i18n\Translation;
use craft\queue\BaseBatchedElementJob;
use Illuminate\Support\Collection;
use Throwable;

/**
 * ReplaceRelations job
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.10.0
 * @deprecated in Craft 6.0.0. Use {@see \CraftCms\Cms\Element\Jobs\ReplaceRelations} instead.
 */
class ReplaceRelations extends BaseBatchedElementJob
{
    /**
     * @var class-string<ElementInterface> The element type that contains the relations
     */
    public string $sourceElementType;

    /**
     * @var class-string<ElementInterface> The element type that is being related
     */
    public string $targetElementType;

    /**
     * @var int[] The source element IDs to update
     */
    public array $sourceIds;

    /**
     * @var int[] The element IDs to replace
     */
    public array $oldTargetIds;

    /**
     * @var int The element ID to use as a replacement
     */
    public int $newTargetId;

    /**
     * Creates a job that replaces relations to elements with another element, in the relation fields of every
     * element of a type that relates to them, including drafts and disabled elements.
     *
     * Create it before the elements are deleted, while their relations can still be found.
     *
     * @param class-string<ElementInterface> $sourceElementType The element type that contains the relations
     * @param class-string<ElementInterface> $targetElementType The element type that is being related
     * @param int[] $oldTargetIds The element IDs to replace
     * @param int $newTargetId The element ID to use as a replacement
     * @since 5.13.0
     */
    public static function create(string $sourceElementType, string $targetElementType, array $oldTargetIds, int $newTargetId): self
    {
        return new self([
            'sourceElementType' => $sourceElementType,
            'targetElementType' => $targetElementType,
            'sourceIds' => $sourceElementType::find()
                ->siteId('*')
                ->unique()
                ->relatedTo(['targetElement' => $oldTargetIds])
                ->status(null)
                ->drafts(null)
                ->provisionalDrafts(null)
                ->revisions(null)
                ->ids(),
            'oldTargetIds' => $oldTargetIds,
            'newTargetId' => $newTargetId,
        ]);
    }

    /**
     * @inheritdoc
     */
    protected function loadData(): Batchable
    {
        $query = $this->sourceElementType::find()
            ->id($this->sourceIds)
            ->siteId('*')
            // Drafts and disabled elements are collected as sources too. Revisions are left as they were saved.
            ->drafts(null)
            ->provisionalDrafts(null)
            ->status(null)
            ->orderBy('elements.id')
            ->orderBy('elements_sites.siteId');

        return new QueryBatcher($query);
    }

    /**
     * @inheritdoc
     */
    protected function processItem(mixed $item): void
    {
        /** @var ElementInterface $item */
        $customFields = collect($item->getFieldLayout()?->getCustomFields());

        /** @var Collection<BaseRelationField> $relationFields */
        $relationFields = $customFields->filter(fn($field) => (
            $field instanceof BaseRelationField &&
            $field::elementType() === $this->targetElementType
        ));

        if ($relationFields->isEmpty()) {
            return;
        }

        /** @var CustomFieldBehavior $behavior */
        $behavior = $item->getBehavior('customFields');
        $saveElement = false;

        foreach ($relationFields as $field) {
            $this->processRelationField($item, $field, $behavior->{$field->handle}, $saveElement);
        }

        if ($saveElement) {
            $item->ruleset->useScenario(Element::SCENARIO_ESSENTIALS);
            $item->resaving = true;

            try {
                Craft::$app->getElements()->saveElement($item, false, false);
            } catch (Throwable $e) {
                Craft::$app->getErrorHandler()->logException($e);
            }
        }
    }

    private function processRelationField(ElementInterface $item, BaseRelationField $field, mixed $value, bool &$saveElement): void
    {
        if (!is_array($value)) {
            /** @var ElementQueryInterface $value */
            $value = $item->getFieldValue($field->handle);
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

        $value = array_map(fn($id) => (int)$id, array_values(array_filter($value)));

        $newValue = array_values(array_unique(
            array_map(fn($id) => in_array($id, $this->oldTargetIds) ? $this->newTargetId : $id, $value)
        ));

        if ($value !== $newValue) {
            $item->setFieldValue($field->handle, $newValue);
            $saveElement = true;
        }
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string
    {
        return Translation::prep('app', 'Replacing {type} relations', [
            'type' => $this->targetElementType::lowerDisplayName(),
        ]);
    }
}
