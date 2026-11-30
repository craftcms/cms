<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue;

use Craft;

/**
 * BaseBatchedElementJob is the base class for large jobs that may need to spawn
 * additional jobs to complete the workload, which perform actions on elements.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
abstract class BaseBatchedElementJob extends BaseBatchedJob
{
    /** @internal */
    public string $bulkOpKey;

    private bool $endingBulkOp = false;

    /**
     * @inheritdoc
     */
    protected function before(): void
    {
        $this->bulkOpKey = Craft::$app->getElements()->beginBulkOp();
    }

    /**
     * @inheritdoc
     */
    protected function beforeBatch(): void
    {
        Craft::$app->getElements()->resumeBulkOp($this->bulkOpKey);
    }

    /**
     * @inheritdoc
     */
    protected function after(): void
    {
        $this->endingBulkOp = true;
        Craft::$app->getElements()->endBulkOp($this->bulkOpKey);
    }

    /**
     * @inheritdoc
     */
    protected function stopped(): void
    {
        // The key isn't set if the job failed before the bulk operation began, and
        // after() may have already ended it if an EVENT_AFTER_BULK_OP handler threw
        if (isset($this->bulkOpKey) && !$this->endingBulkOp) {
            $this->endingBulkOp = true;
            Craft::$app->getElements()->endBulkOp($this->bulkOpKey);
        }
    }
}
