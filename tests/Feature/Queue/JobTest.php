<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Job;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\Middleware\ShouldRun;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Queue;

it('sets queue name from config', function (): void {
    Cms::config()->queue->name = 'foo';

    $job = new class extends Job
    {
        public function handle(): void {}
    };

    expect($job->queue)->toBe(Cms::config()->queue->name);
});

it('can set a custom timeout', function (): void {
    $job = new class extends Job
    {
        public int $timeout = 600;

        public function handle(): void {}
    };

    expect($job->timeout)->toBe(600);
});

it('returns class name as default description', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}
    };

    expect($job->getDescription())->toContain('Queue\\Job@anonymous');
});

it('returns custom description when set', function (): void {
    $job = new class extends Job
    {
        protected ?string $description = 'My Custom Job';

        public function handle(): void {}
    };

    expect($job->getDescription())->toBe('My Custom Job');
});

it('can override defaultDescription method', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}

        protected function defaultDescription(): string
        {
            return 'Custom Default Description';
        }
    };

    expect($job->getDescription())->toBe('Custom Default Description');
});

it('custom description takes precedence over defaultDescription', function (): void {
    $job = new class extends Job
    {
        protected ?string $description = 'Explicit Description';

        public function handle(): void {}

        protected function defaultDescription(): string
        {
            return 'Default Description';
        }
    };

    expect($job->getDescription())->toBe('Explicit Description');
});

it('can be dispatched to the queue', function (): void {
    Queue::fake();

    $job = new class extends Job
    {
        public function handle(): void {}
    };

    dispatch($job);

    Queue::assertPushed($job::class);
});

it('can be dispatched with delay', function (): void {
    Queue::fake();

    $job = new class extends Job
    {
        public function handle(): void {}
    };

    dispatch($job)->delay(60);

    Queue::assertPushed($job::class, fn ($pushedJob, $queue, $delay) => $delay !== null);
});

it('returns middleware array with CheckShouldRun', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}
    };

    $middleware = $job->middleware();

    expect($middleware)->toBeArray()
        ->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(ShouldRun::class);
});

it('requires a progress entry to continue a tracked worker job', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}
    };

    $workerJob = Mockery::mock(QueueJob::class);
    $workerJob->allows(['uuid' => 'test-job-uuid', 'getQueue' => 'default']);
    $job->setJob($workerJob);

    expect($job->shouldStillRun())->toBeFalse();

    app(JobProgress::class)->queued('test-job-uuid', 'Test Job');
    expect($job->shouldStillRun())->toBeTrue();
});

it('returns true from shouldStillRun when no uuid available', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}
    };

    // No job property set, so uuid() will return null
    expect($job->shouldStillRun())->toBeTrue();
});

it('returns true from shouldStillRun for sync jobs without progress', function (): void {
    $job = new class extends Job
    {
        public function handle(): void {}
    };

    $job->setJob(new SyncJob(app(), '{"uuid":"sync-job-uuid"}', 'sync', 'default'));

    expect($job->shouldStillRun())->toBeTrue();
});
