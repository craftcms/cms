<?php

/**
 * @link https://craftcms.com/
 *
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\queue;

use Craft;
use craft\base\Batchable;
use craft\helpers\Queue as QueueHelper;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\PHP;
use yii\queue\RetryableJobInterface;

use function CraftCms\Cms\t;

/**
 * BaseBatchedJob is the base class for large jobs that may need to spawn
 * additional jobs to complete the workload.
 *
 * ::: warning
 * Batched jobs should *always* be pushed to the queue using [[QueueHelper::push()]],
 * so the `priority` and `ttr` settings can be maintained for additional spawned jobs.
 * :::
 *
 * :::warning
 * Spawned jobs are cloned from the current job, so any public properties that are set to objects which aren't
 * `serialize()`-friendly should be excluded via `__sleep()`, and any private/protected properties will need
 * to be reset to their default values via `__wakeup()` to avoid uninitialized property errors.
 * :::
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 *
 * @since 4.4.0
 * @deprecated in Craft 6.0.0. Use [[CraftCms\Cms\Queue\BatchedJob]] instead.
 */
abstract class BaseBatchedJob extends BaseJob
{
    /**
     * @var int The number of items that should be processed in a single batch
     */
    public int $batchSize = 100;

    /**
     * @var int The index of the current batch (starting with `0`)
     */
    public int $batchIndex = 0;

    /**
     * @var int The offset to start fetching items by.
     */
    public int $itemOffset = 0;

    /**
     * @var int|null The job’s priority
     */
    public ?int $priority = null;

    /**
     * @var int|null The job’s TTR
     */
    public ?int $ttr = null;

    private ?Batchable $_data = null;

    private ?int $_totalItems = null;

    /**
     * {@inheritdoc}
     */
    public function init(): void
    {
        parent::init();

        $this->ttr ??= ($this instanceof RetryableJobInterface ? $this->getTtr() : null)
            ?? Craft::$app->getQueue()->ttr;
    }

    public function __sleep(): array
    {
        return array_keys(Craft::getObjectVars($this));
    }

    /**
     * Loads the batchable data.
     */
    abstract protected function loadData(): Batchable;

    /**
     * Returns the batchable data.
     */
    final protected function data(): Batchable
    {
        if (!isset($this->_data)) {
            $this->_data = $this->loadData();
        }

        return $this->_data;
    }

    /**
     * Returns the total number of items across all the batches.
     */
    final protected function totalItems(): int
    {
        if (!isset($this->_totalItems)) {
            $this->_totalItems = $this->data()->count();
        }

        return $this->_totalItems;
    }

    /**
     * Returns the total number of batches.
     */
    final protected function totalBatches(): int
    {
        return (int) ceil($this->totalItems() / $this->batchSize);
    }

    /**
     * {@inheritdoc}
     */
    public function execute($queue): void
    {
        $items = $this->data()->getSlice($this->itemOffset, $this->batchSize);

        $memoryLimit = PHP::sizeToBytes(ini_get('memory_limit'));
        $startMemory = $memoryLimit != -1 ? memory_get_usage() : null;
        $start = microtime(true);

        if ($this->itemOffset === 0) {
            $this->before();
        }

        $this->beforeBatch();

        $i = 0;

        foreach ($items as $item) {
            $step = $this->itemOffset + 1;
            $total = $this->totalItems();
            $this->setProgress($queue, $step / $total, I18N::prep('{step, number} of {total, number}', [
                'step' => $step,
                'total' => $total,
            ]));
            $this->processItem($item);
            $this->itemOffset++;
            $i++;

            // Make sure the job is still reserved before continuing or spawning the next batch.
            // No job ID means Yii's queue isn't the one running this, so there's
            // nothing to ask: `isReserved()` resolves through `status()`, which is
            // written against Yii's queue table rather than Laravel's. Treat it as
            // "can't tell" and keep going, rather than quietly abandoning the batch.
            if ($queue instanceof Queue && ($jobId = $queue->getJobId()) !== null && !$queue->isReserved($jobId)) {
                $this->stopped();
                return;
            }

            // Make sure we're not getting uncomfortably close to the memory limit
            if ($startMemory !== null) {
                $memory = memory_get_usage();
                $avgMemory = ($memory - $startMemory) / $i;
                if ($memory + ($avgMemory * 15) > $memoryLimit) {
                    break;
                }
            }

            // Make sure we don't hit the TTR, even if the next item takes twice as long as the average
            $runningTime = microtime(true) - $start;
            $avgRunningTime = $runningTime / $i;
            if ($this->ttr !== null && $runningTime + ($avgRunningTime * 2) > $this->ttr) {
                break;
            }
        }

        $this->afterBatch();

        // Spawn another job if there are more items, unless this batch didn't get any,
        // such as when items were deleted after they were counted
        if ($i > 0 && $this->itemOffset < $this->totalItems()) {
            $nextJob = clone $this;
            $nextJob->batchIndex++;
            QueueHelper::push($nextJob, $this->priority, 0, $this->ttr, $queue);
        } else {
            $this->after();
        }
    }

    /**
     * Processes an item.
     */
    abstract protected function processItem(mixed $item): void;

    /**
     * Does things before the first item of the first batch.
     *
     * @since 5.0.0
     */
    protected function before(): void
    {
    }

    /**
     * Does things after the last item of the last batch.
     *
     * @since 5.0.0
     */
    protected function after(): void
    {
    }

    /**
     * Does things when the job stops before the last item of the last batch, because
     * it was released between items or failed without being retried automatically.
     *
     * It can be called before [[before()]] if the first batch fails while loading its items.
     * A failed job can still be retried from the Queue Manager, which resumes it, so [[after()]]
     * may be called after this.
     *
     * It isn't called if the process running the job crashes or exceeds its TTR. Releasing a job
     * between items only calls it when Yii’s queue runs the job, not Laravel’s.
     *
     * @since 5.13.0
     */
    protected function stopped(): void
    {
    }

    /**
     * Called once the job has failed and won’t be retried automatically.
     *
     * @internal
     */
    public function handleFailure(): void
    {
        $this->stopped();
    }

    /**
     * Does things before the first item of the current batch.
     *
     * @since 5.0.0
     */
    protected function beforeBatch(): void
    {
    }

    /**
     * Does things after the last item of the current batch.
     *
     * @since 5.0.0
     */
    protected function afterBatch(): void
    {
    }

    /**
     * {@inheritdoc}
     */
    final public function getDescription(): ?string
    {
        $description = $this->description ?? $this->defaultDescription();
        $totalBatches = $this->totalBatches();
        if ($totalBatches <= 1) {
            return $description;
        }

        return t('{description} (batch {index, number} of {total, number})', [
            'description' => t($description),
            'index' => $this->batchIndex + 1,
            'total' => $totalBatches,
        ]);
    }
}
