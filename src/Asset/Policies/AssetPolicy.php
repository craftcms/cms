<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Policies;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\Support\Facades\Assets;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * @since 6.0.0
 */
#[Scoped]
class AssetPolicy extends ElementPolicy
{
    public function view(CraftUser $user, Asset $asset): bool
    {
        if ($asset->isFolder) {
            return false;
        }

        $volume = $asset->getVolume();
        $userId = $user->getCraftUserId();

        if ($asset->uploaderId !== $userId) {
            return $user->can("viewPeerAssets:$volume->uid");
        }

        if ($volume->isTemporary()) {
            return true;
        }

        return $user->can("viewAssets:$volume->uid");
    }

    public function save(CraftUser $user, Asset $asset): bool
    {
        if (! $this->canSaveInVolume($user, $asset, $asset->getVolume())) {
            return false;
        }

        // If the volume ID was changed, make sure the user can save the asset in its original volume too
        $oldVolumeId = $asset->getOldVolumeId();

        if ($asset->id && $asset->getVolumeId() !== $oldVolumeId) {
            $oldVolume = $oldVolumeId !== null ? Volumes::getVolumeById($oldVolumeId) : Volumes::getTemporaryVolume();

            if (! $oldVolume || ! $this->canSaveInVolume($user, $asset, $oldVolume)) {
                return false;
            }
        }

        // Make sure the user can also save assets in the folder the file is in, if it’s in another volume,
        // and in the folder it’s being moved to
        if ($asset->folderId && ! $this->canSaveInFolder($user, $asset, $asset->folderId, [$asset->getVolumeId(), $oldVolumeId])) {
            return false;
        }

        // Saving may use either of these as the destination, so check both
        $newFolderIds = [$asset->newFolderId];

        if (isset($asset->newLocation)) {
            try {
                [$locationFolderId] = AssetsHelper::parseFileLocation($asset->newLocation);
                $newFolderIds[] = $locationFolderId;
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        return array_all($newFolderIds, fn (?int $newFolderId): bool => ! $newFolderId ||
            $newFolderId === $asset->folderId ||
            $this->canSaveInFolder($user, $asset, $newFolderId, [$asset->getVolumeId()]));
    }

    public function delete(CraftUser $user, Asset $asset): bool
    {
        if ($asset->isFolder) {
            return false;
        }

        $volume = $asset->getVolume();

        if ($volume->isTemporary()) {
            return true;
        }

        if ($asset->uploaderId !== $user->getCraftUserId()) {
            return $user->can("deletePeerAssets:$volume->uid");
        }

        return $user->can("deleteAssets:$volume->uid");
    }

    public function deleteForSite(CraftUser $user, Asset $asset): bool
    {
        if ($asset->isFolder || $asset->getVolume()->propagationMethod !== PropagationMethod::Custom) {
            return false;
        }

        // Assets that only exist in this site will be deleted normally, so normal delete permissions are required either way
        return $this->delete($user, $asset);
    }

    public function copy(CraftUser $user, Asset $asset): bool
    {
        return $this->view($user, $asset);
    }

    public function deleteFile(CraftUser $user, Asset $asset): bool
    {
        return $this->hasVolumePermission($user, $asset, 'deleteAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'deletePeerAssets');
    }

    public function moveFile(CraftUser $user, Asset $asset, VolumeFolder $folder): bool
    {
        return Gate::forUser($user)->check('uploadAsset', $folder) &&
            $this->hasVolumePermission($user, $asset, 'deleteAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'savePeerAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'deletePeerAssets');
    }

    public function mergeFile(CraftUser $user, Asset $asset): bool
    {
        return $this->hasVolumePermission($user, $asset, 'deleteAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'savePeerAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'deletePeerAssets');
    }

    public function viewFile(CraftUser $user, Asset $asset): bool
    {
        return $this->hasVolumePermission($user, $asset, 'viewAssets') &&
            $this->hasPeerVolumePermission($user, $asset, 'viewPeerAssets');
    }

    public function replaceFile(CraftUser $user, Asset $asset): bool
    {
        return $this->hasVolumePermission($user, $asset, 'replaceFiles') &&
            $this->hasPeerVolumePermission($user, $asset, 'replacePeerFiles');
    }

    public function editImage(CraftUser $user, Asset $asset): bool
    {
        return $this->hasVolumePermission($user, $asset, 'editImages') &&
            $this->hasPeerVolumePermission($user, $asset, 'editPeerImages');
    }

    private function canSaveInVolume(CraftUser $user, Asset $asset, Volume $volume): bool
    {
        if ($asset->uploaderId !== $user->getCraftUserId()) {
            return $user->can("savePeerAssets:$volume->uid");
        }

        // Users can save their own temporary uploads, but not assets in volumes that share the temporary upload disk
        if ($volume->id === null && $volume->isTemporary()) {
            return true;
        }

        return $user->can("saveAssets:$volume->uid");
    }

    /**
     * @param  array<int|null>  $checkedVolumeIds  The IDs of volumes the user is already known to be able to save the asset in
     */
    private function canSaveInFolder(CraftUser $user, Asset $asset, int $folderId, array $checkedVolumeIds): bool
    {
        $folder = Folders::getFolderById($folderId);

        if (! $folder) {
            return false;
        }

        if ($folder->volumeId !== null) {
            return in_array($folder->volumeId, $checkedVolumeIds, true) ||
                $user->can("saveAssets:{$folder->getVolume()->uid}");
        }

        // Temporary upload folders: only the user’s own, unless it’s the folder the temporary asset is already in
        return $user->isAdmin() ||
            ($asset->getVolumeId() === null && $asset->getOldVolumeId() === null && $folderId === $asset->getOldFolderId()) ||
            $folderId === Assets::getUserTemporaryUploadFolder($user->asElement())->id;
    }

    private function hasVolumePermission(CraftUser $user, Asset $asset, string $permissionName): bool
    {
        if (! $asset->getVolumeId()) {
            $userTemporaryFolder = Assets::getUserTemporaryUploadFolder();

            if ($userTemporaryFolder->id == $asset->folderId) {
                return true;
            }
        }

        $volume = $asset->getVolume();

        return $user->can("$permissionName:$volume->uid");
    }

    private function hasPeerVolumePermission(CraftUser $user, Asset $asset, string $permissionName): bool
    {
        if (! $asset->getVolumeId()) {
            return true;
        }

        if ($asset->uploaderId != $user->getCraftUserId()) {
            return $this->hasVolumePermission($user, $asset, $permissionName);
        }

        return true;
    }
}
