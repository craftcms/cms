<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Export;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Export\Data\ExportPlan;
use CraftCms\Cms\Export\ExportPlans;
use CraftCms\Cms\Export\ExportRuns;
use CraftCms\Cms\Export\Models\ExportRun;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

use function CraftCms\Cms\t;

/**
 * The record of export plans' runs: each run, how it went, and its file while it's kept.
 *
 * @since 6.0.0
 */
readonly class ExportRunsController
{
    public function __construct(
        private ExportPlans $exportPlans,
        private ExportRuns $exportRuns,
    ) {}

    /**
     * Every plan's runs, newest first, or one plan's. Element index exports have no plan, so they aren't listed.
     */
    public function index(Request $request): InertiaResponse
    {
        $plans = $this->exportPlans->getAllPlans();
        $handle = $request->string('plan')->toString() ?: null;
        $plan = $handle !== null ? $plans->first(fn (ExportPlan $plan): bool => $plan->handle === $handle) : null;
        $viewer = $request->craftUser();

        // a run knows its plan by UID, or by handle for a plan registered in code
        $planKey = fn (?string $uid, ?string $handle): string => $uid ?? "handle:$handle";
        $plansByKey = $plans->keyBy(fn (ExportPlan $plan): string => $planKey($plan->uid, $plan->handle));

        $query = $plan !== null ? $this->exportRuns->forPlan($plan) : ExportRun::query()->whereNotNull('planHandle');

        return Inertia::render('export/Activity', [
            'title' => t('Activity'),
            'crumbs' => [new ActionItem()->label(t('Export'))->href(route('craft.cp.export.index'))],
            'plans' => $plans
                ->map(fn (ExportPlan $plan): array => ['label' => (string) $plan->name, 'value' => (string) $plan->handle])
                ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
            'plan' => $plan?->handle,
            'runs' => $query
                ->with('user')
                ->latest('dateCreated')
                ->latest('id')
                ->get()
                ->map(function (ExportRun $run) use ($plansByKey, $planKey, $viewer): array {
                    $plan = $plansByKey->get($planKey($run->planUid, $run->planHandle));

                    return [
                        ...$this->exportRuns->toArray($run, $viewer),
                        'plan' => [
                            'name' => $plan !== null ? (string) $plan->name : $run->name,
                            'url' => $plan !== null ? route('craft.cp.export.edit', ['handle' => $plan->handle]) : null,
                        ],
                    ];
                })
                ->all(),
        ]);
    }
}
