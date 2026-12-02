<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Health\HealthChecks;
use CraftCms\Cms\Health\HealthCheckTypes;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\Health;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\t;

/**
 * Runs the health checks from the Health utility.
 *
 * @since 6.0.0
 */
readonly class HealthController
{
    public function __construct(Utilities $utilitiesService)
    {
        if (! $utilitiesService->checkAuthorization(Health::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    /**
     * Runs every check, or only the one whose handle is posted as `check`, such as after one of its actions.
     */
    public function __invoke(Request $request, HealthChecks $healthChecks, HealthCheckTypes $healthCheckTypes): RedirectResponse
    {
        $handle = $request->input('check');

        if (is_string($handle)) {
            $healthChecks->run($healthCheckTypes->typesByHandle()->get($handle) ?? abort(404));
        } else {
            $healthChecks->runAll();
            Flash::success(t('Health checks ran.'));
        }

        return cp_redirect('utilities/'.Health::id());
    }
}
