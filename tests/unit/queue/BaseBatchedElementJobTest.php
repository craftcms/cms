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
use craft\helpers\Db;
use craft\queue\BaseBatchedElementJob;
use craft\test\TestCase;
use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue as YiiQueue;
use yii\queue\sync\Queue as SyncQueue;

class BaseBatchedElementJobTest extends TestCase
{
    /**
     * Another worker can take the next batch and end the bulk operation, so a batch must store its deferred events
     * before the next batch is queued. If the same worker runs the next batch, it must still replay them without
     * reading them back, as the database may be a replica that hasn't caught up yet.
     */
    public function testStoresAndReplaysDeferredBulkOpEventsAcrossBatches(): void
    {
        $calls = 0;
        BulkOpEvent::defer(Entry::class, BaseBatchedElementJobTestJob::EVENT_NAME, function () use (&$calls): void {
            $calls++;
        });
        $unrelatedCalls = 0;
        BulkOpEvent::defer(Entry::class, 'testUnrelatedEvent', function () use (&$unrelatedCalls): void {
            $unrelatedCalls++;
        });

        $db = Craft::$app->getElements()->bulkOpDb;
        $queue = new SyncQueue();
        $job = new BaseBatchedElementJobTestJob(['batchSize' => 1, 'triggerEvent' => [1]]);
        $storedEvents = null;
        $nextJob = null;
        $ended = false;
        $handler = function (PushEvent $event) use ($job, $db, &$storedEvents, &$nextJob): void {
            $event->handled = true;
            $nextJob = $event->job;
            // Push handlers aren't part of the batch
            Event::trigger(Entry::class, 'testUnrelatedEvent');
            $storedEvents = (new Query())
                ->select(['eventName'])
                ->from(Table::BULKOPEVENTS)
                ->where(['key' => $job->bulkOpKey])
                ->column($db);
        };
        $queue->on(YiiQueue::EVENT_BEFORE_PUSH, $handler);

        try {
            $job->execute($queue);
            $queue->off(YiiQueue::EVENT_BEFORE_PUSH, $handler);

            self::assertSame([BaseBatchedElementJobTestJob::EVENT_NAME], $storedEvents);
            self::assertInstanceOf(BaseBatchedElementJobTestJob::class, $nextJob);

            // Hide the stored rows, as a lagging replica would, or as another worker that handled them would
            Db::delete(Table::BULKOPEVENTS, ['key' => $job->bulkOpKey], db: $db);

            // The bulk operation no longer applies to this worker's later jobs
            self::assertNotContains($job->bulkOpKey, Craft::$app->getElements()->getBulkOpKeys());
            Event::trigger(Entry::class, 'testUnrelatedEvent');

            // Storing triggers again, such as when the request ends, mustn't recreate the rows or store the
            // unrelated event under the bulk operation
            BulkOpEvent::storeTriggers();
            self::assertSame(0, (int)(new Query())->from(Table::BULKOPEVENTS)->where(['key' => $job->bulkOpKey])->count('*', $db));

            $nextJob->execute($queue);
            $ended = true;

            self::assertSame(1, $calls);
            self::assertSame(0, $unrelatedCalls);
        } finally {
            $queue->off(YiiQueue::EVENT_BEFORE_PUSH, $handler);
            // End the bulk operation if the test failed before it did, as its rows are on a connection the test
            // doesn't roll back
            if (!$ended) {
                Craft::$app->getElements()->endBulkOp($job->bulkOpKey);
            }
        }
    }
}

/**
 * A two-item batched element job that triggers a deferred bulk operation event for the given items.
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
     * @var int[]|null The items that trigger the event, or `null` for all of them
     */
    public ?array $triggerEvent = null;

    /**
     * @inheritdoc
     */
    protected function processItem(mixed $item): void
    {
        if ($this->triggerEvent === null || in_array($item, $this->triggerEvent, true)) {
            Event::trigger(Entry::class, self::EVENT_NAME);
        }
    }
}
