<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\RespondsWithFlash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            $folder = $assetToReplace->getFolder();
            $targetFilename = $assetToReplace->getFilename();
        } else {
            abort_if(str_contains($targetFilename, '/') || str_contains($targetFilename, '\\'), 422, 'Invalid filename.');
            abort_unless(pathinfo($targetFilename, PATHINFO_EXTENSION) === $sourceAsset->getExtension(), 422, 'The filename must retain the original file extension.');
            $folder = $sourceAsset->getFolder();
        }

        $lock = $this->assets->replacementLock($folder, $targetFilename);
        abort_unless($lock->get(), 409);

        $locks = [$lock];
        try {
            $assetToReplace ??= $this->assets->findConflictingAsset($folder->id, $targetFilename);
            if ($assetToReplace !== null) {
                abort_if($assetToReplace->id === $sourceAsset->id, 422, 'An asset cannot replace itself.');
                Gate::authorize('replaceFile', $assetToReplace);
                $sourceLock = $this->assets->replacementLock($sourceAsset->getFolder(), $sourceAsset->getFilename());
                abort_unless($sourceLock->get(), 409);
                $locks[] = $sourceLock;
            }

            return $this->replace($sourceAsset, $assetToReplace, $targetFilename);
        } finally {
            foreach ($locks as $heldLock) {
                $this->assets->releaseAfterTransaction($heldLock);
            }
        }
    }

    private function replace(Asset $sourceAsset, ?Asset $assetToReplace, string $targetFilename): Response
    {
        if ($assetToReplace !== null) {
            DB::transaction(function () use ($sourceAsset, $assetToReplace) {
                $filename = $assetToReplace->getFilename();
                $folderId = $assetToReplace->folderId;
                /** @var AssetRules $rules */
                $rules = $assetToReplace->ruleset;
                $rules->lockDestination = static fn (string $name, VolumeFolder $folder): bool => $name === $filename && $folder->id === $folderId;
                try {
                    $this->assets->replaceAssetFile($assetToReplace, $sourceAsset->getCopyOfFile(), $filename, $sourceAsset->getMimeType());
                } finally {
                    $rules->lockDestination = null;
                }

                if ($assetToReplace->errors()->isNotEmpty()) {
                    return;
                }

                if (Cms::config()->assets->getTrashDisk() === null) {
                    $sourceAsset->replaceFileOnDelete = true;
                    $disk = $sourceAsset->getVolume()->sourceDisk();
                    $path = $sourceAsset->getPath();
                    DB::afterCommit(fn () => $disk->delete($path));
                }
                abort_unless($this->elements->deleteElement($sourceAsset), 400);
            });

            if ($assetToReplace->errors()->isNotEmpty()) {
                return $this->asModelFailure($assetToReplace);
            }
        } else {
            abort_unless(AssetsHelper::prepareAssetName($targetFilename) === $targetFilename, 400, 'Invalid filename.');

            if (! $this->assets->moveAssetOverFile($sourceAsset, $sourceAsset->folderId, $targetFilename)) {
                return $this->asModelFailure($sourceAsset);
            }
        }

        $resultingAsset = $assetToReplace ?? $sourceAsset;

        return new JsonResponse($this->uploads->replacementResult($resultingAsset, $resultingAsset->id)->payload());
    }
}
