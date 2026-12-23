<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Json;
use Illuminate\Database\Query\Builder;
use Override;

/**
 * Deletes activity history, which records changed values, comments, and names.
 *
 * Events that workflow runs started from are kept, along with the events under them, since deleting them would delete
 * the runs. Their recorded changes are removed, and their names, labels, comments, and notes are redacted. The
 * workflow snapshot in their data is kept, since runs rebuild their stages from it. Reviewers’ messages in the runs’
 * payloads are redacted too.
 *
 * @since 6.0.0
 */
class ActivityScrubber implements ScrubberInterface
{
    private const array REDACTED_KEYS = ['label', 'name', 'markdown', 'note', 'message'];

    #[Override]
    public static function displayName(): string
    {
        return 'Activity';
    }

    #[Override]
    public function operations(ScrubContext $context): array
    {
        if (! $context->hasTable(Table::ACTIVITYEVENTS)) {
            return [];
        }

        return [
            'Delete activity history, except events that workflow runs started from',
            'Remove the changes, comments, notes, and names recorded in the events that are kept',
            'Remove reviewers’ messages from workflow runs',
        ];
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        if (! $context->hasTable(Table::ACTIVITYEVENTS)) {
            return;
        }

        $hasRuns = $context->hasTable(Table::WORKFLOWRUNS);
        // A subquery rather than bound IDs, which could pass the database's parameter limit
        $workflowRootIds = fn (Builder $query): Builder => $query->select('activityRootEventId')
            ->from(Table::WORKFLOWRUNS)
            ->whereNotNull('activityRootEventId');

        $context->connection->table(Table::ACTIVITYEVENTS)
            ->when($hasRuns, fn (Builder $query): Builder => $query
                ->whereNotIn('id', $workflowRootIds)
                ->where(fn (Builder $query) => $query->whereNull('rootEventId')->orWhereNotIn('rootEventId', $workflowRootIds)))
            ->delete();

        $context->connection->table(Table::ACTIVITYEVENTS)->select(['id', 'payload'])->chunkById(500, function ($events) use ($context): void {
            foreach ($events as $event) {
                $payload = Json::decode($event->payload);
                $data = $payload['data'] ?? [];
                $workflow = $data['workflow'] ?? null;
                unset($data['workflow']);
                $data = $this->redact($data);

                if ($workflow !== null) {
                    $data['workflow'] = $workflow;
                }

                $payload['changes'] = [];
                $payload['snapshots'] = $this->redact($payload['snapshots'] ?? []);
                $payload['data'] = $data;

                $context->connection->table(Table::ACTIVITYEVENTS)
                    ->where('id', $event->id)
                    ->update(['payload' => Json::encode($payload)]);
            }
        });

        if (! $hasRuns) {
            return;
        }

        $context->connection->table(Table::WORKFLOWRUNS)->select(['id', 'payload'])->whereNotNull('payload')->chunkById(500, function ($runs) use ($context): void {
            foreach ($runs as $run) {
                $payload = Json::decode($run->payload);

                if (! is_array($payload)) {
                    continue;
                }

                // Stage payloads are keyed by stage UID
                foreach ($payload as $stageUid => $stagePayload) {
                    foreach ($stagePayload['decisions'] ?? [] as $i => $decision) {
                        if (is_string($decision['message'] ?? null)) {
                            $payload[$stageUid]['decisions'][$i]['message'] = '[REDACTED]';
                        }
                    }
                }

                $context->connection->table(Table::WORKFLOWRUNS)
                    ->where('id', $run->id)
                    ->update(['payload' => Json::encode($payload)]);
            }
        });
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->redact($value);
            } elseif (is_string($value) && in_array($key, self::REDACTED_KEYS, true)) {
                $values[$key] = '[REDACTED]';
            }
        }

        return $values;
    }
}
