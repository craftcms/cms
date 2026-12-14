<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Concerns;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Enums\ElementCapability;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

/**
 * Draftable provides draft functionality for elements.
 *
 * This trait contains properties and methods for managing element drafts, including
 * draft metadata (name, notes, creator), provisional draft handling, and lifecycle
 * methods for saving and deleting drafts.
 *
 * @internal
 */
trait Draftable
{
    /**
     * @var int|null The ID of the draft’s row in the `drafts` table
     */
    #[ElementProperty(ElementPropertyType::Int, 'The draft ID (from the `drafts` table).', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public ?int $draftId = null;

    /**
     * @var bool Whether the element is a draft that is about to be applied to the canonical element.
     */
    public bool $applyingDraft = false;

    /**
     * @var bool Whether this is a provisional draft.
     */
    public bool $isProvisionalDraft = false;

    /**
     * @var bool Whether provisional changes have been loaded onto this element.
     */
    public bool $hasProvisionalChanges = false;

    /**
     * @var int|null The creator’s ID
     */
    public ?int $draftCreatorId = null;

    /**
     * @var string|null The draft name
     */
    #[ElementProperty(ElementPropertyType::String, 'The name of the draft.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public ?string $draftName = null;

    /**
     * @var string|null The draft notes
     */
    #[ElementProperty(ElementPropertyType::String, 'The notes for the draft.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public ?string $draftNotes = null;

    /**
     * @var bool Whether to track changes in this draft
     */
    public bool $trackDraftChanges = true;

    /**
     * @var bool Whether the draft should be marked as saved (if unpublished).
     */
    public bool $markDraftAsSaved = true;

    /**
     * @var User|null|false The creator
     */
    private User|false|null $draftCreator = null;

    /**
     * @var int|null The creator ID that `$draftCreator` was cached for
     */
    private ?int $draftCreatorCacheId = null;

    /**
     * Returns the draft’s creator.
     */
    public function getDraftCreator(): ?User
    {
        // Ignore a creator cached for another creator ID, such as one cloned from the element a draft was created from
        if (isset($this->draftCreator) && $this->draftCreatorCacheId === $this->draftCreatorId) {
            return $this->draftCreator ?: null;
        }

        if (! $this->draftCreatorId) {
            return null;
        }

        /** @var User|null $creator */
        $creator = User::find()
            ->id($this->draftCreatorId)
            ->status(null)
            ->first();

        $this->setDraftCreator($creator);

        return $creator;
    }

    public function setDraftCreator(?User $creator = null): void
    {
        $this->draftCreator = $creator ?? false;
        $this->draftCreatorCacheId = $creator->id ?? $this->draftCreatorId;
    }

    public function getDraftName(): ?string
    {
        return $this->draftName;
    }

    public function handleDraftSave(): void
    {
        if (! $this->getIsDraft()) {
            return;
        }

        DB::table(Table::DRAFTS)
            ->where('id', $this->draftId)
            ->update([
                'provisional' => $this->isProvisionalDraft,
                'name' => $this->draftName,
                'notes' => $this->draftNotes,
                'dateLastMerged' => Query::prepareDateForDb($this->dateLastMerged),
                'saved' => $this->markDraftAsSaved,
            ]);
    }

    public function handleDraftDelete(): void
    {
        if (! $this->getIsDraft()) {
            return;
        }

        if (! $this->hardDelete) {
            return;
        }

        DB::table(Table::DRAFTS)->delete($this->draftId);
    }

    public function canCreateDrafts(User $user): bool
    {
        return $user->can('createDrafts', $this);
    }

    public function canDuplicateAsDraft(User $user): bool
    {
        // if anything, this will be more lenient than canDuplicate()
        return $user->can('duplicate', $this);
    }

    #[ElementProperty(ElementPropertyType::Boolean, 'Returns whether this is a draft.', readable: true, writable: false, requires: ElementCapability::Drafts)]
    public function getIsDraft(): bool
    {
        return ! empty($this->draftId);
    }

    public static function hasDrafts(): bool
    {
        return false;
    }
}
