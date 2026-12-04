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

    private bool $bulkOpEnded = false;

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
        $this->endBulkOp();
    }

    /**
     * @inheritdoc
     */
    protected function stopped(): void
    {
        $this->endBulkOp();
    }

    /**
     * Ends the bulk operation, unless it never began or was already ended, such as
     * when an [[\craft\services\Elements::EVENT_AFTER_BULK_OP]] handler threw.
     */
    private function endBulkOp(): void
    {
        if (!isset($this->bulkOpKey) || $this->bulkOpEnded) {
            return;
        }

        $this->bulkOpEnded = true;
        Craft::$app->getElements()->endBulkOp($this->bulkOpKey);
    }
}
