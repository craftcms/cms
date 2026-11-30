<?php

declare(strict_types=1);

use craft\base\Batchable;
use craft\helpers\Queue as QueueHelper;
use craft\queue\BaseBatchedJob;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Artisan;

uses(DatabaseTestCase::class);

class CancellableLegacyBatchedJob extends BaseBatchedJob
{
    public static array $processed = [];

    public static int $stopped = 0;

    public static ?string $cancelUid = null;

    protected function loadData(): Batchable
    {
        return new class() implements Batchable {
            public function count(): int
            {
                return 5;
            }

            public function getSlice(int $offset, int $limit): iterable
            {
                return array_slice(['a', 'b', 'c', 'd', 'e'], $offset, $limit);
            }
        };
    }

    protected function processItem(mixed $item): void
    {
        self::$processed[] = $item;

        if ($item === 'b' && self::$cancelUid !== null) {
            app(JobProgress::class)->cancel(self::$cancelUid);
        }
    }

    protected function stopped(): void
    {
        self::$stopped++;
    }
}

beforeEach(function() {
    config()->set('queue.default', 'database');
    CancellableLegacyBatchedJob::$processed = [];
    CancellableLegacyBatchedJob::$stopped = 0;
    CancellableLegacyBatchedJob::$cancelUid = null;
});

function workLegacyQueueOnce(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);
}

function legacyQueueSize(): int
{
    return app(QueueManager::class)->connection('database')->size(Cms::config()->queue->name);
}

function cancelOnlyLegacyJob(): void
{
    app(JobProgress::class)->cancel(app(JobProgress::class)->getActive()->sole()->uid);
}

it('stops a legacy batched job cancelled between items without spawning the next batch', function() {
    QueueHelper::push(new CancellableLegacyBatchedJob(['batchSize' => 3]));
    CancellableLegacyBatchedJob::$cancelUid = app(JobProgress::class)->getAll()->sole()->uid;

    workLegacyQueueOnce();

    expect(CancellableLegacyBatchedJob::$processed)->toBe(['a', 'b'])
        ->and(CancellableLegacyBatchedJob::$stopped)->toBe(1)
        ->and(legacyQueueSize())->toBe(0);
});

it('stops a legacy batched job whose later batch is cancelled before it runs', function() {
    QueueHelper::push(new CancellableLegacyBatchedJob(['batchSize' => 3]));
    workLegacyQueueOnce();
    cancelOnlyLegacyJob();

    workLegacyQueueOnce();

    expect(CancellableLegacyBatchedJob::$processed)->toBe(['a', 'b', 'c'])
        ->and(CancellableLegacyBatchedJob::$stopped)->toBe(1)
        ->and(legacyQueueSize())->toBe(0);
});

it('does not run or stop a legacy batched job whose first batch is cancelled before it runs', function() {
    QueueHelper::push(new CancellableLegacyBatchedJob());
    cancelOnlyLegacyJob();

    workLegacyQueueOnce();

    expect(CancellableLegacyBatchedJob::$processed)->toBe([])
        ->and(CancellableLegacyBatchedJob::$stopped)->toBe(0)
        ->and(legacyQueueSize())->toBe(0);
});

it('runs every batch of a legacy batched job that is not cancelled', function() {
    QueueHelper::push(new CancellableLegacyBatchedJob(['batchSize' => 3]));

    workLegacyQueueOnce();
    workLegacyQueueOnce();

    expect(CancellableLegacyBatchedJob::$processed)->toBe(['a', 'b', 'c', 'd', 'e'])
        ->and(CancellableLegacyBatchedJob::$stopped)->toBe(0);
});
