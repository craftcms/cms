<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Concerns;

use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Enums\ElementCapability;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Queries\Contracts\NestedElementQueryInterface;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use DateTimeInterface;

/**
 * HasCanonical provides support for canonical elements and their derivatives.
 *
 * This trait contains methods for tracking and managing the relationship between
 * canonical (source) elements and their derivatives such as drafts and revisions,
 * including merging upstream changes from the canonical element into derivatives.
 *
 * @property int|null $canonicalId The element's canonical ID
 * @property-read string $canonicalUid The element's canonical UID
 * @property-read bool $isCanonical Whether this is the canonical element
 * @property-read bool $isDerivative Whether this is a derivative element, such as a draft or revision
 * @property ElementInterface|null $canonical The canonical element, if one exists for the current site
 *
 * @internal
 */
trait HasCanonical
{
    /**
     * @var DateTimeInterface|null The date that the canonical element was last merged into this one
     */
    public ?DateTimeInterface $dateLastMerged = null;

    /**
     * @var bool Whether recent changes to the canonical element are being merged into this element.
     */
    public bool $mergingCanonicalChanges = false;

    /**
     * @var bool Whether the element is being updated from a derivative element, such as a draft or revision.
     *
     * If this is true, the derivative element can be accessed via [[duplicateOf]].
     */
    public bool $updatingFromDerivative = false;

    /**
     * @see getCanonicalId()
     * @see setCanonicalId()
     * @see getIsCanonical()
     * @see getIsDerivative()
     */
    private ?int $_canonicalId = null;

    /**
     * @see getCanonical()
     */
    private ElementInterface|false|null $_canonical = null;

    /**
     * @see getCanonical()
     */
    private ElementInterface|false|null $_canonicalAnySite = null;

    /**
     * @see getCanonicalUid()
     */
    private ?string $_canonicalUid = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIsCanonical(): bool
    {
        return ! isset($this->_canonicalId);
    }

    public function getIsDerivative(): bool
    {
        return ! $this->getIsCanonical();
    }

    public function getCanonical(bool $anySite = false): ElementInterface
    {
        if ($this->getIsCanonical()) {
            return $this;
        }

        $prop = $anySite ? '_canonicalAnySite' : '_canonical';

        if (! isset($this->{$prop})) {
            $query = static::find()
                ->id($this->_canonicalId)
                ->siteId($anySite ? '*' : $this->siteId)
                ->preferSites([$this->siteId])
                ->structureId($this->structureId)
                ->unique()
                ->status([static::STATUS_ENABLED, static::STATUS_DISABLED, static::STATUS_ARCHIVED])
                ->trashed(null)
                ->ignorePlaceholders();

            if ($this instanceof NestedElementInterface && $query instanceof NestedElementQueryInterface) {
                $query->fieldId($this->getField()?->id);
            }

            $this->{$prop} = $query->one();
        }

        return $this->{$prop} ?: $this;
    }

    public function setCanonical(ElementInterface $element): void
    {
        if ($this->getIsCanonical()) {
            throw new NotSupportedException('setCanonical() can only be called on a derivative element.');
        }

        $this->_canonical = $element;

        // It's also what getCanonical(true) finds, as that prefers this element's site.
        if ($element->siteId === $this->siteId) {
            $this->_canonicalAnySite = $element;
        }
    }

    #[ElementProperty(ElementPropertyType::Int, 'Returns the {element}’s canonical ID.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public function getCanonicalId(): ?int
    {
        return $this->_canonicalId ?? $this->id;
    }

    public function setCanonicalId(?int $canonicalId): void
    {
        $this->_canonicalId = $canonicalId !== $this->id ? $canonicalId : null;
        $this->_canonical = null;
    }

    #[ElementProperty(ElementPropertyType::String, 'Returns the {element}’s canonical UUID.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public function getCanonicalUid(): ?string
    {
        if ($this->getIsCanonical()) {
            return $this->uid;
        }

        if ($this->_canonical) {
            return $this->_canonical->uid;
        }

        $this->_canonicalUid ??= static::find()
            ->id($this->_canonicalId)
            ->site('*')
            ->status(null)
            ->ignorePlaceholders()
            ->select(['elements.uid'])
            ->one()?->uid;

        return $this->_canonicalUid;
    }

    #[ElementProperty(ElementPropertyType::Boolean, 'Returns whether this is an unpublished draft.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public function getIsUnpublishedDraft(): bool
    {
        return $this->getIsDraft() && $this->getIsCanonical();
    }

    public function mergeCanonicalChanges(): void
    {
        if (($canonical = $this->getCanonical()) === $this) {
            return;
        }

        // Update any attributes that were modified upstream.
        // Older entry revisions can have `id` recorded as changed, but the derivative must keep its own ID.
        foreach ($this->getOutdatedAttributes() as $attribute) {
            if ($attribute !== 'id' && ! $this->isAttributeModified($attribute)) {
                $this->{$attribute} = $canonical->{$attribute};
            }
        }

        foreach ($this->getOutdatedFields() as $fieldHandle) {
            if (
                ! $this->isFieldModified($fieldHandle) &&
                ($field = $this->fieldByHandle($fieldHandle)) !== null
            ) {
                $field->copyValue($canonical, $this);
            }
        }
    }
}
