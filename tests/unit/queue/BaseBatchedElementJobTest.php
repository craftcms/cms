<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\queue;

use Craft;
use craft\base\Batchable;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\BulkOpEvent;
use craft\queue\BaseBatchedElementJob;
use craft\test\TestCase;
use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue as YiiQueue;
use yii\queue\sync\Queue as SyncQueue;

class BaseBatchedElementJobTest extends TestCase
{
    /**
     * Another worker can take the next batch and end the bulk operation, so the deferred events from this batch
     * must be stored before the next batch is queued.
     */
    public function testStoresDeferredBulkOpEventsBeforeQueuingTheNextBatch(): void
    {
        BulkOpEvent::defer(Entry::class, BaseBatchedElementJobTestJob::EVENT_NAME, function(): void {
        });

        $queue = new SyncQueue();
        $job = new BaseBatchedElementJobTestJob(['batchSize' => 1]);
        $storedEvents = null;
        $handler = function(PushEvent $event) use ($job, &$storedEvents): void {
            $event->handled = true;
            $storedEvents = (new Query())
                ->select(['eventName'])
                ->from(Table::BULKOPEVENTS)
                ->where(['key' => $job->bulkOpKey])
                ->column(Craft::$app->getElements()->bulkOpDb);
        };
        $queue->on(YiiQueue::EVENT_BEFORE_PUSH, $handler);

        try {
            $job->execute($queue);
        } finally {
            $queue->off(YiiQueue::EVENT_BEFORE_PUSH, $handler);
        }

        self::assertSame([BaseBatchedElementJobTestJob::EVENT_NAME], $storedEvents);
    }
}

/**
 * A two-item batched element job that triggers a deferred bulk operation event for each item.
 */
class BaseBatchedElementJobTestJob extends BaseBatchedElementJob
{
    public const EVENT_NAME = 'testDeferredBulkOpEvent';

    /**
     * @inheritdoc
     */
    protected function loadData(): Batchable
    {
        return new class() implements Batchable {
            /**
             * @inheritdoc
             */
            public function count(): int
            {
                return 2;
            }

            /**
             * @inheritdoc
             */
            public function getSlice(int $offset, int $limit): iterable
            {
                return array_slice([1, 2], $offset, $limit);
            }
        };
    }

    /**
     * @inheritdoc
     */
    protected function processItem(mixed $item): void
    {
        Event::trigger(Entry::class, self::EVENT_NAME);
    }
}
