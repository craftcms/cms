<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\ProjectConfig\ConfigStorage;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\QueueServiceProvider;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\PHP;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

it('keeps retry windows safely above Craft job timeouts', function (): void {
    config()->set('queue.connections', [
        'database' => ['driver' => 'database', 'retry_after' => 90],
        'redis' => ['driver' => 'redis', 'retry_after' => 600],
        'sqs' => ['driver' => 'sqs'],
    ]);

    app()->register(QueueServiceProvider::class, force: true);

    expect(config('queue.connections.database.retry_after'))->toBe(360)
        ->and(config('queue.connections.redis.retry_after'))->toBe(600)
        ->and(config('queue.connections.sqs'))->not->toHaveKey('retry_after');
});

it('closes idle database connections when queue:listen starts', function (string $command, bool $closes): void {
    config()->set('database.connections.idle', config('database.connections.'.config('database.default')));
    DB::connection('idle')->select('select 1');
    DB::connection()->select('select 1');

    Event::dispatch(new CommandStarting($command, new ArrayInput([]), new NullOutput));

    expect(DB::connection('idle')->getRawPdo() === null)->toBe($closes)
        // RefreshDatabase holds a transaction open on the default connection
        ->and(DB::connection()->getRawPdo())->not->toBeNull();
})->with([
    'queue:listen' => ['queue:listen', true],
    'queue:work' => ['queue:work', false],
]);

it('registers JobProgressService as singleton', function (): void {
    $service1 = app(JobProgress::class);
    $service2 = app(JobProgress::class);

    expect($service1)->toBeInstanceOf(JobProgress::class)
        ->and($service1)->toBe($service2);
});

it('is registered in the application', function (): void {
    $providers = collect(app()->getLoadedProviders())
        ->keys()
        ->all();

    expect($providers)->toContain(QueueServiceProvider::class);
});

it('tracks failed jobs with error message', function (): void {
    $progressService = app(JobProgress::class);
    $uid = 'test-cleanup-failed';

    $progressService->setProgress($uid, 'Test Job', 50);

    expect($progressService->getProgress($uid))->not->toBeNull();

    $mockJob = new readonly class($uid)
    {
        public function __construct(private string $uid) {}

        public function payload(): array
        {
            return ['uuid' => $this->uid];
        }

        public function getQueue(): string
        {
            return Cms::config()->queue->name;
        }
    };

    Event::dispatch(new JobFailed('sync', $mockJob, new Exception('Test failure')));

    // Failed jobs are kept for display in QueueManager
    $progress = $progressService->getProgress($uid);
    expect($progress)
        ->not->toBeNull()
        ->status->toBe(JobStatus::Failed)
        ->error->toBe('Test failure');
});

it('runs jobs on both queues and records progress only on the tracked queue', function (string $connection, string $tracked): void {
    Cms::config()->queue(['name' => 'urgent', 'lowPriorityName' => 'low', 'trackedNames' => [$tracked]]);
    $progress = app(JobProgress::class);

    SyncProgressJob::$handled = [];
    dispatch(new SyncProgressJob)->onConnection($connection);
    dispatch(new SyncProgressJob)->onConnection($connection)->onQueue('low');

    if ($connection === 'database') {
        expect($progress->getAll()->sole()->status)->toBe(JobStatus::Pending);
        foreach (['urgent', 'low'] as $queue) {
            Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true]);
        }
    }

    expect(array_keys(SyncProgressJob::$handled))->toBe(['urgent', 'low']);
    $record = $progress->getProgress(SyncProgressJob::$handled[$tracked]);
    expect($record->status)->toBe(JobStatus::Done)
        ->and($record->progress)->toBe(100)
        ->and($progress->getTotalJobs())->toBe(1);
})->with(['database', 'sync'])->with(['low', 'urgent']);

it('tracks the queue passed directly to the sync connection', function (): void {
    Cms::config()->queue(['name' => 'urgent', 'trackedNames' => ['low']]);

    app(QueueManager::class)->connection('sync')->pushOn('low', new SyncProgressJob);

    expect(app(JobProgress::class)->getAll()->sole()->status)->toBe(JobStatus::Done);
});

it('handles jobs without uuid method gracefully', function (): void {
    $progressService = app(JobProgress::class);
    $uid = 'test-no-uuid';

    $progressService->setProgress($uid, 'Test Job', 50);

    $mockJob = new class
    {
        public function getQueue(): string
        {
            return Cms::config()->queue->name;
        }

        public function payload(): array
        {
            return [];
        }
    };

    Event::dispatch(new JobProcessed('sync', $mockJob));

    expect($progressService->getProgress($uid))->not->toBeNull();
});

it('handles jobs with null uuid gracefully', function (): void {
    $progressService = app(JobProgress::class);
    $uid = 'test-null-uuid';

    $progressService->setProgress($uid, 'Test Job', 50);

    $mockJob = new class
    {
        public function payload(): array
        {
            return ['uuid' => null];
        }

        public function getQueue(): string
        {
            return Cms::config()->queue->name;
        }
    };

    Event::dispatch(new JobProcessed('sync', $mockJob));

    expect($progressService->getProgress($uid))->not->toBeNull();
});

it('listens for JobProcessed events', function (): void {
    $listeners = Event::getListeners(JobProcessed::class);

    expect($listeners)->not->toBeEmpty();
});

it('listens for JobFailed events', function (): void {
    $listeners = Event::getListeners(JobFailed::class);

    expect($listeners)->not->toBeEmpty();
});

it('does not track jobs on non-tracked queues', function (): void {
    $progressService = app(JobProgress::class);
    $uid = 'test-non-tracked-queue';

    // Manually set progress to simulate a job that was tracked
    $progressService->setProgress($uid, 'Test Job', 50);

    expect($progressService->getProgress($uid))->not->toBeNull();

    // Create a mock job on the 'default' queue (not tracked by default)
    $mockJob = new readonly class($uid)
    {
        public function __construct(private string $uid) {}

        public function uuid(): string
        {
            return $this->uid;
        }

        public function getQueue(): string
        {
            return 'non-tracked';
        }
    };

    // Dispatch event - should not clean up because queue is not tracked
    Event::dispatch(new JobProcessed('sync', $mockJob));

    // Progress should still exist because the queue is not tracked
    expect($progressService->getProgress($uid))->not->toBeNull();
});

class SyncProgressJob extends Job
{
    public static array $handled = [];

    public function handle(): void
    {
        self::$handled[$this->queue] = $this->job->uuid();
        $this->setProgress(25);
    }
}

it('runs each worker job with the project config saved since the last one, including its own changes', function (): void {
    ProjectConfig::get('system.name');
    DB::table('projectconfig')->where('path', 'system.name')->update(['value' => Json::encode('Renamed elsewhere')]);
    app(ConfigStorage::class)->invalidate();
    ProjectConfigJob::$seenNames = [];
    dispatch(new ProjectConfigJob('Renamed by a job'))->onConnection('database');
    dispatch(new ProjectConfigJob)->onConnection('database');

    // The test process can use more than the worker's default 128 MB, which would stop it after the first job.
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--stop-when-empty' => true, '--memory' => PHP_INT_MAX]);

    expect(ProjectConfigJob::$seenNames)->toBe(['Renamed elsewhere', 'Renamed by a job']);
});

it('keeps project config changes the worker made before its first job', function (): void {
    ProjectConfig::set('system.name', 'Renamed while booting');
    ProjectConfigJob::$seenNames = [];
    dispatch(new ProjectConfigJob)->onConnection('database');

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);

    expect(ProjectConfigJob::$seenNames)->toBe(['Renamed while booting'])
        ->and(DB::table('projectconfig')->where('path', 'system.name')->value('value'))->toBe(Json::encode('Renamed while booting'));
});

it('saves the project config changes a worker job made as soon as it finishes', function (bool $throws): void {
    $storedNames = [];
    Event::listen([JobProcessed::class, JobExceptionOccurred::class], function () use (&$storedNames): void {
        $storedNames[] = DB::table('projectconfig')->where('path', 'system.name')->value('value');
    });
    dispatch(new ProjectConfigJob('Renamed by a job', $throws))->onConnection('database');

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);

    expect($storedNames)->toBe([Json::encode('Renamed by a job')]);
})->with(['when it succeeds' => false, 'when it throws' => true]);

it('runs worker jobs with the memory limit the worker started with', function (): void {
    // Records the starting limits, as an earlier Octane request or stdio MCP request would
    app(PrepareCraftForNextOperation::class)->restoreIniSettings();
    $memoryLimit = ini_get('memory_limit');
    $workerMemoryLimit = PHP::sizeToBytes($memoryLimit) === 5 * 1024 ** 3 ? '6G' : '5G';
    ini_set('memory_limit', $workerMemoryLimit);

    try {
        dispatch(fn () => Cache::put('jobMemoryLimit', ini_get('memory_limit')))
            ->onConnection('database')
            ->onQueue(Cms::config()->queue->name);

        Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);
    } finally {
        ini_set('memory_limit', $memoryLimit);
    }

    expect(Cache::get('jobMemoryLimit'))->toBe($workerMemoryLimit);
});

class ProjectConfigJob extends Job
{
    public static array $seenNames = [];

    public function __construct(
        private readonly ?string $newName = null,
        private readonly bool $throws = false,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        self::$seenNames[] = ProjectConfig::get('system.name');

        if ($this->newName !== null) {
            ProjectConfig::set('system.name', $this->newName);
        }

        if ($this->throws) {
            throw new RuntimeException('Failed after changing the project config');
        }
    }
}

it('does not run cancelled jobs when the worker reserves them', function (): void {
    $queue = app(QueueManager::class)->connection('database');
    $queue->push(new SyncProgressJob, queue: Cms::config()->queue->name);
    $uid = app(JobProgress::class)->getAll()->sole()->uid;
    app(JobProgress::class)->cancel($uid);
    SyncProgressJob::$handled = [];

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);

    expect(SyncProgressJob::$handled)->toBeEmpty()
        ->and($queue->size(Cms::config()->queue->name))->toBe(0)
        ->and(app(JobProgress::class)->exists($uid))->toBeFalse()
        ->and(app(JobProgress::class)->getByStatus(JobStatus::Cancelled))->toHaveCount(1);
});
