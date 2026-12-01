<?php

/**
 * @link https://craftcms.com/
 *
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue;

use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Support\Str;

/**
 * BaseBatchedElementJob is the base class for large jobs that may need to spawn
 * additional jobs to complete the workload, which perform actions on elements.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 *
 * @since 5.0.0
 * @deprecated in Craft 6.0.0. Use [[CraftCms\Cms\Queue\BatchedElementJob]] instead.
 */
abstract class BaseBatchedElementJob extends BaseBatchedJob
{
    /**
     * @var string The bulk operation key for the current batch sequence.
     *
     * It's set when the job is created, so it's in every batch's queued payload.
     * It isn't set for first batches queued before 6.0.0-beta.3.
     *
     * @internal
     */
    public string $bulkOpKey;

    /**
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        if (!isset($this->bulkOpKey)) {
            $this->bulkOpKey = Str::random(10);
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function before(): void
    {
        $this->bulkOpKey = BulkOps::start($this->bulkOpKey ?? null);
    }

    /**
     * {@inheritdoc}
     */
    protected function beforeBatch(): void
    {
        BulkOps::resume($this->bulkOpKey);
    }

    /**
     * {@inheritdoc}
     */
    protected function after(): void
    {
        BulkOps::end($this->bulkOpKey);
    }

    /**
     * {@inheritdoc}
     */
    protected function stopped(): void
    {
        // The key isn't set for first batches queued before 6.0.0-beta.3
        if (isset($this->bulkOpKey)) {
            BulkOps::end($this->bulkOpKey);
        }
    }
}
