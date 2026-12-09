<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\deletionblockers;

use craft\base\ElementInterface;
use craft\queue\JobInterface;

/**
 * ReplaceableDeletionBlockerInterface defines an element deletion blocker for references that can be moved to another
 * element of the same type before the deletion, as the control panel’s “Replace relations” action does.
 *
 * The `elements_delete` MCP tool resolves these blockers when it’s passed `replaceRelationsWith`.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
interface ReplaceableDeletionBlockerInterface extends DeletionBlockerInterface
{
    /**
     * Returns the jobs that replace the references with another element.
     *
     * It’s called before the elements are deleted, while their references can still be found. The jobs are queued once
     * they’re deleted.
     *
     * @param ElementInterface $replacement The element that should take the deleted elements’ place
     * @return JobInterface[]
     */
    public function getReplacementJobs(ElementInterface $replacement): array;
}
