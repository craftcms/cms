<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Middleware\HandleInertiaRequests;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Queue\Models\JobProgress as JobProgressModel;
use CraftCms\Cms\Support\DateTimeHelper;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeTime;

beforeEach(function (): void {
    $this->service = app(JobProgress::class);
});

it('checks reserved and pending job presence without hydrating the backlog', function (): void {
    expect($this->service->hasReservedJobs())->toBeFalse()
        ->and($this->service->hasPendingJobs())->toBeFalse();

    $this->service->queued('pending-one', 'First pending job');
    $this->service->queued('pending-two', 'Second pending job');
    $this->service->processing('reserved-one');
    $this->service->processing('reserved-two');

    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.JobProgressModel::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    expect($this->service->hasReservedJobs())->toBeTrue()
        ->and($this->service->hasPendingJobs())->toBeTrue()
        ->and($retrieved)->toBe(0);
});

it('does not count jobs reserved for longer than any connection\'s retry_after', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 600);
    config()->set('queue.connections.sqs', ['driver' => 'sqs', 'retry_after' => 960]);

    $this->service->processing('reserved-job');
    expect($this->service->hasReservedJobs())->toBeTrue();

    $this->travel(959)->seconds();
    expect($this->service->hasReservedJobs())->toBeTrue();

    $this->travel(2)->seconds();
    expect($this->service->hasReservedJobs())->toBeFalse();

    $this->service->setProgress('reserved-job', 'Still running', 50);
    expect($this->service->hasReservedJobs())->toBeTrue();
});

it('shares queue status while loading only the displayed job', function (): void {
    $this->service->queued('pending-one', 'First pending job');
    $this->service->queued('pending-two', 'Second pending job');
    $this->service->processing('reserved-one');
    $this->service->processing('reserved-two');

    $request = Request::create(route('craft.cp.dashboard'));
    $request->setLaravelSession(session()->driver());
    $queue = app(HandleInertiaRequests::class)->share($request)['queue'];
    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.JobProgressModel::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    $state = $queue();
    $status = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

    expect($status['displayedJob'])->not()->toBeNull()
        ->and($status['hasReservedJobs'])->toBeTrue()
        ->and($status['hasWaitingJobs'])->toBeTrue()
        ->and($retrieved)->toBe(1);

    json_encode($state, JSON_THROW_ON_ERROR);

    expect($retrieved)->toBe(1);
});

it('can set and retrieve job progress', function (): void {
    $uid = 'test-job-123';

    $this->service->setProgress($uid, 'Test Job', 50, 'Processing item 5 of 10');

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->toBeInstanceOf(JobProgressModel::class)
        ->uid->toBe($uid)
        ->description->toBe('Test Job')
        ->progress->toBe(50)
        ->label->toBe('Processing item 5 of 10');
});

it('atomically creates and updates existing job progress', function (): void {
    $uid = 'test-job-456';

    DB::enableQueryLog();

    $this->service->setProgress($uid, 'Test Job', 25, 'Starting');
    $creationQueries = DB::getQueryLog();

    DB::flushQueryLog();

    $this->service->setProgress($uid, 'Test Job Updated', 75, 'Almost done');
    $updateQueries = DB::getQueryLog();

    DB::disableQueryLog();

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->description->toBe('Test Job Updated')
        ->progress->toBe(75)
        ->label->toBe('Almost done');

    $count = DB::table(Table::JOBPROGRESS)->where('uid', $uid)->count();

    expect($creationQueries)->toHaveCount(1)
        ->and($updateQueries)->toHaveCount(1)
        ->and($count)->toBe(1);

    $cancel = true;
    DB::beforeExecuting(function (string $sql) use ($uid, &$cancel): void {
        if ($cancel && str_starts_with($sql, 'insert')) {
            $cancel = false;
            $this->service->cancel($uid);
        }
    });
    $this->service->setProgress($uid, 'Racing update', 99);

    expect($this->service->exists($uid))->toBeFalse()
        ->and(JobProgressModel::find($uid)?->status)->toBe(JobStatus::Cancelled);
});

it('does not leak a transaction when persistence fails', function (): void {
    $transactionLevel = DB::transactionLevel();
    $fail = true;

    DB::beforeExecuting(function () use (&$fail): void {
        if (! $fail) {
            return;
        }

        $fail = false;

        throw new RuntimeException('Job progress persistence failed.');
    });

    expect(fn () => $this->service->setProgress('failed-write', 'Failed write', 50))
        ->toThrow(RuntimeException::class);

    expect(DB::transactionLevel())->toBe($transactionLevel)
        ->and($this->service->getProgress('failed-write'))->toBeNull();
});

it('returns null for non-existent job', function (): void {
    $progress = $this->service->getProgress('non-existent-job');

    expect($progress)->toBeNull();
});

it('can get all active jobs', function (): void {
    $this->service->setProgress('job-1', 'First Job', 10);
    $this->service->setProgress('job-2', 'Second Job', 50);
    $this->service->setProgress('job-3', 'Third Job', 90);

    $active = $this->service->getActive();

    expect($active)
        ->toHaveCount(3)
        ->pluck('uid')->toContain('job-1', 'job-2', 'job-3');
});

it('returns empty collection when no active jobs', function (): void {
    $active = $this->service->getActive();

    expect($active)->toBeEmpty();
});

it('can delete a job progress entry', function (): void {
    $uid = 'job-to-delete';

    $this->service->setProgress($uid, 'Deletable Job', 50);
    expect($this->service->getProgress($uid))->not->toBeNull();

    $this->service->delete($uid);

    expect($this->service->getProgress($uid))->toBeNull();
});

it('can clear all job progress entries', function (): void {
    $this->service->setProgress('job-a', 'Job A', 10);
    $this->service->setProgress('job-b', 'Job B', 20);
    $this->service->setProgress('job-c', 'Job C', 30);

    expect($this->service->getActive())->toHaveCount(3);

    $this->service->clear();

    expect($this->service->getActive())->toBeEmpty();
});

it('clears the Laravel queue when clearing all job progress', function (): void {
    Cms::config()->queue->name = 'test-queue';
    Cms::config()->queue->lowPriorityName = 'test-low-prio-queue';

    // Create a mock queue connection that implements ClearableQueue
    $queueConnection = Mockery::mock(QueueContract::class, ClearableQueue::class);

    $queueConnection->shouldReceive('clear')->once()->with('test-queue');
    $queueConnection->shouldReceive('clear')->once()->with('test-low-prio-queue');

    Queue::shouldReceive('connection')->once()->andReturn($queueConnection);

    // Add some job progress entries
    $this->service->setProgress('job-a', 'Job A', 10);
    $this->service->setProgress('job-b', 'Job B', 20);

    expect($this->service->getActive())->toHaveCount(2);

    // Clear should remove job progress entries and call clear on the queue
    $this->service->clear();

    expect($this->service->getActive())->toBeEmpty();
});

it('handles progress labels with null value', function (): void {
    $uid = 'no-label-job';

    $this->service->setProgress($uid, 'No Label Job', 60, null);

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->progress->toBe(60)
        ->label->toBeNull();
});

it('orders active jobs by creation date', function (): void {
    // Create jobs with slight delay to ensure ordering
    $this->service->setProgress('first', 'First', 10);
    $this->service->setProgress('second', 'Second', 20);
    $this->service->setProgress('third', 'Third', 30);

    $active = $this->service->getActive();

    expect($active->first()->uid)->toBe('first');
    expect($active->last()->uid)->toBe('third');
});

it('can track a queued job with pending status', function (): void {
    $uid = 'queued-job-123';

    $this->service->queued($uid, 'Pending Job');

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->status->toBe(JobStatus::Pending)
        ->description->toBe('Pending Job')
        ->progress->toBe(0);
});

it('can track a delayed job with delayed status', function (): void {
    $uid = 'delayed-job-123';

    $this->service->queued($uid, 'Delayed Job', delay: 10);

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->status->toBe(JobStatus::Delayed)
        ->description->toBe('Delayed Job');
});

it('can track a job starting processing with reserved status', function (): void {
    $uid = 'processing-job-123';

    $this->service->processing($uid);

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->status->toBe(JobStatus::Reserved)
        ->progress->toBe(0);
});

it('can track a job completing', function (): void {
    $uid = 'completed-job-123';

    $this->service->queued($uid, 'Job to Complete');
    expect($this->service->getProgress($uid))->not->toBeNull();

    $this->service->completed($uid);

    tap($this->service->getProgress($uid), function ($progress): void {
        expect($progress->dateCompleted)->not->toBeNull();
    });
});

it('can track a failed job with error message', function (): void {
    $uid = 'failed-job-123';
    $errorMessage = 'Something went wrong: Database connection failed';

    $this->service->failed($uid, 'Failed Job', $errorMessage);

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->status->toBe(JobStatus::Failed)
        ->description->toBe('Failed Job')
        ->error->toBe($errorMessage);
});

it('can get jobs by status', function (): void {
    $this->service->queued('pending-1', 'Pending Job 1');
    $this->service->queued('pending-2', 'Pending Job 2');
    $this->service->processing('reserved-1');
    $this->service->failed('failed-1', 'Failed Job', 'Error');

    $pending = $this->service->getByStatus(JobStatus::Pending);
    $reserved = $this->service->getByStatus(JobStatus::Reserved);
    $failed = $this->service->getByStatus(JobStatus::Failed);

    expect($pending)->toHaveCount(2);
    expect($reserved)->toHaveCount(1);
    expect($failed)->toHaveCount(1);
});

it('can get all failed jobs', function (): void {
    $this->service->queued('pending-1', 'Pending Job');
    $this->service->failed('failed-1', 'Failed Job 1', 'Error 1');
    $this->service->failed('failed-2', 'Failed Job 2', 'Error 2');

    $failed = $this->service->getFailed();

    expect($failed)
        ->toHaveCount(2)
        ->pluck('uid')->toContain('failed-1', 'failed-2');
});

it('getActive includes pending delayed reserved and not failed jobs', function (): void {
    $this->service->queued('pending-1', 'Pending Job');
    $this->service->queued('delayed-1', 'Delayed Job', delay: 10);
    $this->service->processing('reserved-1');
    $this->service->failed('failed-1', 'Failed Job', 'Error');

    $active = $this->service->getActive();

    expect($active)
        ->toHaveCount(4)
        ->pluck('uid')->toContain('pending-1', 'delayed-1', 'reserved-1');
});

it('can update job status', function (): void {
    $uid = 'status-update-job';

    $this->service->queued($uid, 'Job');
    expect($this->service->getProgress($uid)->status)->toBe(JobStatus::Pending);

    $this->service->updateStatus($uid, JobStatus::Reserved);

    // Clear cache to force database read
    Cache::forget('craft_job_progress:'.$uid);
    expect($this->service->getProgress($uid)->status)->toBe(JobStatus::Reserved);
});

it('setProgress sets status to reserved', function (): void {
    $uid = 'progress-job';

    $this->service->setProgress($uid, 'Progress Job', 50, 'Halfway');

    $progress = $this->service->getProgress($uid);

    expect($progress)
        ->status->toBe(JobStatus::Reserved)
        ->progress->toBe(50);
});

it('formats job dates for display, with the time zone’s abbreviation', function (): void {
    freezeTime();
    $this->service->failed('failed-1', 'Failed Job', 'Error');

    $job = $this->service->getProgress('failed-1')->toArray();

    expect($job['dateCreated'])->toEndWith(' '.DateTimeHelper::timeZoneAbbreviation(Cms::timezone(), now()))
        ->and($job['dateFailed'])->toBe($job['dateCreated']);
});

it('clearCompleted only removes done status jobs', function (): void {
    $this->service->queued('pending-1', 'Pending Job');
    $this->service->failed('failed-1', 'Failed Job', 'Error');

    // Manually set a job to Done status via database
    DB::table(Table::JOBPROGRESS)->insert([
        'uid' => 'done-1',
        'description' => 'Done Job',
        'status' => JobStatus::Done->value,
        'progress' => 100,
        'dateCreated' => now(),
        'dateUpdated' => now(),
    ]);

    $this->service->clearCompleted();

    expect($this->service->getProgress('pending-1'))->not->toBeNull();
    expect($this->service->getProgress('failed-1'))->not->toBeNull();
    expect(DB::table(Table::JOBPROGRESS)->where('uid', 'done-1')->exists())->toBeFalse();
});

it('keeps cancellation hidden and immune to later writes', function (): void {
    $uid = 'job-to-cancel';
    $this->service->queued($uid, 'Job to Cancel');
    $this->service->cancel($uid);

    $this->service->processing($uid);
    $this->service->setProgress($uid, 'Late progress', 75);
    $this->service->completed($uid);
    $this->service->failed($uid, error: 'Late failure');
    $this->service->updateStatus($uid, JobStatus::Pending);

    expect($this->service->getProgress($uid))->toBeNull()
        ->and($this->service->exists($uid))->toBeFalse()
        ->and($this->service->getTotalJobs())->toBe(0)
        ->and($this->service->getAll())->toBeEmpty()
        ->and($this->service->getJobInfo())->toBeEmpty()
        ->and(JobProgressModel::find($uid))
        ->status->toBe(JobStatus::Cancelled)
        ->description->toBe('Job to Cancel')
        ->progress->toBe(0);

    $this->travel(6)->days();
    expect(new JobProgressModel()->prunable()->where('uid', $uid)->exists())->toBeFalse();

    $this->travel(2)->days();
    expect(new JobProgressModel()->prunable()->where('uid', $uid)->exists())->toBeTrue();

    $this->service->queued($uid, 'Explicit retry');
    expect($this->service->getProgress($uid)?->status)->toBe(JobStatus::Pending);
});

it('ignores worker events that arrive after a job finished', function (string $finish, JobStatus $status): void {
    $uid = "late-events-$finish";
    $this->service->queued($uid, 'Job');
    $this->service->processing($uid);
    $finish === 'completed' ? $this->service->completed($uid) : $this->service->failed($uid, error: 'Boom');

    $this->service->failed($uid, error: 'Late failure');
    $this->service->completed($uid);
    $this->service->processing($uid);
    $this->service->setProgress($uid, 'Late progress', 75);

    expect(JobProgressModel::find($uid)->status)->toBe($status);
})->with([
    'completed' => ['completed', JobStatus::Done],
    'failed' => ['failed', JobStatus::Failed],
]);

it('keeps a cancelled delayed job until a week after its delay ran out', function (): void {
    $this->service->queued('delayed-job', 'Delayed job', delay: 10 * 86400);
    $this->service->cancel('delayed-job');

    $this->travel(16)->days();
    expect(new JobProgressModel()->prunable()->where('uid', 'delayed-job')->exists())->toBeFalse();

    $this->travel(2)->days();
    expect(new JobProgressModel()->prunable()->where('uid', 'delayed-job')->exists())->toBeTrue();
});

it('counts delayed jobs as waiting once their delay has passed', function (): void {
    $this->service->queued('delayed-job', 'Delayed job', delay: 60);
    expect($this->service->hasPendingJobs())->toBeFalse();

    $this->travel(61)->seconds();
    expect($this->service->hasPendingJobs())->toBeTrue();
});

it('displays jobs queued without a delay', function (): void {
    $this->service->queued('no-delay-job', 'Job', delay: 0);

    expect($this->service->getDisplayedJob()?->uid)->toBe('no-delay-job');
});

it('can check if a job exists', function (): void {
    $uid = 'existing-job';

    $this->service->queued($uid, 'Existing Job');

    expect($this->service->exists($uid))->toBeTrue();
    expect($this->service->exists('non-existent-job'))->toBeFalse();
});

it('returns false for exists when job was cancelled', function (): void {
    $uid = 'cancelled-job';

    $this->service->queued($uid, 'Job to Cancel');
    expect($this->service->exists($uid))->toBeTrue();

    $this->service->cancel($uid);
    expect($this->service->exists($uid))->toBeFalse();
});

test('getJobInfo returns sorted job info', function (): void {
    freezeTime();

    // Failed jobs go last
    $this->service->queued('failed', 'Failed job');
    $this->service->failed('failed');

    // Delayed jobs are third and sorted by their delay
    $this->service->queued('delayed-1', 'Delayed job 1', delay: 10);
    $this->service->queued('delayed-2', 'Delayed job 2', delay: 5);

    // Pending jobs are second
    $this->service->queued('pending', 'Pending job');

    // Reserved jobs are first
    $this->service->queued('processing', 'Processing job');
    $this->service->processing('processing');

    $this->service->queued('completed', 'Completed job');
    $this->service->completed('completed');

    expect($this->service->getJobInfo()->pluck('uid')->toArray())->toBe([
        'processing',
        'pending',
        'delayed-1',
        'delayed-2',
        'failed',
    ]);
});
