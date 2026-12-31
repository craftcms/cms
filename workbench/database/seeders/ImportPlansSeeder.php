<?php

declare(strict_types=1);

namespace Workbench\Database\Seeders;

use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Import\ImportPlans;
use CraftCms\Cms\Support\Json;
use Illuminate\Database\Seeder;
use RuntimeException;
use Workbench\App\Import\GuidePlans;
use Workbench\App\Import\GuideStress;

/**
 * Saves the workbench's editable import plans, unless one with the same handle is already there.
 */
class ImportPlansSeeder extends Seeder
{
    public function run(): void
    {
        // the plans’ tables only exist once the Import experiment is installed
        if (! app(Experiments::class)->isInstalled('import')) {
            return;
        }

        $plans = app(ImportPlans::class);
        // its plan's source has to be there for the plan to save
        GuideStress::write();

        foreach (GuidePlans::editable() as $plan) {
            if ($plans->getImportPlanByHandle($plan->handle) !== null) {
                continue;
            }

            if (! $plans->saveImportPlan($plan)) {
                throw new RuntimeException("Failed to create the {$plan->name} import plan: ".Json::encode($plan->errors()->all()));
            }
        }
    }
}
