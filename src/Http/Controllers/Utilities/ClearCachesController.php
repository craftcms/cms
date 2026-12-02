<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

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
     * Clears the given `caches` and invalidates the given `tags`. Each takes a
     * list of keys, or `*` for all of them.
     */
    public function clearCaches(Request $request): Response
    {
        $caches = self::selection($request->input('caches'));
        $tags = self::selection($request->input('tags'));

        if ($caches === [] && $tags === []) {
            throw ValidationException::withMessages([
                'caches' => t('Choose the caches to clear.'),
            ]);
        }

        if ($caches !== []) {
            ClearCaches::clear($caches);
        }

        foreach ($tags === '*' ? array_column(ClearCaches::tagOptions(), 'tag') : $tags as $tag) {
            TagDependency::invalidate($tag);
        }

        if ($request->expectsJson()) {
            return $this->asJsonSuccess(t('Caches cleared.'));
        }

        Flash::success(t('Caches cleared.'));

        return back();
    }

    public function invalidateTags(Request $request): Response
    {
        $tags = $request->validate([
            'tags' => ['required', 'array'],
            'tags.*' => ['string'],
        ])['tags'];

        foreach ($tags as $tag) {
            TagDependency::invalidate($tag);
        }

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

        return array_values(array_filter($value, fn (mixed $key) => is_string($key) && $key !== ''));
    }
}
