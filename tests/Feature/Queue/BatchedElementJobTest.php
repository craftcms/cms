<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\BulkOp\Events\BulkOpCompleted;
use CraftCms\Cms\Element\BulkOp\Events\BulkOpStarting;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Facades\BulkOps;
use CraftCms\Cms\Tests\Feature\Queue\TestClasses\TestBatchedElementJob;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('can be dispatched to the queue', function () {
    Queue::fake();

    $job = new TestBatchedElementJob(EntryElement::class);

    dispatch($job);

    Queue::assertPushed(TestBatchedElementJob::class);
});

it('provides a description', function () {
    $job = new TestBatchedElementJob(EntryElement::class);

    expect($job->getDescription())->toBe('Test Element Job');
});

it('begins bulk operation on first batch', function () {
    Entry::factory()->create();

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 100;

    $job->handle();

    expect($job->bulkOpKey)->not->toBeEmpty();
});

it('processes elements when executed', function () {
    Entry::factory()->count(3)->create();

    $elementIds = EntryElement::find()
        ->collect()
        ->pluck('id')
        ->toArray();

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 100;

    $job->handle();

    expect($job->processedElementIds)->toContain(...$elementIds);
});

it('respects criteria when loading elements', function () {
    Entry::factory()->count(3)->create();

    $entries = EntryElement::find()->collect();
    $targetEntry = $entries->first();

    $job = new TestBatchedElementJob(
        EntryElement::class,
        ['id' => $targetEntry->id],
    );
    $job->batchSize = 100;

    $job->handle();

    expect($job->processedElementIds)->toHaveCount(1)
        ->and($job->processedElementIds)->toContain($targetEntry->id);
});

it('respects offset and limit criteria across batches', function () {
    $entryIds = Entry::factory()
        ->count(5)
        ->create()
        ->pluck('id')
        ->sort()
        ->values()
        ->all();

    Queue::fake();

    $job = new TestBatchedElementJob(
        EntryElement::class,
        [
            'id' => $entryIds,
            'offset' => 1,
            'limit' => 3,
        ],
    );
    $job->batchSize = 2;

    $job->handle();

    expect($job->processedElementIds)->toBe(array_slice($entryIds, 1, 2));

    Queue::assertPushed(TestBatchedElementJob::class, function (TestBatchedElementJob $nextJob) use ($entryIds) {
        $nextJob->handle();

        expect($nextJob->processedElementIds)->toBe(array_slice($entryIds, 1, 3));

        return true;
    });
});

it('spawns next batch for multi-batch element jobs', function () {
    // This test verifies that BatchedElementJob correctly inherits
    // the batch spawning behavior from BatchedJob.
    // The detailed batch spawning logic is tested in BatchedJobTest.

    // Create entries
    Entry::factory()->count(5)->create();

    // Get all entry IDs and verify we have enough
    $entries = EntryElement::find()->collect();

    expect($entries->count())->toBeGreaterThanOrEqual(5);

    Queue::fake();

    // Test with a small batch size (no timeout constraint)
    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 2;
    // Keep default timeout of 300 seconds

    $job->handle();

    // Verify that we processed exactly batchSize items (2)
    // if there are more than 2 entries
    if ($entries->count() > 2) {
        expect($job->itemOffset)->toBe(2);
    }
});

it('orders elements by id ascending', function () {
    Entry::factory()->count(3)->create();

    $expectedOrder = EntryElement::find()
        ->orderBy('elements.id')
        ->collect()
        ->pluck('id')
        ->toArray();

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 100;

    $job->handle();

    expect($job->processedElementIds)->toBe($expectedOrder);
});

it('resumes bulk operation for subsequent batches', function () {
    Entry::factory()->count(5)->create();

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 100;
    $job->bulkOpKey = 'existing-key';
    $job->itemOffset = 1;

    $job->handle();

    expect($job->bulkOpKey)->toBe('existing-key');
});

it('processes with empty result set without error', function () {
    $job = new TestBatchedElementJob(
        EntryElement::class,
        ['id' => 99999],
    );
    $job->batchSize = 100;

    $job->handle();

    expect($job->processedElementIds)->toBeEmpty();
});

/**
 * Pushes a job to the database queue, cancels it from the Queue Manager if asked, and runs one worker pass.
 */
function workOnDatabaseQueue(TestBatchedElementJob $job, bool $cancel = false): void
{
    Cms::config()->queue->runAutomatically(false);
    $queueName = Cms::config()->queue->name;
    $uuid = null;
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$uuid) {
        $uuid = $event->payload()['uuid'];
    });

    app(QueueManager::class)->connection('database')->push($job, queue: $queueName);

    if ($cancel) {
        app(JobProgress::class)->cancel($uuid);
    }

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queueName, '--once' => true]);
}

it('ends the bulk operation when cancelled mid-batch', function () {
    Entry::factory()->count(3)->create();
    Event::fake([BulkOpStarting::class, BulkOpCompleted::class]);

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 2;
    $job->cancelAfterElements = 1;

    workOnDatabaseQueue($job);

    expect(DB::table('jobs')->count())->toBe(0);
    Event::assertDispatched(fn (BulkOpStarting $event) => $event->key === $job->bulkOpKey);
    Event::assertDispatchedTimes(BulkOpCompleted::class, 1);
    Event::assertDispatched(fn (BulkOpCompleted $event) => $event->key === $job->bulkOpKey);
});

it('ends the bulk operation when a later batch is cancelled before it runs', function () {
    Entry::factory()->create();
    Event::fake([BulkOpStarting::class, BulkOpCompleted::class]);

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchIndex = 1;

    workOnDatabaseQueue($job, cancel: true);

    expect(DB::table('jobs')->count())->toBe(0);
    Event::assertNotDispatched(BulkOpStarting::class);
    Event::assertDispatchedTimes(BulkOpCompleted::class, 1);
    Event::assertDispatched(fn (BulkOpCompleted $event) => $event->key === $job->bulkOpKey);
});

it('does not end a bulk operation when the first batch is cancelled before it runs', function () {
    Entry::factory()->create();
    Event::fake([BulkOpStarting::class, BulkOpCompleted::class]);

    workOnDatabaseQueue(new TestBatchedElementJob(EntryElement::class), cancel: true);

    expect(DB::table('jobs')->count())->toBe(0);
    Event::assertNotDispatched(BulkOpStarting::class);
    Event::assertNotDispatched(BulkOpCompleted::class);
});

it('ends the bulk operation when the first batch fails', function () {
    Entry::factory()->create();
    Event::fake([BulkOpStarting::class, BulkOpCompleted::class]);

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->failAfterElements = 0;

    expect(fn () => dispatch($job))->toThrow(RuntimeException::class, 'Element failed');

    Event::assertDispatched(fn (BulkOpStarting $event) => $event->key === $job->bulkOpKey);
    Event::assertDispatchedTimes(BulkOpCompleted::class, 1);
    Event::assertDispatched(fn (BulkOpCompleted $event) => $event->key === $job->bulkOpKey);
});

it('ends the bulk operation once when a later batch fails', function () {
    Entry::factory()->count(2)->create();
    Event::fake([BulkOpStarting::class, BulkOpCompleted::class]);

    $job = new TestBatchedElementJob(EntryElement::class);
    $job->batchSize = 1;
    $job->failAfterElements = 1;

    expect(fn () => dispatch($job))->toThrow(RuntimeException::class, 'Element failed');

    Event::assertDispatchedTimes(BulkOpStarting::class, 1);
    Event::assertDispatchedTimes(BulkOpCompleted::class, 1);
    Event::assertDispatched(fn (BulkOpCompleted $event) => $event->key === $job->bulkOpKey);
});

it('ends the bulk operation once when a completion listener throws', function () {
    Entry::factory()->create();
    $completions = 0;
    Event::listen(BulkOpCompleted::class, function () use (&$completions) {
        $completions++;

        throw new RuntimeException('Listener failed');
    });

    expect(fn () => dispatch(new TestBatchedElementJob(EntryElement::class)))->toThrow(RuntimeException::class, 'Listener failed');

    expect($completions)->toBe(1);
});

it('does not end the bulk operation when a batch times out', function () {
    Event::fake([BulkOpCompleted::class]);

    $job = new TestBatchedElementJob(EntryElement::class);
    BulkOps::start($job->bulkOpKey);

    $job->failed(new TimeoutExceededException('Timed out'));

    Event::assertNotDispatched(BulkOpCompleted::class);
});
