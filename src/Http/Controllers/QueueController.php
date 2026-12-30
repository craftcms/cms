<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Http\Requests\TableRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\JobProgress;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Utility\Utilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\maxPowerCaptain;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class QueueController
{
    use RespondsWithFlash;

    public function __construct(
        private JobProgress $jobProgress,
        private Request $request,
        private Utilities $utilities,
    ) {}

    public function run(): Response
    {
        // Every call must reach this action to start pending jobs.
        $response = ResponseHeaders::preventCaching(response()->make());

        if (app()->isDownForMaintenance() || ! Cms::config()->queue->runAutomatically) {
            return $response;
        }

        if ($this->jobProgress->hasReservedJobs() || ! $this->jobProgress->hasPendingJobs()) {
            return $response;
        }

        app()->terminating(function (): void {
            maxPowerCaptain();

            Artisan::call('queue:work', [
                '--queue' => collect([Cms::config()->queue->name, Cms::config()->queue->lowPriorityName])
                    ->unique()
                    ->join(','),
                '--memory' => Cms::config()->phpMaxMemoryLimit ?: '1536M',
                '--once' => true,
            ]);
        });

        return $response;
    }

    public function jobInfo(): JsonResponse
    {
        $limit = $this->request->integer('limit') ?: null;

        return ResponseHeaders::preventCaching(new JsonResponse([
            'total' => $this->jobProgress->getTotalJobs(),
            'jobs' => $this->jobProgress->getJobInfo($limit),
        ]));
    }

    /**
     * A page of the Queue Manager's jobs.
     */
    public function jobs(TableRequest $tableRequest): JsonResponse
    {
        if (! $this->utilities->checkAuthorization(Utilities\QueueManager::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        $jobs = $this->jobProgress->jobsQuery()
            ->paginate($tableRequest->limit(), page: $tableRequest->page());

        return new JsonResponse([
            'data' => $jobs->items(),
            'pagination' => Arr::only($jobs->toArray(), [
                'total', 'per_page', 'current_page', 'last_page', 'next_page_url', 'prev_page_url', 'from', 'to',
            ]),
        ]);
    }

    public function cancel(string $id): Response
    {
        if (! $this->utilities->checkAuthorization(Utilities\QueueManager::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        if ($this->jobProgress->getProgress($id)?->status === JobStatus::Failed) {
            app('queue.failer')->forget($id);
        }

        $this->jobProgress->cancel($id);

        // The job's page is gone along with it
        return $this->asSuccess(t('Job released.'), redirect: route('craft.cp.utilities.show', ['id' => Utilities\QueueManager::id()]));
    }

    public function cancelAll(): Response
    {
        if (! $this->utilities->checkAuthorization(Utilities\QueueManager::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        $this->jobProgress->clear();

        return $this->asSuccess(t('All jobs released.'));
    }

    public function retry(string $id): Response
    {
        if (! $this->utilities->checkAuthorization(Utilities\QueueManager::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        $reserved = $this->jobProgress->jobsQuery()->where('uid', $id)->value('status') === JobStatus::Reserved;

        Artisan::call('queue:retry', [
            'id' => $id,
        ]);

        $this->run();

        return $this->asSuccess($reserved ? t('Job restarted.') : t('Job retried.'));
    }

    public function retryAll(): Response
    {
        if (! $this->utilities->checkAuthorization(Utilities\QueueManager::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }

        Artisan::call('queue:retry', [
            'id' => 'all',
        ]);

        $this->run();

        return $this->asSuccess(t('Retrying all failed jobs.'));
    }
}
