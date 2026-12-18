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
 * the runs. Their recorded changes are removed, and their names, labels, and comments are redacted.
 *
 * @since 6.0.0
 */
class ActivityScrubber implements ScrubberInterface
{
    private const array REDACTED_KEYS = ['label', 'name', 'markdown'];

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
            'Remove the changes, comments, and names recorded in the events that are kept',
        ];
    }

    #[Override]
    public function scrub(ScrubContext $context): void
    {
        if (! $context->hasTable(Table::ACTIVITYEVENTS)) {
            return;
        }

        $workflowRootIds = $context->hasTable(Table::WORKFLOWRUNS)
            ? $context->connection->table(Table::WORKFLOWRUNS)->whereNotNull('activityRootEventId')->distinct()->pluck('activityRootEventId')->all()
            : [];

        $context->connection->table(Table::ACTIVITYEVENTS)
            ->whereNotIn('id', $workflowRootIds)
            ->where(fn (Builder $query) => $query->whereNull('rootEventId')->orWhereNotIn('rootEventId', $workflowRootIds))
            ->delete();

        $context->connection->table(Table::ACTIVITYEVENTS)->select(['id', 'payload'])->chunkById(500, function ($events) use ($context): void {
            foreach ($events as $event) {
                $payload = Json::decode($event->payload);
                $payload['changes'] = [];
                $payload['snapshots'] = $this->redact($payload['snapshots'] ?? []);
                $payload['data'] = $this->redact($payload['data'] ?? []);

                $context->connection->table(Table::ACTIVITYEVENTS)
                    ->where('id', $event->id)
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
