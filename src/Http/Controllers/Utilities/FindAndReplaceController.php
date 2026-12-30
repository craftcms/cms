<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Search\Jobs\FindAndReplace;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Utility\Utilities;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class FindAndReplaceController
{
    use RespondsWithFlash;

    public function __construct(Utilities $utilitiesService)
    {
        if (! $utilitiesService->checkAuthorization(Utilities\FindAndReplace::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function __invoke(Request $request): Response
    {
        $params = $request->validate([
            'find' => ['required', 'string'],
            'replace' => ['required', 'string'],
        ]);

        dispatch(new FindAndReplace(
            find: $params['find'],
            replace: $params['replace']
        ));

        // A JSON request, such as a slideout's, reads the message from the response.
        if ($request->expectsJson()) {
            return $this->asJsonSuccess(t('Replace job dispatched.'));
        }

        Flash::success(t('Replace job dispatched.'));

        return back();
    }
}
