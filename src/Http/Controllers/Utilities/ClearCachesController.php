<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class ClearCachesController
{
    use RespondsWithFlash;

    public function __construct(Utilities $utilitiesService)
    {
        if (! $utilitiesService->checkAuthorization(ClearCaches::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    /**
     * Clears the given `caches`: a list of keys, or `*` for all of them.
     */
    public function clearCaches(Request $request): Response
    {
        $caches = self::selection($request->input('caches'));

        if ($caches === []) {
            throw ValidationException::withMessages([
                'caches' => t('Choose the caches to clear.'),
            ]);
        }

        ClearCaches::clear($caches);

        if ($request->expectsJson()) {
            return $this->asJsonSuccess(t('Caches cleared.'));
        }

        Flash::success(t('Caches cleared.'));

        return back();
    }

    /**
     * Invalidates the given `tags`: a list of tags, or `*` for all of them.
     */
    public function invalidateTags(Request $request, CacheInvalidator $cacheInvalidator): Response
    {
        $tags = self::selection($request->input('tags'));

        if ($tags === []) {
            throw ValidationException::withMessages([
                'tags' => t('Choose the caches to invalidate.'),
            ]);
        }

        if ($tags === '*') {
            $tags = array_column(ClearCaches::tagOptions(), 'tag');
        }

        try {
            $cacheInvalidator->invalidateTagsOrFail(array_values($tags));
        } catch (Throwable $e) {
            report($e);
            $message = t('Couldn’t invalidate the caches.');

            // The form needs a field error to distinguish failure from success.
            return $this->asFailure($message, ['errors' => ['tags' => [$message]]]);
        }

        if ($request->expectsJson()) {
            return $this->asJsonSuccess(t('Data caches invalidated.'));
        }

        Flash::success(t('Data caches invalidated.'));

        return back();
    }

    /**
     * @return list<string>|'*'
     */
    private static function selection(mixed $value): array|string
    {
        if ($value === '*' || (is_array($value) && in_array('*', $value, true))) {
            return '*';
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, fn (mixed $key): bool => is_string($key) && $key !== ''));
    }
}
