<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\DeletionBlockers\Contracts;

use CraftCms\Cms\Element\Contracts\ElementInterface;

/**
 * An element deletion blocker for references that can be moved to another element of the same type before the
 * deletion, as the control panel’s “Replace relations” action does.
 *
 * The `elements_delete` MCP tool resolves these blockers when it’s passed `replaceRelationsWith`.
 *
 * @since 6.0.0
 */
interface ReplaceableDeletionBlockerInterface extends DeletionBlockerInterface
{
    /**
     * Returns the jobs that replace the references with another element.
     *
     * It’s called before the elements are deleted, while their references can still be found. The jobs are
     * dispatched once they’re deleted.
     *
     * @param  ElementInterface  $replacement  The element that should take the deleted elements’ place
     * @return list<object> Jobs that `dispatch()` accepts
     */
    public function getReplacementJobs(ElementInterface $replacement): array;
}
