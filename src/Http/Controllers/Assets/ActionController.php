<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Auth\Concerns\EnforcesPermissions;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Users;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Uri;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

use function CraftCms\Cms\maxPowerCaptain;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class ActionController
{
    use EnforcesPermissions;
    use RespondsWithFlash;

    public function __construct(
        private Assets $assets,
        private Elements $elements,
        private Folders $folders,
        private Volumes $volumes,
    ) {}

    public function deleteAsset(Request $request): Response
    {
        $assetId = $request->input('sourceId') ?? $request->input('assetId');

        abort_if(empty($assetId), 400, 'Missing asset ID');

        $asset = $this->assets->getAssetById($assetId);

        abort_if(! $asset, 400, "Invalid asset ID: $assetId");

        Gate::authorize('deleteFile', $asset);

        $success = $this->elements->deleteElement($asset);

        if (! $success) {
            return $this->asModelFailure(
                $asset,
                t('Couldn’t delete {type}.', [
                    'type' => Asset::lowerDisplayName(),
                ]),
                'asset'
            );
        }

        return $this->asModelSuccess(
            $asset,
            t('{type} deleted.', [
                'type' => Asset::displayName(),
            ]),
            'asset',
        );
    }

    public function moveAsset(Request $request, Elements $elements): Response
    {
        $request->validate([
            'assetId' => ['required'],
            'filename' => ['nullable', 'string'],
        ]);

        $assetId = $request->input('assetId');
        $asset = $this->assets->getAssetById($assetId);

        abort_if($asset === null, 400, 'The Asset cannot be found');

        $folder = $this->folders->getFolderById($request->input('folderId', $asset->folderId));

        abort_if($folder === null, 400, 'The folder cannot be found');

        $filename = $request->input('filename') ?? $asset->getFilename();

        Gate::authorize('moveFile', [$asset, $folder]);

        /** @var AssetRules $rules */
        $rules = $asset->ruleset;
        $lock = null;
        $rules->lockDestination = function (string $filename, VolumeFolder $folder) use ($rules, &$lock): bool {
            $destination = $this->assets->replacementLock($folder, $filename);
            abort_unless($destination->get(), 409);
            $lock = $destination;
            $rules->lockDestination = null;

            return true;
        };

        try {
            return $this->moveToFolder($asset, $folder, $filename, $request->boolean('force'), $elements);
        } finally {
            $rules->lockDestination = null;
            if ($lock !== null) {
                $this->assets->releaseAfterTransaction($lock);
            }
        }
    }

    private function moveToFolder(Asset $asset, VolumeFolder $folder, string $filename, bool $force, Elements $elements): Response
    {
        if ($this->assets->moveAsset($asset, $folder, $filename)) {
            return $this->asSuccess();
        }

        if (! $asset->errors()->has('newLocation') || $asset->errors()->count() > 1) {
            return $this->asModelFailure($asset);
        }

        if ($force && $asset->locationError === Asset::ERROR_FILENAME_CONFLICT) {
            $filename = $asset->conflictingFilename;
            DB::transaction(function () use ($elements, $asset, $folder, $filename) {
                $conflictingAsset = $this->assets->findConflictingAsset($folder->id, $filename);
                if ($conflictingAsset?->id === $asset->id) {
                    return;
                }

                if ($conflictingAsset) {
                    Gate::authorize('mergeFile', $conflictingAsset);
                    $filename = $conflictingAsset->getFilename();
                    $conflictingAsset->replaceFileOnDelete = true;
                    abort_unless($elements->mergeElements($conflictingAsset, $asset), 400);
                }

                abort_unless($this->assets->moveAssetOverFile($asset, $folder->id, $filename), 400);
            });

            return $this->asSuccess();
        }

        return new JsonResponse([
            'conflict' => $asset->errors()->first('newLocation'),
            'suggestedFilename' => $asset->suggestedFilename,
            'filename' => $asset->conflictingFilename ?? $filename,
            'assetId' => $asset->id,
        ]);
    }

    public function downloadAsset(Request $request): Response
    {
        $request->validate([
            'assetId' => ['required'],
        ]);

        $assetIds = $request->input('assetId');
        /** @var Asset[] $assets */
        $assets = $this->assets->findAcrossSites()
            ->id($assetIds)
            ->all();

        abort_if(empty($assets), 400, t('The asset you’re trying to download does not exist.'));

        foreach ($assets as $asset) {
            Gate::authorize('viewFile', $asset);
        }

        // If only one asset was selected, send it back unzipped
        if (count($assets) === 1) {
            $asset = reset($assets);

            return response()->streamDownload(function () use ($asset) {
                $stream = $asset->getStream();
                fpassthru($stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }, $asset->getFilename(), [
                'Content-Type' => $asset->getMimeType(),
                'Content-Length' => $asset->size,
            ]);
        }

        // Otherwise create a zip of all the selected assets
        $zipPath = Path::temp(Str::uuid()->toString().'.zip');
        $zip = new ZipArchive;

        abort_if($zip->open($zipPath, ZipArchive::CREATE) !== true, 500, 'Cannot create zip at '.$zipPath);

        maxPowerCaptain();

        foreach ($assets as $asset) {
            $path = $asset->getVolume()->name.'/'.$asset->getPath();
            $zip->addFromString($path, $asset->getContents());
        }

        $zip->close();

        return response()->download($zipPath, 'assets.zip')->deleteFileAfterSend();
    }

    /**
     * Sends an asset’s file for a single-use token, such as one from MCP’s `assets_download_url` tool. The token routes
     * the request, and the user it was created for must still be active and able to view the asset.
     */
    public function downloadFile(Request $request, Users $users): Response
    {
        $request->validate([
            'assetId' => ['required', 'integer'],
            'userId' => ['required', 'integer'],
        ]);

        $user = $users->getUserById($request->integer('userId'));
        $asset = $this->assets->getAssetById($request->integer('assetId'));

        if (
            ! $user ||
            $user->getStatus() !== User::STATUS_ACTIVE ||
            ! $asset ||
            ! Gate::forUser($user)->allows('view', $asset)
        ) {
            abort(404, 'Asset not found');
        }

        return response()->streamDownload(function () use ($asset) {
            $stream = $asset->getStream();
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, $asset->getFilename(), [
            'Content-Type' => $asset->getMimeType(),
            'Content-Length' => $asset->size,
        ]);
    }

    public function showInFolder(Request $request): Response
    {
        $request->validate([
            'assetId' => ['required', 'integer'],
        ]);

        $asset = $this->assets->getAssetById($assetId = $request->integer('assetId'));

        abort_if($asset === null, 400, "Invalid asset ID: $assetId");

        Gate::authorize('viewFile', $asset);

        $folder = $asset->getFolder();
        $sourcePath[] = $folder->getSourcePathInfo();

        if ($request->expectsJson()) {
            while (($parent = $folder->getParent()) !== null) {
                $sourcePath[] = $parent->getSourcePathInfo();
                $folder = $parent;
            }

            return new JsonResponse([
                'filename' => $asset->filename,
                'sourcePath' => array_reverse($sourcePath),
            ]);
        }

        $uri = Str::start(Url::prependCpTrigger($sourcePath[0]['uri']), '/');

        return Uri::of($uri)
            ->withQuery([
                'search' => $asset->filename,
                'includeSubfolders' => '0',
                'sourcePathStep' => "folder:$folder->uid",
            ])
            ->redirect();
    }

    public function moveInfo(Request $request): Response
    {
        $folderIds = $request->input('folderIds', []);
        $assetIds = $request->input('assetIds', []);

        if (! empty($folderIds)) {
            foreach ($folderIds as $folderId) {
                $folder = $this->folders->getFolderById($folderId);
                abort_if(! $folder, 400, "Invalid folder ID: $folderId");
                $descendants = $this->folders->getAllDescendantFolders($folder);
                array_push($folderIds, ...array_keys($descendants));
            }
        }

        $query = DB::table(Table::ASSETS)
            ->whereIn('id', $assetIds)
            ->orWhereIn('folderId', array_unique($folderIds));

        // make sure the user has permission to move each of these assets
        $volumeIds = (clone $query)
            ->select('volumeId')
            ->distinct()
            ->pluck('volumeId')
            ->filter();

        foreach ($volumeIds as $volumeId) {
            if ($volume = $this->volumes->getVolumeById($volumeId)) {
                $this->requirePermission("savePeerAssets:$volume->uid");
                $this->requirePermission("deletePeerAssets:$volume->uid");
            }
        }

        $count = $query->count();
        $totalSize = (int) $query->sum('size');

        return new JsonResponse([
            'count' => $count,
            'totalSize' => $totalSize,
        ]);
    }
}
