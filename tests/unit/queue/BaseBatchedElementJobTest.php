<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\queue;

use Craft;
use craft\base\Batchable;
use craft\events\BulkOpEvent;
use craft\queue\BaseBatchedElementJob;
use craft\queue\Queue;
use craft\services\Elements;
use craft\test\TestCase;
use RuntimeException;
use yii\base\Event;
use yii\queue\ExecEvent;
use yii\queue\RetryableJobInterface;

/**
 * Verifies that batched element jobs end their bulk operation however they stop.
 */
class BaseBatchedElementJobTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $startedKeys = [];

    /**
     * @var string[]
     */
    private array $endedKeys = [];

    private bool $failToEnd = false;

    protected function _before(): void
    {
        parent::_before();

        BaseBatchedElementJobTestJob::$processedItems = 0;
        Event::on(Elements::class, Elements::EVENT_BEFORE_BULK_OP, [$this, 'recordStart']);
        Event::on(Elements::class, Elements::EVENT_AFTER_BULK_OP, [$this, 'recordEnd']);
    }

    protected function _after(): void
    {
        Event::off(Elements::class, Elements::EVENT_BEFORE_BULK_OP, [$this, 'recordStart']);
        Event::off(Elements::class, Elements::EVENT_AFTER_BULK_OP, [$this, 'recordEnd']);
        $this->queue()->releaseAll();

        parent::_after();
    }

    public function recordStart(BulkOpEvent $event): void
    {
        $this->startedKeys[] = $event->key;
    }

    public function recordEnd(BulkOpEvent $event): void
    {
        $this->endedKeys[] = $event->key;

        if ($this->failToEnd) {
            throw new RuntimeException('Ending failed');
        }
    }

    public function testEndsBulkOpWhenReleasedMidBatch(): void
    {
        $this->runJob(new BaseBatchedElementJobTestJob(['releaseAfterFirstItem' => true]));

        self::assertSame(1, BaseBatchedElementJobTestJob::$processedItems);
        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testEndsBulkOpWhenReleasedAsBatchSplits(): void
    {
        $this->runJob(new BaseBatchedElementJobTestJob([
            'releaseAfterFirstItem' => true,
            'splitAfterFirstItem' => true,
        ]));

        self::assertSame(0, $this->queue()->getTotalJobs());
        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testEndsBulkOpWhenFailed(): void
    {
        $id = $this->runJob(new BaseBatchedElementJobTestJob(['failOnSecondItem' => true]));

        self::assertTrue($this->queue()->isFailed($id));
        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testDoesNotEndBulkOpWhenFailedJobWillBeRetried(): void
    {
        $id = $this->runJob(new RetryableBaseBatchedElementJobTestJob(['failOnSecondItem' => true]));

        self::assertFalse($this->queue()->isFailed($id));
        self::assertCount(1, $this->startedKeys);
        self::assertSame([], $this->endedKeys);
    }

    public function testEndsBulkOpOnceWhenEndingItFails(): void
    {
        $this->failToEnd = true;
        $this->runJob(new BaseBatchedElementJobTestJob());

        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testDoesNotEndBulkOpForJobItDidNotRun(): void
    {
        $queue = $this->queue();
        $job = new BaseBatchedElementJobTestJob(['batchIndex' => 1, 'bulkOpKey' => 'crashedjob']);
        $id = $queue->push($job);

        // How a worker reports an isolated subprocess that crashed or timed out
        $queue->handleError(new ExecEvent([
            'id' => $id,
            'job' => $job,
            'ttr' => 300,
            'attempt' => 1,
            'error' => new RuntimeException('Subprocess crashed'),
        ]));

        self::assertTrue($queue->isFailed($id));
        self::assertSame([], $this->endedKeys);
    }

    public function testDoesNotEndBulkOpThatNeverBegan(): void
    {
        (new BaseBatchedElementJobTestJob())->handleFailure();

        self::assertSame([], $this->endedKeys);
    }

    private function runJob(BaseBatchedElementJobTestJob $job): string
    {
        $queue = $this->queue();
        $id = $queue->push($job);
        $queue->executeJob($id);
        return $id;
    }

    private function queue(): Queue
    {
        $queue = Craft::$app->getQueue();
        self::assertInstanceOf(Queue::class, $queue);
        return $queue;
    }
}

/**
 * A batched element job that processes three integers and can be released or fail partway through.
 */
class BaseBatchedElementJobTestJob extends BaseBatchedElementJob
{
    public static int $processedItems = 0;

    public bool $releaseAfterFirstItem = false;
    public bool $failOnSecondItem = false;
    public bool $splitAfterFirstItem = false;

    /**
     * @inheritdoc
     */
    protected function loadData(): Batchable
    {
        return new class() implements Batchable {
            public function count(): int
            {
                return 3;
            }

            public function getSlice(int $offset, int $limit): iterable
            {
                return array_slice([1, 2, 3], $offset, $limit);
            }
        };
    }

    /**
     * @inheritdoc
     */
    protected function processItem(mixed $item): void
    {
        if ($this->failOnSecondItem && self::$processedItems === 1) {
            throw new RuntimeException('Item failed');
        }

        self::$processedItems++;

        if ($this->splitAfterFirstItem) {
            // Trips the TTR guard, so the batch ends after this item
            $this->ttr = 0;
        }

        if ($this->releaseAfterFirstItem) {
            /** @var Queue $queue */
            $queue = Craft::$app->getQueue();
            $queue->release($queue->getJobId());
        }
    }
}

/**
 * A batched element job that the queue retries when it fails.
 */
class RetryableBaseBatchedElementJobTestJob extends BaseBatchedElementJobTestJob implements RetryableJobInterface
{
    public function getTtr(): int
    {
        return 300;
    }

    public function canRetry($attempt, $error): bool
    {
        return true;
    }
}
