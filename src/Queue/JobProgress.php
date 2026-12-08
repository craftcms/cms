<?php

declare(strict_types=1);

namespace CraftCms\Cms\Queue;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Claim;
use CraftCms\Cms\Queue\Enums\JobStatus;
use CraftCms\Cms\Queue\Models\JobProgress as JobProgressModel;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Service for tracking job progress and status.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class JobProgress
{
    public function queued(string $uid, string $description, ?int $delay = null): void
    {
        $status = $delay && $delay > 0 ? JobStatus::Delayed : JobStatus::Pending;

        $this->upsertJob($uid, $status, [
            'progress' => 0,
            'description' => $description,
            'delay' => $status === JobStatus::Delayed ? $delay : null,
            'error' => null,
            'dateFailed' => null,
            'dateCompleted' => null,
            'progressLabel' => null,
        ], restart: true);
    }

    public function processing(string $uid): void
    {
        $this->upsertJob($uid, JobStatus::Reserved, [
            'progress' => 0,
        ]);
    }

    public function completed(string $uid): void
    {
        $this->upsertJob($uid, JobStatus::Done, [
            'progress' => 100,
            'dateCompleted' => now('utc'),
        ]);
    }

    public function failed(string $uid, ?string $description = null, ?string $error = null): void
    {
        $this->upsertJob($uid, JobStatus::Failed, array_filter([
            'progress' => 0,
            'description' => $description,
            'error' => $error,
            'dateFailed' => now('utc'),
        ]));
    }

    public function setProgress(string $uid, string $description, int $progress, ?string $label = null): void
    {
        $this->upsertJob($uid, JobStatus::Reserved, [
            'progress' => $progress,
            'progressLabel' => $label,
            'description' => $description,
        ]);
    }

    public function getProgress(string $uid): ?JobProgressModel
    {
        return JobProgressModel::query()
            ->where('uid', $uid)
            ->where('status', '!=', JobStatus::Cancelled->value)
            ->first();
    }

    public function getTotalJobs(): int
    {
        return JobProgressModel::query()->where('status', '!=', JobStatus::Cancelled->value)->count();
    }

    /**
     * @return Collection<int, JobProgressModel>
     */
    public function getJobInfo(?int $limit = null): Collection
    {
        return self::jobsQuery()
            ->limit($limit)
            ->get();
    }

    /**
     * @return Builder<JobProgressModel>
     */
    public function jobsQuery(): Builder
    {
        $delay = match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => 'GREATEST(?, UNIX_TIMESTAMP(dateCreated) + delay)',
            'pgsql' => 'GREATEST(?, EXTRACT(EPOCH FROM "dateCreated") + delay)',
            'sqlite' => 'MAX(?, CAST(strftime(\'%s\', dateCreated) AS INTEGER) + delay)',
            default => throw new RuntimeException('Unsupported database driver: '.DB::connection()->getDriverName()),
        };

        return JobProgressModel::query()
            // Ignore finished jobs
            ->whereNotIn('status', [JobStatus::Done->value, JobStatus::Cancelled->value])
            // Failed jobs go last
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END DESC', [JobStatus::Failed->value])
            // Reserved jobs go first
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END DESC', [JobStatus::Reserved->value])
            // Pending jobs go second
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END DESC', [JobStatus::Pending->value])
            // Then by now or dateCreated + delay, with furthest delayed jobs first
            ->orderByRaw("$delay DESC", [now()->getTimestamp()])
            // Then by dateCreated
            ->orderBy('dateCreated')
            // Lastly by uid, so jobs created in the same second keep their order from page to page
            ->orderBy('uid');
    }

    /**
     * Gets all active jobs (pending, delayed, or reserved).
     *
     * @return Collection<int, JobProgressModel>
     */
    public function getAll(): Collection
    {
        return JobProgressModel::query()
            ->where('status', '!=', JobStatus::Cancelled->value)
            ->orderBy('dateCreated')
            ->get();
    }

    /**
     * Gets the job to be displayed in the sidebar
     */
    public function getDisplayedJob(): ?JobProgressModel
    {
        return JobProgressModel::query()
            ->orderBy('dateCreated')
            ->whereIn('status', [
                JobStatus::Reserved,
                JobStatus::Failed,
                JobStatus::Pending,
            ])
            ->whereNull('delay')
            ->first();
    }

    /**
     * Gets all active jobs (pending, delayed, or reserved).
     *
     * @return Collection<int, JobProgressModel>
     */
    public function getActive(): Collection
    {
        if (! Cms::isInstalled()) {
            return collect();
        }

        return JobProgressModel::query()
            ->whereIn('status', [
                JobStatus::Pending,
                JobStatus::Delayed,
                JobStatus::Reserved,
                JobStatus::Failed,
            ])
            ->get();
    }

    /**
     * Gets all jobs with a specific status.
     *
     * @return Collection<int, JobProgressModel>
     */
    public function getByStatus(JobStatus $status): Collection
    {
        return JobProgressModel::query()
            ->where('status', $status->value)
            ->get();
    }

    /**
     * @return Collection<int, JobProgressModel>
     */
    public function getFailed(): Collection
    {
        return $this->getByStatus(JobStatus::Failed);
    }

    /**
     * Returns whether a worker is running a job.
     *
     * Jobs reserved for longer than the longest `retry_after` of any queue connection, and at least
     * 360 seconds, don't count. Their worker died without reporting back, and the queue gives those
     * jobs to another worker. Drivers such as SQS have no `retry_after` and redeliver jobs after the
     * queue's visibility timeout, so set `retry_after` on those connections to that timeout.
     */
    public function hasReservedJobs(): bool
    {
        return $this->reservedClaim()->whereClaimed(JobProgressModel::query())->exists();
    }

    private function reservedClaim(): Claim
    {
        /** @var array<string, array<string, mixed>> $connections */
        $connections = config('queue.connections', []);
        $retryAfter = max([360, ...array_map(fn (array $connection): int => (int) ($connection['retry_after'] ?? 0), $connections)]);

        return new Claim('status', JobStatus::Reserved, JobStatus::Pending, ttl: $retryAfter);
    }

    /**
     * Returns whether any job is waiting for a worker, including delayed jobs whose delay has passed.
     */
    public function hasPendingJobs(): bool
    {
        return JobProgressModel::query()
            ->where(fn (Builder $query) => $query
                ->where('status', JobStatus::Pending)
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', JobStatus::Delayed)
                    ->availableBy(now())))
            ->exists();
    }

    public function delete(string $uid): void
    {
        JobProgressModel::query()
            ->where('uid', $uid)
            ->delete();
    }

    public function clear(): void
    {
        JobProgressModel::query()
            ->whereIn('status', $this->statusesThatCanTransitionTo(JobStatus::Cancelled))
            ->update(['status' => JobStatus::Cancelled->value]);

        $queueNames = array_unique([Cms::config()->queue->name, Cms::config()->queue->lowPriorityName]);
        $failer = app('queue.failer');

        foreach ($queueNames as $queueName) {
            foreach ($failer->ids($queueName) as $id) {
                $failer->forget($id);
            }
        }

        $queue = Queue::connection();

        if (! $queue instanceof ClearableQueue) {
            return;
        }

        foreach ($queueNames as $queueName) {
            $queue->clear($queueName);
        }
    }

    public function clearCompleted(): void
    {
        JobProgressModel::query()
            ->where('status', JobStatus::Done->value)
            ->delete();
    }

    public function clearFailed(): void
    {
        JobProgressModel::query()
            ->where('status', JobStatus::Failed->value)
            ->delete();
    }

    public function updateStatus(string $uid, JobStatus $status): void
    {
        JobProgressModel::query()
            ->where('uid', $uid)
            ->whereIn('status', $this->statusesThatCanTransitionTo($status))
            ->update([
                'status' => $status->value,
                'dateUpdated' => Query::prepareDateForDb(now()),
            ]);
    }

    /**
     * Retains a cancellation marker so later worker events cannot reactivate the job.
     */
    public function cancel(string $uid): void
    {
        $this->upsertJob($uid, JobStatus::Cancelled);
    }

    /**
     * Checks if a job has a non-cancelled progress entry.
     *
     * This is used by jobs to determine if they should continue running.
     * Missing and cancelled entries both stop the job.
     */
    public function exists(string $uid): bool
    {
        return $this->getProgress($uid) !== null;
    }

    /**
     * @return list<int>
     */
    private function statusesThatCanTransitionTo(JobStatus $status): array
    {
        return array_values(array_map(
            fn (JobStatus $from): int => $from->value,
            array_filter(JobStatus::cases(), fn (JobStatus $from): bool => $from->canTransitionTo($status)),
        ));
    }

    /**
     * Upserts a job entry.
     *
     * An existing entry only changes when its status can transition to the given one,
     * unless `$restart` is set because the job was queued or retried.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function upsertJob(
        string $uid,
        JobStatus $status,
        array $attributes = [],
        bool $restart = false,
    ): void {
        $query = JobProgressModel::query();
        $connection = DB::connection($query->getModel()->getConnectionName());
        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable($query->getModel()->getTable());
        $updates = [...array_keys($attributes), 'dateUpdated', 'status'];

        if (! $restart) {
            $fromStatuses = implode(', ', $this->statusesThatCanTransitionTo($status));
            $updates = array_combine($updates, array_map(function (string $column) use ($connection, $grammar, $table, $fromStatuses): Expression {
                $column = $grammar->wrap($column);
                $incoming = match ($connection->getDriverName()) {
                    'mysql', 'mariadb' => $connection->getConfig('use_upsert_alias') ? "laravel_upsert_alias.$column" : "VALUES($column)",
                    'pgsql', 'sqlite' => "excluded.$column",
                    default => throw new RuntimeException('Unsupported database driver: '.$connection->getDriverName()),
                };

                return DB::raw("CASE WHEN $table.status IN ($fromStatuses) THEN $incoming ELSE $table.$column END");
            }, $updates));
        }

        $query->upsert(
            [
                ...$attributes,
                'uid' => $uid,
                'status' => $status->value,
            ],
            uniqueBy: 'uid',
            update: $updates,
        );
    }
}
