<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Controllers\QueueController;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities;
use Illuminate\Foundation\Application;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
});

function terminatingCallbacks(): array
{
    $property = new ReflectionProperty(Application::class, 'terminatingCallbacks');

    return $property->getValue(app());
}

it('runs the queue anonymously through the site action route', function (): void {
    Cms::config()->queue->runAutomatically(false);
    Auth::logout();

    get(action_url('queue/run'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('does not run the queue when automatic queue running is disabled', function (): void {
    Cms::config()->queue->runAutomatically(false);

    Artisan::shouldReceive('call')->never();

    $callbackCount = count(terminatingCallbacks());

    post(action([QueueController::class, 'run']))
        ->assertOk()
        ->assertContent('');

    expect(terminatingCallbacks())->toHaveCount($callbackCount);
});

it('does not run the queue when a job is reserved', function (): void {
    Cms::config()->queue->runAutomatically(true);

    app(JobProgress::class)->processing('reserved-job');
    Artisan::shouldReceive('call')->never();

    $callbackCount = count(terminatingCallbacks());

    post(action([QueueController::class, 'run']))
        ->assertOk()
        ->assertContent('');

    expect(terminatingCallbacks())->toHaveCount($callbackCount);
});

it('does not run the queue when there are no pending jobs', function (): void {
    Cms::config()->queue->runAutomatically(true);

    Artisan::shouldReceive('call')->never();

    $callbackCount = count(terminatingCallbacks());

    post(action([QueueController::class, 'run']))
        ->assertOk()
        ->assertContent('');

    expect(terminatingCallbacks())->toHaveCount($callbackCount);
});

it('runs one queued job after the response terminates', function (): void {
    Cms::config()
        ->queue(['runAutomatically' => true, 'name' => 'high', 'lowPriorityName' => 'low'])
        ->phpMaxMemoryLimit('512M');

    app(JobProgress::class)->queued('pending-job', 'Pending Job');
    Artisan::shouldReceive('call')->once()->with('queue:work', [
        '--queue' => 'high,low',
        '--memory' => '512M',
        '--once' => true,
    ])->andReturn(0);

    $callbackCount = count(terminatingCallbacks());

    post(action([QueueController::class, 'run']))
        ->assertOk()
        ->assertContent('');

    expect(terminatingCallbacks())->toHaveCount($callbackCount + 1);
});

it('does not run the queue during maintenance mode', function (): void {
    Cms::config()->queue->runAutomatically(true);
    app(JobProgress::class)->queued('pending-job', 'Pending Job');
    app()->maintenanceMode()->activate([]);
    Artisan::shouldReceive('call')->never();

    post(cp_url(Cms::config()->routing->actionTrigger.'/queue/run'))
        ->assertOk()
        ->assertContent('');

    app()->terminate();

    expect(app(JobProgress::class)->getProgress('pending-job')?->status)->toBe(JobStatus::Pending);
});

it('deduplicates queue names and falls back to the default memory limit', function (): void {
    Cms::config()
        ->queue(['runAutomatically' => true, 'name' => 'default', 'lowPriorityName' => 'default'])
        ->phpMaxMemoryLimit('');

    app(JobProgress::class)->queued('pending-job', 'Pending Job');
    Artisan::shouldReceive('call')->once()->with('queue:work', [
        '--queue' => 'default',
        '--memory' => '1536M',
        '--once' => true,
    ])->andReturn(0);

    post(action([QueueController::class, 'run']))->assertOk();
});

it('returns total jobs and job info without a limit', function (): void {
    app(JobProgress::class)->queued('job-1', 'First Job');
    app(JobProgress::class)->queued('job-2', 'Second Job');

    getJson(action([QueueController::class, 'jobInfo']))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('total', 2)
        ->assertJsonCount(2, 'jobs')
        ->assertJsonPath('jobs.0.uid', 'job-1')
        ->assertJsonPath('jobs.1.uid', 'job-2');
});

it('does not require Queue Manager utility access for job info', function (): void {
    $utilities = Mockery::mock(Utilities::class);
    $utilities->shouldNotReceive('checkAuthorization');
    app()->instance(Utilities::class, $utilities);

    getJson(action([QueueController::class, 'jobInfo']))->assertOk();
});

it('requires authentication for job info', function (): void {
    Auth::logout();

    getJson(action([QueueController::class, 'jobInfo']))->assertUnauthorized();
});

it('passes the requested limit to job info', function (): void {
    app(JobProgress::class)->queued('job-1', 'First Job');
    app(JobProgress::class)->queued('job-2', 'Second Job');
    app(JobProgress::class)->queued('job-3', 'Third Job');

    getJson(action([QueueController::class, 'jobInfo'], ['limit' => '1']))
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonCount(1, 'jobs')
        ->assertJsonPath('jobs.0.uid', 'job-1');
});

it('treats a zero job info limit as unlimited', function (): void {
    app(JobProgress::class)->queued('job-1', 'First Job');
    app(JobProgress::class)->queued('job-2', 'Second Job');

    getJson(action([QueueController::class, 'jobInfo'], ['limit' => '0']))
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonCount(2, 'jobs');
});

it('pages through the Queue Manager’s jobs', function (): void {
    app(JobProgress::class)->queued('job-1', 'First Job');
    app(JobProgress::class)->queued('job-2', 'Second Job');
    app(JobProgress::class)->queued('job-3', 'Third Job');

    postJson(action([QueueController::class, 'jobs']), ['page' => 2, 'per_page' => 2])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uid', 'job-3')
        ->assertJsonPath('pagination.total', 3)
        ->assertJsonPath('pagination.current_page', 2)
        ->assertJsonPath('pagination.last_page', 2);
});

it('requires Queue Manager utility access to page through jobs', function (): void {
    $utilities = Mockery::mock(Utilities::class);
    $utilities->shouldReceive('checkAuthorization')->with(Utilities\QueueManager::class)->andReturnFalse();
    app()->instance(Utilities::class, $utilities);

    postJson(action([QueueController::class, 'jobs']))->assertForbidden();
});

it('cancels a job', function (): void {
    app(JobProgress::class)->queued('job-1', 'Pending Job');

    postJson(action([QueueController::class, 'cancel'], ['job-1']))
        ->assertJsonPath('message', 'Job released.');

    expect(app(JobProgress::class)->getProgress('job-1'))->toBeNull();
});

it('leaves a released job’s page for the Queue Manager', function (): void {
    app(JobProgress::class)->queued('job-1', 'Pending Job');
    $queueManager = route('craft.cp.utilities.show', ['id' => 'queue-manager']);

    from("$queueManager/job-1")
        ->post(action([QueueController::class, 'cancel'], ['job-1']))
        ->assertRedirect($queueManager);
});

it('cancels all jobs', function (): void {
    app(JobProgress::class)->queued('job-1', 'First Job');
    app(JobProgress::class)->queued('job-2', 'Second Job');

    post(action([QueueController::class, 'cancelAll']))
        ->assertRedirectBack();

    app(JobProgress::class)->processing('job-1');
    app(JobProgress::class)->completed('job-2');

    expect(app(JobProgress::class)->getTotalJobs())->toBe(0);
});

function failQueueJob(): string
{
    $queue = app(QueueManager::class)->connection('database');
    $name = Cms::config()->queue->name;
    $queue->push(new FindAndReplace('missing', 'replacement'), queue: $name);
    $job = $queue->pop($name);
    $error = new RuntimeException('Failed');
    $job->fail($error);
    app('queue.failer')->log('database', $name, $job->getRawBody(), $error);

    return $job->uuid();
}

it('does not retry a released job when retrying all failed jobs', function (): void {
    Cms::config()->queue->runAutomatically(false);
    $released = failQueueJob();
    $remaining = failQueueJob();
    $progress = app(JobProgress::class);

    post(action([QueueController::class, 'cancel'], [$released]))->assertRedirect();
    expect($progress->getFailed()->sole()->uid)->toBe($remaining);

    post(action([QueueController::class, 'retryAll']))->assertRedirectBack();

    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => Cms::config()->queue->name,
        '--stop-when-empty' => true,
        '--sleep' => 0,
    ]);

    expect($progress->getProgress($remaining)?->status)->toBe(JobStatus::Done)
        ->and($progress->getProgress($released))->toBeNull();
});

it('releases failed jobs when cancelling all jobs', function (): void {
    Cms::config()->queue->runAutomatically(false);
    failQueueJob();

    post(action([QueueController::class, 'cancelAll']))
        ->assertRedirectBack();

    expect(app(JobProgress::class)->getTotalJobs())->toBe(0)
        ->and(app('queue.failer')->ids(Cms::config()->queue->name))->toBeEmpty();
});

it('explicitly reactivates retried jobs with the same UID', function (string $method): void {
    Cms::config()->queue->runAutomatically(false);
    $uid = failQueueJob();
    app(JobProgress::class)->cancel($uid);

    post(action([QueueController::class, $method], $method === 'retry' ? [$uid] : []))
        ->assertRedirectBack();

    expect(app(JobProgress::class)->getProgress($uid)?->status)->toBe(JobStatus::Pending);

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Cms::config()->queue->name, '--once' => true]);
    expect(app(JobProgress::class)->getProgress($uid)?->status)->toBe(JobStatus::Done);
})->with(['retry', 'retryAll']);

it('retries all jobs and returns the queue runner response', function (): void {
    Cms::config()->queue->runAutomatically(false);

    Artisan::shouldReceive('call')->once()->with('queue:retry', [
        'id' => 'all',
    ])->andReturn(0);

    post(action([QueueController::class, 'retryAll']))
        ->assertRedirectBack();
});
