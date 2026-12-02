<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Activity\Activities;
use CraftCms\Cms\Activity\Models\ActivityEvent;
use CraftCms\Cms\Database\Table;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

use function CraftCms\Cms\t;

/**
 * Every recorded activity event across the system, newest first.
 *
 * @internal
 *
 * @since 6.0.0
 */
readonly class AllActivityController
{
    private const int PAGE_SIZE = 100;

    public function __construct(
        private Request $request,
        private Activities $activities,
    ) {}

    public function __invoke(): Response
    {
        $filters = array_filter([
            'eventType' => $this->request->string('eventType')->toString(),
            'actorType' => $this->request->string('actorType')->toString(),
            'subjectType' => $this->request->string('subjectType')->toString(),
            'source' => $this->request->string('source')->toString(),
        ]);
        $rootEventId = $this->request->integer('rootEventId') ?: null;
        $run = $this->request->string('run')->toString() ?: null;

        $query = $this->activities->query();

        foreach ($filters as $column => $value) {
            $query->where($column, $value);
        }

        if ($rootEventId !== null) {
            $query->where(fn (Builder $query) => $query->where('id', $rootEventId)->orWhere('rootEventId', $rootEventId));
        }

        if ($run !== null) {
            $query->where('payload->snapshots->run->id', $run);
        }

        $page = $query->paginate(self::PAGE_SIZE)->withQueryString();

        return Inertia::render('activity/Index', [
            'title' => t('All Activity'),
            'crumbs' => [['label' => t('Activity')]],
            'filters' => [...$filters, 'rootEventId' => $rootEventId, 'run' => $run],
            'options' => [
                'eventType' => $this->distinct('eventType'),
                'actorType' => $this->distinct('actorType'),
                'subjectType' => $this->distinct('subjectType'),
                'source' => $this->distinct('source'),
            ],
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'pageCount' => $page->lastPage(),
            'previousUrl' => $page->previousPageUrl(),
            'nextUrl' => $page->nextPageUrl(),
            'events' => array_map(fn (ActivityEvent $event): array => [
                'id' => $event->id,
                'occurredAt' => $event->occurredAt->toIso8601String(),
                'eventType' => $event->eventType,
                'label' => (string) $this->activities->format($event),
                'icon' => $this->activities->icon($event),
                'source' => $event->source,
                'actorType' => $event->actorType,
                'actorId' => $event->actorId,
                'subjectType' => $event->subjectType,
                'subjectId' => $event->subjectId,
                'siteId' => $event->siteId,
                'rootEventId' => $event->rootEventId,
                'snapshots' => $event->snapshots,
                'changes' => $event->payload['changes'],
                'data' => $event->payload['data'],
            ], $page->items()),
        ]);
    }

    /**
     * Every value a column has, with how many events have it, most common first.
     *
     * @return list<array{value: string, count: int}>
     */
    private function distinct(string $column): array
    {
        return DB::table(Table::ACTIVITYEVENTS)
            ->selectRaw("{$column} as value, count(*) as count")
            ->whereNotNull($column)
            ->groupBy($column)
            ->orderByDesc('count')
            ->get()
            ->map(fn (object $row): array => ['value' => (string) $row->value, 'count' => (int) $row->count])
            ->values()
            ->all();
    }
}
