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
use craft\services\Elements;
use craft\test\TestCase;
use RuntimeException;
use yii\base\Event;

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

    protected function _before(): void
    {
        parent::_before();

        Event::on(Elements::class, Elements::EVENT_BEFORE_BULK_OP, [$this, 'recordStart']);
        Event::on(Elements::class, Elements::EVENT_AFTER_BULK_OP, [$this, 'recordEnd']);
    }

    protected function _after(): void
    {
        Event::off(Elements::class, Elements::EVENT_BEFORE_BULK_OP, [$this, 'recordStart']);
        Event::off(Elements::class, Elements::EVENT_AFTER_BULK_OP, [$this, 'recordEnd']);
        Craft::$app->getQueue()->releaseAll();

        parent::_after();
    }

    public function recordStart(BulkOpEvent $event): void
    {
        $this->startedKeys[] = $event->key;
    }

    public function recordEnd(BulkOpEvent $event): void
    {
        $this->endedKeys[] = $event->key;
    }

    public function testEndsBulkOpWhenReleasedMidBatch(): void
    {
        $this->runJob(new BaseBatchedElementJobTestJob(['releaseAfterItems' => 1]));

        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testEndsBulkOpWhenFailed(): void
    {
        $this->runJob(new BaseBatchedElementJobTestJob(['failAfterItems' => 1]));

        self::assertCount(1, $this->startedKeys);
        self::assertSame($this->startedKeys, $this->endedKeys);
    }

    public function testDoesNotEndBulkOpWhenFailedBeforeItBegan(): void
    {
        $this->runJob(new BaseBatchedElementJobTestJob(['failToLoad' => true]));

        self::assertSame([], $this->startedKeys);
        self::assertSame([], $this->endedKeys);
    }

    private function runJob(BaseBatchedElementJobTestJob $job): void
    {
        $queue = Craft::$app->getQueue();
        $id = $queue->push($job);
        $queue->executeJob($id);
    }
}

/**
 * A batched element job that processes integers and can be released or fail partway through.
 */
class BaseBatchedElementJobTestJob extends BaseBatchedElementJob
{
    public ?int $releaseAfterItems = null;
    public ?int $failAfterItems = null;
    public bool $failToLoad = false;
    private int $processed = 0;

    /**
     * @inheritdoc
     */
    protected function loadData(): Batchable
    {
        $failToLoad = $this->failToLoad;

        return new class($failToLoad) implements Batchable {
            public function __construct(private bool $failToLoad)
            {
            }

            public function count(): int
            {
                return 3;
            }

            public function getSlice(int $offset, int $limit): iterable
            {
                if ($this->failToLoad) {
                    throw new RuntimeException('Loading failed');
                }

                return array_slice([1, 2, 3], $offset, $limit);
            }
        };
    }

    /**
     * @inheritdoc
     */
    protected function processItem(mixed $item): void
    {
        if ($this->failAfterItems !== null && $this->processed >= $this->failAfterItems) {
            throw new RuntimeException('Item failed');
        }

        $this->processed++;

        if ($this->releaseAfterItems !== null && $this->processed >= $this->releaseAfterItems) {
            $queue = Craft::$app->getQueue();
            $queue->release($queue->getJobId());
        }
    }
}
