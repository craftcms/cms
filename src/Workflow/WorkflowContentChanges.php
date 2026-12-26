<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use CraftCms\Cms\Workflow\Models\WorkflowRun;
use Illuminate\Container\Attributes\Singleton;
use WeakMap;

/**
 * @internal
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class WorkflowContentChanges
{
    /** @var WeakMap<ElementInterface, list<int>> */
    private WeakMap $writes;

    /** @var WeakMap<ElementInterface, list<int>> */
    private WeakMap $deletions;

    public function __construct(
        private Drafts $drafts,
        private Workflows $workflows,
    ) {
        $this->writes = new WeakMap;
        $this->deletions = new WeakMap;
    }

    public function handleElementSaving(ElementSaving $event): void
    {
        $draftIds = $event->element->mergingCanonicalChanges
            ? []
            : $this->drafts->getDraftIdsForElement($event->element);

        if ($draftIds === []) {
            unset($this->writes[$event->element]);

            return;
        }

        $this->writes[$event->element] = $draftIds;
    }

    public function handleElementPersisted(ElementPersisted $event): void
    {
        $element = $event->element;
        $draftIds = $this->writes[$element] ?? [];
        unset($this->writes[$element]);

        if ($draftIds === []) {
            return;
        }

        $source = $element->propagatingFrom ?? $element;
        if ($source->resaving && $source instanceof Element) {
            $fieldsChanged = $event->fieldContentChanged || array_any($source->getExplicitlyDirtyFields(), function (string $handle) use ($source): bool {
                $field = $source->getFieldLayout()?->getFieldByHandle($handle);

                return $field !== null && $field::dbType() === null && ! $field instanceof MissingField;
            });
        } else {
            $fieldsChanged = $element->getDirtyFields() !== [];
        }
        if (! $fieldsChanged && $element->getDirtyAttributes() === []) {
            return;
        }

        if ($this->isApplyingDraft($element) && WorkflowRun::query()
            ->whereIn('draftId', $draftIds)
            ->where('status', WorkflowStatus::Approved)
            ->exists()) {
            return;
        }

        $this->workflows->contentChangedByDraftIds($draftIds);
    }

    /**
     * Whether a save is part of applying an approved draft: the draft itself,
     * or anything saved along with it — copies propagating to other sites and
     * nested elements, in any combination.
     */
    private function isApplyingDraft(ElementInterface $element): bool
    {
        $queue = [$element];
        $visited = [];

        while (($element = array_shift($queue)) !== null) {
            if (isset($visited[spl_object_id($element)])) {
                continue;
            }

            $visited[spl_object_id($element)] = true;

            if ($element->applyingDraft) {
                return true;
            }

            if ($element->propagatingFrom !== null) {
                $queue[] = $element->propagatingFrom;
            }

            if ($element instanceof NestedElementInterface && ($owner = $element->getOwner()) !== null) {
                $queue[] = $owner;
            }
        }

        return false;
    }

    public function handleElementLifecycleDeleting(ElementLifecycleDeleting $event): void
    {
        $this->deletions[$event->element] = $event->element->mergingCanonicalChanges
            ? []
            : $this->drafts->getDraftIdsForElement($event->element);
    }

    public function handleElementLifecycleDeleted(ElementLifecycleDeleted $event): void
    {
        $draftIds = $this->deletions[$event->element] ?? [];
        unset($this->deletions[$event->element]);

        if ($draftIds !== []) {
            $this->workflows->contentChangedByDraftIds($draftIds);
        }
    }
}
