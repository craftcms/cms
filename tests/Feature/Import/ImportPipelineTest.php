<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Import\Data\ImportPlan as ImportPlanData;
use CraftCms\Cms\Import\Enums\ImportRunStatus;
use CraftCms\Cms\Import\Events\ImportChunkFinished;
use CraftCms\Cms\Import\Events\ImportChunkStarted;
use CraftCms\Cms\Import\Events\ImportDispatching;
use CraftCms\Cms\Import\Events\ImportFinished;
use CraftCms\Cms\Import\Events\ImportStarted;
use CraftCms\Cms\Import\Events\ImportStepFinished;
use CraftCms\Cms\Import\Events\ImportStepStarted;
use CraftCms\Cms\Import\Events\ItemImported;
use CraftCms\Cms\Import\Events\ItemImporting;
use CraftCms\Cms\Import\Import;
use CraftCms\Cms\Import\ImportRuns;
use CraftCms\Cms\Import\Jobs\FinishImport;
use CraftCms\Cms\Import\Jobs\Import as ImportJob;
use CraftCms\Cms\Import\Jobs\ImportPipeline;
use CraftCms\Cms\Import\Models\ImportRun;
use CraftCms\Cms\Support\Facades\ImportLog;
use CraftCms\Cms\SystemMessage\Import\SystemMessageImporter;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\BatchFake;

beforeEach(function () {
    Bus::fake();

    // resolvedSourcePath() resolves against @root, which points at the Testbench skeleton in tests
    $this->originalRoot = Aliases::get('@root');
    Aliases::set('@root', dirname(__DIR__, 3));

    $this->importPlan = new ImportPlanData([
        'name' => 'Pipeline Plan',
        'handle' => 'pipelinePlan',
        'uid' => 'plan-uid',
        'steps' => [
            new SystemMessageImporter(['uid' => 'step-1', 'source' => 'tests/Fixtures/Import/entries-plain-text.json']),
            new SystemMessageImporter(['uid' => 'step-2', 'source' => 'tests/Fixtures/Import/entries-plain-text.json']),
        ],
    ]);

    $this->step = fn (string $uid) => [
        'name' => "Step {$uid}",
        'uid' => $uid,
        'job' => new ImportJob($this->importPlan, $uid, 'run-id'),
    ];

    $this->batchWithFailures = fn (int $failedJobs) => new BatchFake(
        'batch-id', 'Step', 1, 0, $failedJobs, [], [], CarbonImmutable::now(),
    );

    $this->pendingBatches = function (): array {
        $pendingBatches = [];

        Bus::assertChained([
            Bus::chainedBatch(function (PendingBatch $batch) use (&$pendingBatches) {
                $pendingBatches[0] = $batch;

                return true;
            }),
            Bus::chainedBatch(function (PendingBatch $batch) use (&$pendingBatches) {
                $pendingBatches[1] = $batch;

                return true;
            }),
            FinishImport::class,
        ]);

        return $pendingBatches;
    };

    $this->run = fn (): ImportRun => ImportRun::query()->where('uid', 'run-id')->sole();
    app(ImportRuns::class)->start($this->importPlan, 'run-id', null, null);

    $this->runJob = function (int $start = 0): void {
        [$job] = new ImportJob($this->importPlan, 'step-1', 'run-id', $start)->withFakeBatch();
        $job->handle();
    };
});

afterEach(function () {
    Aliases::set('@root', $this->originalRoot);
});

it('chains a batch per step followed by the finish import job', function () {
    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();

    Bus::assertChained([
        Bus::chainedBatch(fn (PendingBatch $batch) => $batch->name === 'Step step-1' && $batch->allowsFailures()),
        Bus::chainedBatch(fn (PendingBatch $batch) => $batch->name === 'Step step-2' && $batch->allowsFailures()),
        FinishImport::class,
    ]);
});

it('dispatches nothing for a run canceled before the queue picked it up', function () {
    expect(app(Import::class)->cancelRun($this->importPlan, 'run-id'))->toBeTrue();

    new ImportPipeline([($this->step)('step-1')], $this->importPlan, 'run-id')->handle();

    Bus::assertNothingDispatched();
});

it('can’t be canceled once the queue has picked it up', function () {
    new ImportPipeline([($this->step)('step-1')], $this->importPlan, 'run-id')->handle();

    expect(app(Import::class)->cancelRun($this->importPlan, 'run-id'))->toBeFalse()
        ->and(($this->run)()->status)->toBe(ImportRunStatus::Running);
});

it('dispatches nothing when there are no steps', function () {
    new ImportPipeline([], $this->importPlan, 'run-id')->handle();

    Bus::assertNothingDispatched();
});

it('fails a step run whose batch had failed jobs', function () {
    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();
    $pendingBatches = ($this->pendingBatches)();

    $pendingBatches[0]->finallyCallbacks()[0](($this->batchWithFailures)(0));
    $pendingBatches[1]->finallyCallbacks()[0](($this->batchWithFailures)(1));

    expect(($this->run)()->steps['step-1']['status'])->toBe('successful')
        ->and(($this->run)()->steps['step-2']['status'])->toBe('failed');
});

it('fires the import finished event once with failures and finishes the run with errors when an item failed', function () {
    Event::fake([ImportFinished::class]);
    app(ImportRuns::class)->recordItems('run-id', 'step-1', 1, 1, ['failed' => 1]);
    app(ImportRuns::class)->stepFinished('run-id', 'step-1', false);

    new FinishImport($this->importPlan, 'run-id')->handle();

    Event::assertDispatchedTimes(ImportFinished::class, 1);
    Event::assertDispatched(fn (ImportFinished $event) => $event->importPlan->handle === 'pipelinePlan'
        && count($event->steps) === 2
        && $event->runId === 'run-id'
        && $event->hasFailures);
    expect(($this->run)()->status)->toBe(ImportRunStatus::FinishedWithErrors)
        ->and(($this->run)()->steps['step-1']['status'])->toBe('finishedWithErrors')
        ->and(($this->run)()->dateFinished)->not->toBeNull();
});

it('fails the run when one step had an item fail and another had a job fail', function () {
    app(ImportRuns::class)->recordItems('run-id', 'step-1', 1, 1, ['failed' => 1]);
    app(ImportRuns::class)->stepFinished('run-id', 'step-1', false);
    app(ImportRuns::class)->stepFinished('run-id', 'step-2', true);

    new FinishImport($this->importPlan, 'run-id')->handle();

    expect(($this->run)()->status)->toBe(ImportRunStatus::Failed);
});

it('fires the import finished event without failures when no step failed', function () {
    Event::fake([ImportFinished::class]);

    new FinishImport($this->importPlan, 'run-id')->handle();

    expect(($this->run)()->status)->toBe(ImportRunStatus::Successful);

    Event::assertDispatched(fn (ImportFinished $event) => $event->hasFailures === false);
});

it('gives the pipeline and every step job the same run ID when dispatching an import', function () {
    app(Import::class)->dispatchImport($this->importPlan);

    Bus::assertDispatched(function (ImportPipeline $pipeline) {
        $jobRunIds = array_map(fn (array $step) => (fn () => $this->runId)->call($step['job']), $pipeline->steps);

        return Str::isUuid($pipeline->runId) && $jobRunIds === [$pipeline->runId, $pipeline->runId];
    });
});

it('leaves disabled steps out when dispatching an import', function () {
    $this->importPlan->steps[0]->enabled(false);

    app(Import::class)->dispatchImport($this->importPlan);

    Bus::assertDispatched(fn (ImportPipeline $pipeline) => array_column($pipeline->steps, 'uid') === ['step-2']);
});

it('runs the pipeline and every step batch on the connection the import is dispatched on', function () {
    app(Import::class)->dispatchImport($this->importPlan, 'sync');
    $pipeline = Bus::dispatched(ImportPipeline::class)->first();

    expect($pipeline->connection)->toBe('sync');

    $pipeline->handle();

    expect(array_map(fn (PendingBatch $batch) => $batch->connection(), ($this->pendingBatches)()))->toBe(['sync', 'sync']);
});

it('refuses to dispatch an import plan that is already running', function () {
    $import = app(Import::class);

    expect($import->dispatchImport($this->importPlan))->toBeTrue()
        ->and($import->isRunning($this->importPlan))->toBeTrue()
        ->and($import->dispatchImport($this->importPlan))->toBeFalse();

    Bus::assertDispatchedTimes(ImportPipeline::class, 1);
});

it('lets an import plan run again once its import has finished', function () {
    $import = app(Import::class);
    $import->dispatchImport($this->importPlan);
    $pipeline = Bus::dispatched(ImportPipeline::class)->first();

    new FinishImport($this->importPlan, $pipeline->runId)->handle();

    expect($import->isRunning($this->importPlan))->toBeFalse();
});

it('lets an import plan run again once a step batch was canceled', function () {
    $import = app(Import::class);
    $import->dispatchImport($this->importPlan);
    $pipeline = Bus::dispatched(ImportPipeline::class)->first();
    $pipeline->handle();
    $pendingBatches = ($this->pendingBatches)();

    $pendingBatches[0]->finallyCallbacks()[0](new BatchFake(
        'batch-id', 'Step', 1, 0, 0, [], [], CarbonImmutable::now(), CarbonImmutable::now(),
    ));

    expect($import->isRunning($this->importPlan))->toBeFalse();
});

it('lets an import plan run again when it has no enabled steps', function () {
    $import = app(Import::class);
    Event::listen(fn (ImportDispatching $event) => $event->steps = []);
    $import->dispatchImport($this->importPlan);

    Bus::dispatched(ImportPipeline::class)->first()->handle();

    expect($import->isRunning($this->importPlan))->toBeFalse();
});

it('doesn’t mark an import plan as running when its dispatch is canceled', function () {
    $import = app(Import::class);
    Event::listen(fn (ImportDispatching $event) => $event->isValid = false);

    expect($import->dispatchImport($this->importPlan))->toBeFalse()
        ->and($import->isRunning($this->importPlan))->toBeFalse();
});

it('passes the run ID to the item importing and imported events', function () {
    Event::fake([ItemImporting::class, ItemImported::class]);

    app(Import::class)->importItem(new SystemMessageImporter, [
        'key' => 'my_message',
        'language' => 'en',
        'subject' => 'my subject',
        'body' => 'my body',
    ], [], 'run-id');

    Event::assertDispatched(fn (ItemImporting $event) => $event->runId === 'run-id');
    Event::assertDispatched(fn (ItemImported $event) => $event->runId === 'run-id'
        && $event->importedItem instanceof SystemMessage
        && $event->importedItem->exists
        && $event->importedItem->key === 'my_message');
});

it('records each item that fails in an import job, with its data, against its own step run', function () {
    Event::fake([ImportChunkFinished::class]);
    Event::listen(ItemImporting::class, fn () => throw new Exception('Item failed.'));

    ($this->runJob)();

    $steps = ($this->run)()->steps;

    expect($steps['step-1']['counts']['failed'])->toBe(3)
        ->and($steps['step-1']['failures'])->toHaveCount(3)
        ->and($steps['step-1']['failures'][1]['item'])->toBe(2)
        ->and($steps['step-1']['failures'][1]['message'])->toBe('Item failed.')
        ->and($steps['step-1']['failures'][1]['data'])->toBeArray()->not->toBeEmpty()
        ->and($steps['step-2']['counts']['failed'])->toBe(0);
    Event::assertDispatched(fn (ImportChunkFinished $event) => $event->hasFailures);
});

it('counts what happened to each item, and records the source it read', function () {
    $this->importPlan->steps[0]->source('tests/Fixtures/Import/system-messages.json');
    ImportRun::query()->delete();
    app(ImportRuns::class)->start($this->importPlan, 'run-id', null, null);
    ($this->runJob)();
    app(ImportRuns::class)->start($this->importPlan, 'run-id-2', null, null);
    [$job] = new ImportJob($this->importPlan, 'step-1', 'run-id-2')->withFakeBatch();
    $job->handle();

    $first = ($this->run)()->steps['step-1'];
    $second = ImportRun::query()->where('uid', 'run-id-2')->sole()->steps['step-1'];

    expect($first['counts'])->toBe(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0])
        ->and($first['total'])->toBe(2)
        ->and($first['progress'])->toBe(100)
        ->and($first['source'])->toBe(['name' => 'system-messages.json', 'size' => filesize(dirname(__DIR__, 2).'/Fixtures/Import/system-messages.json')])
        ->and($second['counts'])->toBe(['created' => 0, 'updated' => 0, 'unchanged' => 2, 'skipped' => 0, 'failed' => 0]);
});

it('records each validation error of an item that couldn’t be saved in the run state', function () {
    Event::fake([ImportChunkFinished::class]);
    Event::listen(ItemImporting::class, function () {
        $entry = new Entry(['id' => 317, 'title' => 'Set up your project']);
        $entry->errors()->add('title', 'Title cannot be blank.');

        throw new InvalidElementException($entry, 'Unable to save element being imported.');
    });

    ($this->runJob)();

    expect(app(Import::class)->runState($this->importPlan)['steps']['step-1']['failures'][0])->toMatchArray([
        'item' => 1,
        'message' => 'Unable to save element being imported.',
        'elementId' => 317,
        'title' => 'Set up your project',
        'problems' => [['path' => [], 'message' => 'Title cannot be blank.']],
    ]);
});

it('skips the first chunk of a step whose source is invalid', function () {
    Event::fake([ImportChunkStarted::class]);
    ImportLog::spy();
    $this->importPlan->steps[0]->source('tests/Fixtures/Import/missing.json');

    ($this->runJob)();

    Event::assertNotDispatched(ImportChunkStarted::class);
    ImportLog::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'Skipping import job for invalid step'));
});

it('doesn’t check the step’s source again in later chunks', function () {
    Storage::fake(Cms::config()->getImportDisk());
    Event::fake([ImportChunkStarted::class]);
    Event::listen(ItemImporting::class, fn (ItemImporting $event) => $event->isValid = false);
    $this->importPlan->steps[0]->batchSize(1);

    [$job, $batch] = new ImportJob($this->importPlan, 'step-1', 'run-id')->withFakeBatch();
    $job->handle();
    $this->importPlan->steps[0]->source('tests/Fixtures/Import/missing.json');
    [$nextJob] = $batch->added[0]->withFakeBatch();
    $nextJob->handle();

    Event::assertDispatchedTimes(ImportChunkStarted::class, 2);
});

it('fires the import started event with the plan’s steps and run ID', function () {
    Event::fake([ImportStarted::class]);

    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();

    Event::assertDispatchedTimes(ImportStarted::class, 1);
    Event::assertDispatched(fn (ImportStarted $event) => $event->importPlan === $this->importPlan
        && $event->steps === $this->importPlan->steps
        && $event->runId === 'run-id');
});

it('does not fire the import started event when there are no steps', function () {
    Event::fake([ImportStarted::class]);

    new ImportPipeline([], $this->importPlan, 'run-id')->handle();

    Event::assertNotDispatched(ImportStarted::class);
});

it('fires the step finished event for each step, flagging item and job failures', function () {
    Event::fake([ImportStepFinished::class]);

    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();
    [$firstBatch, $secondBatch] = ($this->pendingBatches)();

    $firstBatch->finallyCallbacks()[0](($this->batchWithFailures)(0));

    Event::assertDispatched(fn (ImportStepFinished $event) => $event->step->uid === 'step-1'
        && $event->importPlan->handle === 'pipelinePlan'
        && $event->runId === 'run-id'
        && $event->hasFailures === false);

    app(ImportRuns::class)->recordItems('run-id', 'step-2', 1, 3, ['failed' => 1]);
    $secondBatch->finallyCallbacks()[0](($this->batchWithFailures)(0));

    Event::assertDispatched(fn (ImportStepFinished $event) => $event->step->uid === 'step-2'
        && $event->hasFailures);

    $firstBatch->finallyCallbacks()[0](($this->batchWithFailures)(1));

    Event::assertDispatched(fn (ImportStepFinished $event) => $event->step->uid === 'step-1'
        && $event->hasFailures);
});

it('fires the step started and chunk events from the first chunk’s import job', function () {
    Event::fake([ImportStepStarted::class, ImportChunkStarted::class, ImportChunkFinished::class]);
    Event::listen(ItemImporting::class, function (ItemImporting $event) {
        $event->isValid = false;
    });

    ($this->runJob)();

    Event::assertDispatched(fn (ImportStepStarted $event) => $event->step->uid === 'step-1'
        && $event->importPlan === $this->importPlan
        && $event->runId === 'run-id');
    Event::assertDispatched(fn (ImportChunkStarted $event) => $event->step->uid === 'step-1'
        && $event->offset === 0
        && $event->limit === 100);
    Event::assertDispatched(fn (ImportChunkFinished $event) => $event->offset === 0
        && $event->count === 3
        && $event->hasFailures === false);
});

it('fires only the chunk events from a later chunk’s import job', function () {
    Event::fake([ImportStepStarted::class, ImportChunkStarted::class, ImportChunkFinished::class]);
    Event::listen(ItemImporting::class, function (ItemImporting $event) {
        $event->isValid = false;
    });

    ($this->runJob)(1);

    Event::assertNotDispatched(ImportStepStarted::class);
    Event::assertDispatched(fn (ImportChunkStarted $event) => $event->offset === 1);
    Event::assertDispatched(fn (ImportChunkFinished $event) => $event->offset === 1
        && $event->count === 2);
});

it('queues every step batch on the configured queue', function () {
    Cms::config()->queue->name('craft');

    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();

    Bus::assertChained([
        Bus::chainedBatch(fn (PendingBatch $batch) => $batch->queue() === 'craft'),
        Bus::chainedBatch(fn (PendingBatch $batch) => $batch->queue() === 'craft'),
        FinishImport::class,
    ]);
});

it('keeps importing the chunk’s other items when one throws an error', function () {
    Event::fake([ImportChunkFinished::class]);
    $importedTitles = [];
    Event::listen(ItemImporting::class, function (ItemImporting $event) use (&$importedTitles) {
        $importedTitles[] = $event->data['title'];

        if (count($importedTitles) === 1) {
            throw new Error('Item failed.');
        }

        $event->isValid = false;
    });

    ($this->runJob)();

    expect($importedTitles)->toBe(['first file entry', 'second file entry', 'third file entry']);
    Event::assertDispatched(fn (ImportChunkFinished $event) => $event->count === 3 && $event->hasFailures);
});

it('stops importing and doesn’t queue the next chunk once the job is canceled', function () {
    Event::fake([ItemImporting::class]);
    $this->importPlan->steps[0]->batchSize(1);
    $queueJob = Mockery::mock(QueueJob::class);
    $queueJob->allows(['uuid' => 'canceled-job-uuid', 'getConnectionName' => 'database']);

    [$job, $batch] = new ImportJob($this->importPlan, 'step-1', 'run-id')->withFakeBatch();
    $job->setJob($queueJob);
    $job->handle();

    Event::assertNotDispatched(ItemImporting::class);
    expect($batch->added)->toBeEmpty();
});

it('imports a step’s later chunks from the import disk rather than the source', function () {
    Storage::fake(Cms::config()->getImportDisk());
    $this->importPlan->steps[0]->batchSize(2);
    $importedTitles = [];
    Event::listen(ItemImporting::class, function (ItemImporting $event) use (&$importedTitles) {
        $importedTitles[] = $event->data['title'];
        $event->isValid = false;
    });

    [$job, $batch] = new ImportJob($this->importPlan, 'step-1', 'run-id')->withFakeBatch();
    $job->handle();
    $this->importPlan->steps[0]->source('tests/Fixtures/Import/missing.json');

    expect($batch->added)->toHaveCount(1);

    [$nextJob, $nextBatch] = $batch->added[0]->withFakeBatch();
    $nextJob->handle();

    expect($importedTitles)->toBe(['first file entry', 'second file entry', 'third file entry'])
        ->and($nextBatch->added)->toBeEmpty();

    new FinishImport($this->importPlan, 'run-id')->handle();

    Storage::disk(Cms::config()->getImportDisk())->assertMissing(FinishImport::spoolPath('run-id'));
});

it('reads a later chunk that starts partway through a stored piece', function () {
    Storage::fake(Cms::config()->getImportDisk());
    $this->importPlan->steps[0]->batchSize(2);
    $importedTitles = [];
    Event::listen(ItemImporting::class, function (ItemImporting $event) use (&$importedTitles) {
        $importedTitles[] = $event->data['title'];
        $event->isValid = false;
    });
    ($this->runJob)();
    $importedTitles = [];

    [$job] = new ImportJob($this->importPlan, 'step-1', 'run-id', 1, 3)->withFakeBatch();
    $job->handle();

    expect($importedTitles)->toBe(['second file entry', 'third file entry']);
});

it('deletes a step’s stored items once its batch has finished', function () {
    Storage::fake(Cms::config()->getImportDisk());
    $disk = Storage::disk(Cms::config()->getImportDisk());
    $disk->put(ImportJob::spoolPath('run-id', 'step-1').'/0.json', '[]');
    $disk->put(ImportJob::spoolPath('run-id', 'step-2').'/0.json', '[]');

    new ImportPipeline([($this->step)('step-1'), ($this->step)('step-2')], $this->importPlan, 'run-id')->handle();
    [$firstBatch] = ($this->pendingBatches)();

    $firstBatch->finallyCallbacks()[0](($this->batchWithFailures)(0));

    $disk->assertMissing(ImportJob::spoolPath('run-id', 'step-1').'/0.json');
    $disk->assertExists(ImportJob::spoolPath('run-id', 'step-2').'/0.json');
});
