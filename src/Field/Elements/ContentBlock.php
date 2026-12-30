<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Elements;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Concerns\NestedElement;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Queries\ContentBlockQuery;
use CraftCms\Cms\Field\ContentBlock as ContentBlockField;
use CraftCms\Cms\Field\Elements\Concerns\LegacyConstants;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\Models\ContentBlock as ContentBlockModel;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Gql\Interfaces\Elements\ContentBlock as ContentBlockInterface;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use GraphQL\Type\Definition\Type;
use Override;

use function CraftCms\Cms\t;

/**
 * @method ContentBlockField getField()
 *
 * @since 6.0.0
 */
#[Ruleset(ContentBlockRules::class)]
class ContentBlock extends Element implements NestedElementInterface
{
    use LegacyConstants;
    use NestedElement;

    #[Override]
    public static function displayName(): string
    {
        return t('Content Block');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('content block');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Content Blocks');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('content blocks');
    }

    public static function refHandle(): string
    {
        return 'block';
    }

    #[Override]
    public static function hasDrafts(): bool
    {
        return true;
    }

    #[Override]
    public static function supportsRevisions(): bool
    {
        return true;
    }

    #[Override]
    public static function trackChanges(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return true;
    }

    /**
     * @return ContentBlockQuery The newly created [[ContentBlockQuery]] instance.
     */
    #[Override]
    public static function find(): ContentBlockQuery
    {
        return new ContentBlockQuery;
    }

    #[Override]
    protected static function defineFieldLayouts(?string $source): array
    {
        /** @var ContentBlockField[] $fields */
        $fields = app(Fields::class)->getFieldsByType(ContentBlockField::class)->all();

        return array_map(fn (ContentBlockField $field): FieldLayout => $field->getFieldLayout(), $fields);
    }

    /**
     * Returns the GraphQL type name that content block elements should use, based on their Content Block field.
     */
    public static function gqlTypeName(ContentBlockField $field): string
    {
        return sprintf('%s_ContentBlock', $field->layoutElement?->getOriginalHandle() ?? $field->handle);
    }

    #[Override]
    public static function baseGqlType(): Type
    {
        return ContentBlockInterface::getType();
    }

    /** @return list<int|array{siteId: int, propagate?: bool, enabledByDefault?: bool}> */
    #[Override]
    public function getSupportedSites(): array
    {
        return $this->getField()->getSupportedSitesForElement($this);
    }

    #[Override]
    protected function cacheTags(): array
    {
        return [
            "field:$this->fieldId",
            "owner:$this->ownerId",
        ];
    }

    #[Override]
    public function getUiLabel(): string
    {
        return '';
    }

    protected function uiLabel(): ?string
    {
        return null;
    }

    #[Override]
    public function getFieldLayout(): FieldLayout
    {
        return $this->getField()->getFieldLayout();
    }

    #[Override]
    public function getGqlTypeName(): string
    {
        return self::gqlTypeName($this->getField());
    }

    // Events
    // -------------------------------------------------------------------------

    /**
     * A content block created for an owner that already existed in its other sites gives those sites only the
     * values it shares with them, as the owner’s own fields would, rather than everything it was saved with.
     */
    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        if (
            $this->propagating &&
            $this->isNewForSite &&
            $this->propagatingFrom instanceof self &&
            $this->propagatingFrom->firstSave &&
            $this->ownerExistedInSite($this->propagatingFrom->getOwner(), $this->siteId)
        ) {
            foreach ($this->getFieldLayout()->getCustomFields() as $field) {
                if (
                    $field->getTranslationKey($this) !== $field->getTranslationKey($this->propagatingFrom) &&
                    ! ($this->propagateRequired && $field->layoutElement?->required)
                ) {
                    $this->setFieldValue($field->handle, null);
                }
            }
        }

        return parent::beforeSave($isNew);
    }

    /**
     * Lets the nested element fields of a content block created for an owner that already existed in its other sites
     * follow their own propagation methods there, rather than copy their elements to every site the block is new in.
     */
    #[Override]
    public function afterPropagate(bool $isNew): void
    {
        $owner = $this->getOwner();

        if ($isNew && $owner && ! $owner->propagateAll && ! $owner->getIsFresh()) {
            $this->propagateAll = false;
            $this->newSiteIds = array_values(array_filter(
                $this->newSiteIds,
                fn (int $siteId): bool => ! $this->ownerExistedInSite($owner, $siteId),
            ));
        }

        parent::afterPropagate($isNew);
    }

    /**
     * Returns whether the owner had a copy in the site before it was saved with this content block.
     */
    private function ownerExistedInSite(?ElementInterface $owner, int $siteId): bool
    {
        return $owner &&
            ! $owner->propagateAll &&
            ! $owner->getIsFresh() &&
            ! in_array($siteId, $owner->newSiteIds);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            // Get the content block record
            if (! $isNew) {
                $model = ContentBlockModel::findOrFail($this->id);
            } else {
                $model = new ContentBlockModel;
                $model->id = (int) $this->id;
            }

            $model->fieldId = $this->fieldId;
            $model->primaryOwnerId = $this->getPrimaryOwnerId();

            // Capture the dirty attributes from the record
            $dirtyAttributes = array_keys($model->getDirty());
            $model->save();

            $this->setDirtyAttributes($dirtyAttributes);

            $this->saveOwnership($isNew, Table::CONTENTBLOCKS);
        }

        parent::afterSave($isNew);
    }
}
