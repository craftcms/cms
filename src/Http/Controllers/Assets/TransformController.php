<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Auth\Concerns\EnforcesPermissions;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * @since 6.0.0
 */
readonly class TransformController
{
    use EnforcesPermissions;
    use RespondsWithFlash;

    public function __construct(
        private ImageTransformer $imageTransformer,
        private AssetTransformers $assetTransformers,
    ) {}

    public function generate(Request $request): Response
    {
        $privateToken = null;
        $handle = '';
        $transformer = $this->imageTransformer;
        $transformIndexModel = null;
        $transformId = $request->integer('transformId');

        if (! $transformId && $request->filled('transformToken')) {
            try {
                $privateToken = (string) $request->input('transformToken');
                $transformId = (int) Crypt::decryptString($privateToken);
            } catch (DecryptException) {
                abort(400, 'Invalid transform token.');
            }
        }

        if ($transformId) {
            $transformIndexModel = $transformer->getTransformIndexModelById($transformId);
            abort_if(! $transformIndexModel, 400, "Invalid transform ID: $transformId");
            $assetId = $transformIndexModel->assetId;
            try {
                $transform = $transformIndexModel->getTransform();
            } catch (Throwable $e) {
                abort(500, 'Image transform cannot be created.', ['exception' => $e]);
            }
        } else {
            $this->requirePermission('accessCp');
            $assetId = $request->input('assetId');
            $handle = $request->input('handle');
            abort_if(! $assetId, 400, 'Missing assetId');
            abort_if(! is_string($handle), 400, 'Invalid transform handle.');
        }

        $asset = app(Assets::class)->getAssetById((int) $assetId);

        abort_if(! $asset, 400, "Invalid asset ID: $assetId");

        if (
            isset($transformIndexModel) &&
            ! $transformer->transformHasUrlsForIndex($asset, $transformIndexModel)
        ) {
            if ($privateToken === null) {
                $this->requirePermission('accessCp');
            }

            try {
                $response = $transformer->getTransformResponse($asset, $transformIndexModel);
            } catch (Throwable $e) {
                return $this->asBrokenImage($e);
            }

            // Shared caches key on the URL, not the session or request body.
            if (
                $privateToken === null ||
                ! in_array($request->method(), ResponseCacheability::CACHEABLE_METHODS, true) ||
                $request->query('transformToken') !== $privateToken ||
                $request->query->has('transformId')
            ) {
                CacheDependencyCollector::expireNow();
                ResponseHeaders::cacheControl()->preventCaching();
            }

            return $response;
        }

        try {
            $url = isset($transformIndexModel)
                ? $transformer->getTransformUrlForIndex($asset, $transformIndexModel, true)
                : $this->assetTransformers->withImmediateTransforms(
                    fn (): string => $this->assetTransformers->transform($asset, $handle)->url,
                );
        } catch (Throwable $e) {
            return $this->asBrokenImage($e);
        }

        if ($request->expectsJson()) {
            // The URL can come from body params, and only Ajax requests get JSON.
            return ResponseHeaders::preventCaching(new JsonResponse(['url' => $url]));
        }

        return redirect($url);
    }

    /**
     * Sends a broken image response based on a given exception.
     */
    private function asBrokenImage(?Throwable $e = null): Response
    {
        $statusCode = $e instanceof HttpException && $e->getStatusCode() ? $e->getStatusCode() : 500;

        return ResponseHeaders::preventCaching(response()->file(Icons::resolveIconPath('image-slash'), [
            'Content-Type' => 'image/svg+xml',
        ])->setStatusCode($statusCode));
    }
}
