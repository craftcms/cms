<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\Migrations;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class MigrationsController
{
    use RespondsWithFlash;

    public function __construct(Utilities $utilitiesService)
    {
        if (! $utilitiesService->checkAuthorization(Migrations::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function __invoke(Request $request, Migrator $migrator): Response
    {
        try {
            $migrator->track('content')->run();
        } catch (Throwable $e) {
            report($e);

            // A JSON request, such as a slideout's, reads the outcome from the response.
            if ($request->expectsJson()) {
                return $this->asJsonFailure(t('Couldn’t apply new migrations.'));
            }

            Flash::error(t('Couldn’t apply new migrations.'));

            return cp_redirect('utilities/migrations');
        }

        if ($request->expectsJson()) {
            return $this->asJsonSuccess(t('Applied new migrations successfully.'));
        }

        Flash::success(t('Applied new migrations successfully.'));

        return cp_redirect('utilities/migrations');
    }
}
