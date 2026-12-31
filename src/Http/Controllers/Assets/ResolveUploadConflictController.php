<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class ResolveUploadConflictController
{
    use RespondsWithFlash;

    public function __construct(
        private Assets $assets,
        private AssetUploadHandler $uploads,
        private Elements $elements,
    ) {}

    public function __invoke(Request $request): Response
    {
        $request->validate([
            'sourceAssetId' => ['required', 'integer', 'min:1'],
            'assetId' => ['nullable', 'integer', 'min:1', 'different:sourceAssetId'],
            'targetFilename' => ['required_without:assetId', 'nullable', 'string', 'max:255'],
        ]);

        $sourceAsset = $this->assets->getAssetById($request->integer('sourceAssetId'));
        abort_unless($sourceAsset !== null, 404, 'Asset not found.');
        Gate::authorize('replaceFile', $sourceAsset);
        $targetFilename = $request->input('targetFilename');

        if ($assetId = $request->integer('assetId')) {
            $assetToReplace = $this->assets->getAssetById($assetId);
            abort_unless($assetToReplace !== null, 404, 'Asset not found.');
        } else {
            abort_if(str_contains($targetFilename, '/') || str_contains($targetFilename, '\\'), 422, 'Invalid filename.');
            // Clean it up the way saving the asset will, so the file moved aside is the one the asset replaces
            $targetFilename = AssetsHelper::prepareAssetName($targetFilename);
            abort_unless(pathinfo($targetFilename, PATHINFO_EXTENSION) === $sourceAsset->getExtension(), 422, 'The filename must retain the original file extension.');

            $assetToReplace = $this->assets->findAcrossSites()
                ->folderId($sourceAsset->folderId)
                ->filename(Query::escapeParam($targetFilename))
                ->one();
        }

        if ($assetToReplace !== null) {
            abort_if($assetToReplace->id === $sourceAsset->id, 422, 'An asset cannot replace itself.');
            Gate::authorize('replaceFile', $assetToReplace);
            $this->assets->replaceAssetFile($assetToReplace, $sourceAsset->getCopyOfFile(), $assetToReplace->getFilename(), $sourceAsset->getMimeType());

            if ($assetToReplace->errors()->isNotEmpty()) {
                return $this->asModelFailure($assetToReplace);
            }

            $this->elements->deleteElement($sourceAsset);
        } else {
            $disk = $sourceAsset->getVolume()->sourceDisk();
            $folderPath = rtrim((string) $sourceAsset->folderPath, '/').'/';
            $targetPath = $folderPath.$targetFilename;
            $backupPath = null;

            abort_if($disk->directoryExists($targetPath), 422, 'Invalid filename.');

            // Move the existing file aside rather than deleting it, so it can be restored if the save fails.
            // The backup gets a short name, so it fits even when the target filename is near the length limit.
            if ($disk->exists($targetPath)) {
                $backupPath = $folderPath.Str::random(12).'.bak';
                $disk->move($targetPath, $backupPath);
            }

            $sourceAsset->newFilename = $targetFilename;
            $saved = false;

            try {
                $saved = $this->elements->saveElement($sourceAsset);
            } finally {
                if ($backupPath !== null) {
                    if ($saved) {
                        $disk->delete($backupPath);
                    } elseif (! $disk->exists($targetPath)) {
                        // Only restore it if the source file wasn't moved into its place before the failure
                        $disk->move($backupPath, $targetPath);
                    }
                }
            }

            if (! $saved) {
                return $this->asModelFailure($sourceAsset);
            }
        }

        $resultingAsset = $assetToReplace ?? $sourceAsset;

        return new JsonResponse($this->uploads->replacementResult($resultingAsset, $resultingAsset->id)->payload());
    }
}
