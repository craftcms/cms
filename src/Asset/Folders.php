<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset;

use CraftCms\Cms\Activity\OperationTypes\VolumeOperation;
use CraftCms\Cms\Asset\Data\FolderCriteria;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\FolderCreated;
use CraftCms\Cms\Asset\Events\FolderCreating;
use CraftCms\Cms\Asset\Events\FolderRenamed;
use CraftCms\Cms\Asset\Events\FolderRenaming;
use CraftCms\Cms\Asset\Events\FoldersDeleted;
use CraftCms\Cms\Asset\Exceptions\AssetException;
use CraftCms\Cms\Asset\Exceptions\AssetOperationException;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Filesystem\Exceptions\FsObjectExistsException;
use CraftCms\Cms\Filesystem\Exceptions\FsObjectNotFoundException;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class Folders
{
    /** @var array<int, VolumeFolder|null> */
    private array $foldersById = [];

    /** @var array<string, int|null> */
    private array $folderIdsByUid = [];

    /** @var array<int, int|null> */
    private array $rootFolderIds = [];

    private bool $rootFoldersLoaded = false;

    public function getFolderById(int $folderId): ?VolumeFolder
    {
        if (! array_key_exists($folderId, $this->foldersById)) {
            $result = $this->createFolderQuery()
                ->where('id', $folderId)
                ->first();

            $this->foldersById[$folderId] = $result ? $this->hydrateFolder($result) : null;
        }

        return $this->foldersById[$folderId];
    }

    public function getFolderByUid(string $folderUid): ?VolumeFolder
    {
        if (! array_key_exists($folderUid, $this->folderIdsByUid)) {
            $result = $this->createFolderQuery()
                ->where('uid', $folderUid)
                ->first();

            $this->folderIdsByUid[$folderUid] = $result ? $this->hydrateFolder($result)->id : null;
        }

        $folderId = $this->folderIdsByUid[$folderUid];

        return $folderId !== null ? $this->getFolderById($folderId) : null;
    }

    /**
     * @return Collection<int, VolumeFolder>
     */
    public function findFolders(mixed $criteria = []): Collection
    {
        if (! $criteria instanceof FolderCriteria) {
            $criteria = new FolderCriteria($criteria);
        }

        $query = $this->createFolderQuery();

        $this->applyFolderConditions($query, $criteria);

        if ($criteria->order) {
            if (is_string($criteria->order)) {
                $parts = explode(' ', $criteria->order, 2);
                $query->orderBy($parts[0], $parts[1] ?? 'asc');
            } else {
                foreach ($criteria->order as $column => $direction) {
                    if (is_int($column)) {
                        $query->orderByRaw((string) $direction);
                    } else {
                        $query->orderBy($column, $direction === SORT_DESC ? 'desc' : 'asc');
                    }
                }
            }
        }

        if ($criteria->offset) {
            $query->offset($criteria->offset);
        }

        if ($criteria->limit) {
            $query->limit($criteria->limit);
        }

        return $query->get()
            ->map(fn ($result): VolumeFolder => $this->hydrateFolder($result))
            ->keyBy('id');
    }

    public function findFolder(mixed $criteria = []): ?VolumeFolder
    {
        if (! $criteria instanceof FolderCriteria) {
            $criteria = new FolderCriteria($criteria);
        }

        $criteria->limit = 1;

        return $this->findFolders($criteria)->first();
    }

    /**
     * @return array<int, VolumeFolder>
     */
    public function getAllDescendantFolders(
        VolumeFolder $parentFolder,
        string $orderBy = 'path',
        bool $withParent = true,
        bool $asTree = false,
    ): array {
        $query = $this->createFolderQuery()
            ->where('volumeId', $parentFolder->volumeId)
            ->whereNotNull('parentId');

        $grammar = $query->getGrammar();
        $table = $grammar->wrapTable(Table::VOLUMEFOLDERS);
        $parentId = $grammar->wrap('parentId');
        $query->whereRaw(<<<SQL
            id IN (
                WITH RECURSIVE folders AS (
                    SELECT id FROM $table WHERE id = ?
                    UNION
                    SELECT child.id FROM $table child
                    JOIN folders ON child.$parentId = folders.id
                )
                SELECT id FROM folders
            )
            SQL, [$parentFolder->id]);

        if ($orderBy) {
            $query->orderBy($orderBy);
        }

        if (! $withParent) {
            $query->where('id', '!=', $parentFolder->id);
        }

        $results = $query->get();
        $descendantFolders = [];

        foreach ($results as $result) {
            $folder = $this->hydrateFolder($result);
            $descendantFolders[$folder->id] = $folder;
        }

        if ($asTree) {
            return $this->buildFolderTree($descendantFolders);
        }

        return $descendantFolders;
    }

    public function getRootFolderByVolumeId(int $volumeId): ?VolumeFolder
    {
        // Pages list many volumes' root folders, so they're all fetched at once.
        if (! $this->rootFoldersLoaded) {
            $this->rootFoldersLoaded = true;
            // Trashed volumes keep their folders, but have no root folder to return. Temporary upload folders
            // belong to no volume.
            $this->findFolders(['parentId' => ':empty:'])
                ->filter(fn (VolumeFolder $folder): bool => $folder->volumeId !== null && Volumes::getVolumeById($folder->volumeId) !== null)
                ->each(fn (VolumeFolder $folder) => $this->rootFolderIds[$folder->volumeId] ??= $folder->id);
        }

        if (! array_key_exists($volumeId, $this->rootFolderIds)) {
            $volume = Volumes::getVolumeById($volumeId);

            if (! $volume) {
                return $this->rootFolderIds[$volumeId] = null;
            }

            $folder = $this->findFolder([
                'volumeId' => $volumeId,
                'parentId' => ':empty:',
            ]);

            if (! $folder) {
                $folder = new VolumeFolder;
                $folder->volumeId = $volume->id;
                $folder->parentId = null;
                $folder->name = $volume->name;
                $folder->path = '';
                $this->storeFolderModel($folder);
                $this->foldersById[$folder->id] = $folder;
                $this->folderIdsByUid[$folder->uid] = $folder->id;
            }

            $this->rootFolderIds[$volumeId] = $folder->id;
        }

        $folderId = $this->rootFolderIds[$volumeId];

        return $folderId !== null ? $this->getFolderById($folderId) : null;
    }

    public function getTotalFolders(mixed $criteria): int
    {
        if (! $criteria instanceof FolderCriteria) {
            $criteria = new FolderCriteria($criteria);
        }

        $query = DB::table(Table::VOLUMEFOLDERS);

        $this->applyFolderConditions($query, $criteria);

        return $query->count('id');
    }

    public function foldersExist(mixed $criteria = null): bool
    {
        if (! ($criteria instanceof FolderCriteria)) {
            $criteria = new FolderCriteria($criteria);
        }

        $query = DB::table(Table::VOLUMEFOLDERS);

        $this->applyFolderConditions($query, $criteria);

        return $query->exists();
    }

    /**
     * @throws FsObjectExistsException if a folder already exists with such a name
     * @throws FilesystemException if unable to create the directory on volume
     * @throws AssetException if invalid folder provided
     * @throws AssetOperationException if a {@see FolderCreating} listener prevents the creation
     */
    public function createFolder(VolumeFolder $folder): void
    {
        $parent = $this->newFolderParent($folder);

        event($event = new FolderCreating($folder));

        if (! $event->isValid) {
            throw new AssetOperationException(t('The folder couldn’t be created.'));
        }

        $this->makeFolder($folder, $parent);
    }

    /**
     * Creates a folder as part of a folder move.
     *
     * Unlike {@see createFolder()}, it doesn’t dispatch {@see FolderCreating}, so a listener can’t stop a move after
     * some of its folders were created.
     *
     * @internal
     *
     * @throws FsObjectExistsException if a folder already exists with such a name
     * @throws FilesystemException if unable to create the directory on volume
     * @throws AssetException if invalid folder provided
     */
    public function createFolderForMove(VolumeFolder $folder): void
    {
        $this->makeFolder($folder, $this->newFolderParent($folder));
    }

    /**
     * Returns the parent of a folder about to be created, after checking that the folder can be created.
     *
     * @throws FsObjectExistsException|AssetException
     */
    private function newFolderParent(VolumeFolder $folder): VolumeFolder
    {
        $parent = $folder->getParent();

        if (! $parent) {
            throw new AssetException("Folder {$folder->id} doesn’t have a parent.");
        }

        $existingFolder = $this->findFolder([
            'parentId' => $folder->parentId,
            'name' => $folder->name,
        ]);

        if ($existingFolder && (! $folder->id || $folder->id !== $existingFolder->id)) {
            throw new FsObjectExistsException(t(
                'A folder with the name “{folderName}” already exists in the volume.',
                ['folderName' => $folder->name]
            ));
        }

        return $parent;
    }

    /**
     * @throws FilesystemException if unable to create the directory on volume
     */
    private function makeFolder(VolumeFolder $folder, VolumeFolder $parent): void
    {
        $path = rtrim((string) $folder->path, '/');

        if (! $parent->getVolume()->sourceDisk()->makeDirectory($path)) {
            throw new FilesystemException("Unable to create directory at path: $path");
        }

        $this->storeFolderModel($folder);
    }

    /**
     * @return string The new folder name after cleaning it.
     *
     * @throws AssetOperationException
     * @throws FsObjectExistsException
     * @throws FsObjectNotFoundException
     */
    public function renameFolderById(int $folderId, string $newName): string
    {
        $newName = AssetsHelper::prepareAssetName($newName, false);
        $folder = $this->getFolderById($folderId);

        if (! $folder) {
            throw new AssetOperationException(t('No folder exists with the ID “{id}”', [
                'id' => $folderId,
            ]));
        }

        if (! $folder->parentId) {
            throw new AssetOperationException(t("It\u{2019}s not possible to rename the top folder of a Volume."));
        }

        if ($newName === $folder->name) {
            return $newName;
        }

        // Skip the folder itself, so it can change only the case of its name on case-insensitive databases
        $folderExists = $this->findFolders([
            'parentId' => $folder->parentId,
            'name' => $newName,
        ])->contains(fn (VolumeFolder $conflictingFolder): bool => $conflictingFolder->id !== $folder->id);

        if ($folderExists) {
            throw new FsObjectExistsException(t('A folder with the name “{folderName}” already exists in the folder.', [
                'folderName' => $newName,
            ]));
        }

        event($event = new FolderRenaming($folder, $newName));

        if (! $event->isValid) {
            throw new AssetOperationException(t('The folder couldn’t be renamed.'));
        }

        $parentFolderPath = dirname((string) $folder->path);
        $newFolderPath = (($parentFolderPath && $parentFolderPath !== '.') ? $parentFolderPath.'/' : '').$newName.'/';

        $volume = $folder->getVolume();

        $oldFolderPath = (string) $folder->path;
        $this->renameDirectoryOnDisk($volume->sourceDisk(), rtrim($oldFolderPath, '/'), rtrim($newFolderPath, '/'));

        // Transforms are stored by folder path outside the folder, so move them along with it
        $imageTransformer = app(ImageTransformer::class);
        $transformDisk = $imageTransformer->getTransformDisk($volume);
        $moveTransforms = function (string $oldPath, string $newPath) use ($imageTransformer, $transformDisk, $volume): void {
            $oldTransformPath = rtrim($imageTransformer->getTransformFolderPath($volume, $oldPath), '/');

            if ($transformDisk->directoryExists($oldTransformPath)) {
                $this->renameDirectoryOnDisk($transformDisk, $oldTransformPath, rtrim($imageTransformer->getTransformFolderPath($volume, $newPath), '/'));
            }
        };
        $moveTransforms($oldFolderPath, $newFolderPath);

        $folder->name = $newName;
        $folder->path = $newFolderPath;
        $this->storeFolderModel($folder);

        // Find the subfolders by parent ID, since their paths can differ in case from the renamed folder’s
        $disk = $volume->sourceDisk();
        $folderIds = [];
        $oldSubfolderPaths = [];
        $parentIds = [$folder->id];
        while ($parentIds) {
            array_push($folderIds, ...$parentIds);
            $childFolders = $this->findFolders(['parentId' => $parentIds]);
            $parentIds = $childFolders->map(fn (VolumeFolder $childFolder): ?int => $childFolder->id)->values()->all();

            foreach ($childFolders as $childFolder) {
                $oldChildPath = (string) $childFolder->path;
                // Take the prefix by path segment, since case variants can differ in length
                $oldPrefix = implode('/', array_slice(explode('/', $oldChildPath), 0, substr_count($oldFolderPath, '/'))).'/';
                if (mb_convert_case($oldPrefix, MB_CASE_FOLD) !== mb_convert_case($oldFolderPath, MB_CASE_FOLD)) {
                    continue;
                }

                // Keep the rest of the path as stored, so it still matches the directories below the renamed one
                $newChildPath = $newFolderPath.substr($oldChildPath, strlen($oldPrefix));

                // If the prefix differs in case, the directory only moved along with the renamed one on case-insensitive storage
                if (
                    $oldPrefix !== $oldFolderPath &&
                    (! $disk->directoryExists(rtrim($newChildPath, '/')) || $disk->directoryExists(rtrim($oldChildPath, '/')))
                ) {
                    continue;
                }

                // Transforms stored under a path that differs in case only moved along with the renamed folder’s
                // where the transform disk ignores case
                if ($oldPrefix !== $oldFolderPath) {
                    $moveTransforms($oldChildPath, $newChildPath);

                    // Its files were served under its old path, which the renamed folder’s doesn’t cover. Subfolders
                    // are found parent first, so a path already covered by one in the list is skipped
                    if (! array_any($oldSubfolderPaths, fn (string $path): bool => str_starts_with($oldChildPath, $path))) {
                        $oldSubfolderPaths[] = $oldChildPath;
                    }
                }

                $childFolder->path = $newChildPath;
                $this->storeFolderModel($childFolder);
            }
        }

        // Clear caches holding the assets’ old URLs only now, so ones rebuilt during the rename are cleared too
        Asset::find()
            ->folderId($folderIds)
            ->site('*')
            ->unique()
            ->status(null)
            ->cursor()
            ->each(fn (Asset $asset) => app(ElementCaches::class)->invalidateForElement($asset));

        event(new FolderRenamed($folder, $oldFolderPath, $oldSubfolderPaths));

        return $newName;
    }

    /**
     * @param  int|list<int>  $folderIds
     * @param  bool  $deleteDir  Whether the volume directory should be deleted along the record.
     *
     * @throws AssetOperationException if any of the folders’ assets couldn’t be deleted, in which case the folders are kept
     */
    public function deleteFoldersByIds(int|array $folderIds, bool $deleteDir = true): void
    {
        $allFolderIds = [];
        $folders = [];

        foreach ((array) $folderIds as $folderId) {
            $folder = $this->getFolderById((int) $folderId);

            if (! $folder) {
                continue;
            }

            $folders[] = $folder;
            $allFolderIds[] = $folder->id;
            $descendants = $this->getAllDescendantFolders($folder, withParent: false);
            array_push($allFolderIds, ...array_map(fn (VolumeFolder $folder): ?int => $folder->id, $descendants));
        }

        // Delete the assets before the directories, so an interrupted request
        // can't leave assets whose files are already gone
        $vetoed = false;
        $deleteAssets = function () use ($allFolderIds, $deleteDir, &$vetoed): void {
            Asset::find()
                ->folderId($allFolderIds)
                ->site('*')
                ->unique()
                ->cursor()
                ->each(function (Asset $asset) use ($deleteDir, &$vetoed): void {
                    $asset->keepFileOnDelete = ! $deleteDir;
                    if (! Elements::deleteElement($asset, true)) {
                        $vetoed = true;
                    }
                });
        };

        // The control panel deletes folders from one volume at a time. Temporary upload folders have no volume.
        $volumeId = $folders[0]->volumeId ?? null;

        if ($volumeId === null) {
            $deleteAssets();
        } else {
            VolumeOperation::for(
                $volumeId,
                implode(', ', array_map(fn (VolumeFolder $folder): string => (string) $folder->name, $folders)),
            )->scope($deleteAssets);
        }

        // Keep the folders and their files if any assets weren't deleted
        if ($vetoed) {
            throw new AssetOperationException(t('Some assets in the folder couldn’t be deleted.'));
        }

        if ($deleteDir) {
            foreach ($folders as $folder) {
                if (! $folder->path) {
                    continue;
                }

                try {
                    $folder->getVolume()->sourceDisk()->deleteDirectory(trim($folder->path, '/'));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        VolumeFolderModel::whereIn('id', $allFolderIds)->delete();
        $this->reset();

        if ($allFolderIds !== []) {
            event(new FoldersDeleted($allFolderIds));
        }
    }

    /**
     * @throws FilesystemException
     */
    public function ensureFolderByFullPathAndVolume(string $fullPath, Volume $volume, bool $justRecord = true): VolumeFolder
    {
        $parentFolder = $this->getRootFolderByVolumeId($volume->id);
        $folderModel = $parentFolder;
        $parentId = $parentFolder->id;

        $fullPath = trim($fullPath, '/\\');

        if ($fullPath !== '') {
            $parts = preg_split('/\\\\|\//', $fullPath);
            $path = '';

            while (($part = array_shift($parts)) !== null) {
                $path .= $part.'/';

                $parameters = new FolderCriteria([
                    'path' => $path,
                    'volumeId' => $volume->id,
                ]);

                if (($folderModel = $this->findFolder($parameters)) === null) {
                    $folderModel = new VolumeFolder;
                    $folderModel->volumeId = $volume->id;
                    $folderModel->parentId = $parentId;
                    $folderModel->name = $part;
                    $folderModel->path = $path;
                    $this->storeFolderModel($folderModel);
                }

                if (! $justRecord && ! $volume->sourceDisk()->makeDirectory($path)) {
                    throw new FilesystemException("Unable to create directory at path: $path");
                }

                $parentId = $folderModel->id;
            }
        }

        return $folderModel;
    }

    /**
     * Saves a folder record. Dispatches {@see FolderCreated} when it creates a new one.
     */
    public function storeFolderModel(VolumeFolder $folder): void
    {
        $isNew = ! $folder->id;

        if ($isNew) {
            $model = new VolumeFolderModel;
        } else {
            $model = VolumeFolderModel::findOrFail($folder->id);
        }

        $model->parentId = $folder->parentId;
        $model->volumeId = $folder->volumeId;
        $model->name = $folder->name;
        $model->path = $folder->path;
        $model->save();

        $folder->id = $model->id;
        $folder->uid = $model->uid;

        $this->reset();

        if ($isNew) {
            event(new FolderCreated(clone $folder));
        }
    }

    public function createFolderQuery(): Builder
    {
        return DB::table(Table::VOLUMEFOLDERS)
            ->select(['id', 'parentId', 'volumeId', 'name', 'path', 'uid']);
    }

    public function reset(): void
    {
        $this->foldersById = [];
        $this->folderIdsByUid = [];
        $this->rootFolderIds = [];
        $this->rootFoldersLoaded = false;
    }

    private function hydrateFolder(stdClass $result): VolumeFolder
    {
        $folder = new VolumeFolder((array) $result);
        $this->foldersById[$folder->id] = $folder;
        $this->folderIdsByUid[$folder->uid] = $folder->id;

        return $folder;
    }

    private function applyFolderConditions(Builder $query, FolderCriteria $criteria): void
    {
        if ($criteria->id) {
            $this->applyParam($query, 'id', $criteria->id);
        }

        if ($criteria->volumeId) {
            $this->applyParam($query, 'volumeId', $criteria->volumeId);
        }

        if ($criteria->parentId) {
            $this->applyParam($query, 'parentId', $criteria->parentId);
        }

        if ($criteria->name !== null) {
            $this->applyParam($query, 'name', $criteria->name);
        }

        if ($criteria->uid) {
            $this->applyParam($query, 'uid', $criteria->uid);
        }

        if ($criteria->path !== null) {
            $this->applyParam($query, 'path', $criteria->path);
        }
    }

    private function applyParam(Builder $query, string $column, mixed $value): void
    {
        if ($value === ':empty:') {
            $query->whereNull($column);

            return;
        }

        if ($value === 'not :empty:') {
            $query->whereNotNull($column);

            return;
        }

        if (is_array($value)) {
            $query->whereIn($column, $value);

            return;
        }

        $query->where($column, $value);
    }

    /**
     * @param  VolumeFolder[]  $folders
     * @return VolumeFolder[]
     */
    private function buildFolderTree(array $folders): array
    {
        $tree = [];

        foreach ($folders as $folder) {
            $folder->setChildren([]);
        }

        foreach ($folders as $folder) {
            if (isset($folders[$folder->parentId])) {
                $folders[$folder->parentId]->addChild($folder);
            } else {
                $tree[] = $folder;
            }
        }

        return $tree;
    }

    /**
     * @throws FilesystemException
     * @throws FsObjectNotFoundException
     */
    private function renameDirectoryOnDisk(FilesystemAdapter $disk, string $sourcePath, string $targetPath): void
    {
        $sourcePath = trim($sourcePath, '/');
        $targetPath = trim($targetPath, '/');

        if ($sourcePath === '' || ! $disk->directoryExists($sourcePath)) {
            throw new FsObjectNotFoundException("No folder exists at path: $sourcePath");
        }

        if ($targetPath === '') {
            throw new FilesystemException('New directory name cannot be empty.');
        }

        if ($targetPath === $sourcePath) {
            return;
        }

        // On case-insensitive storage, both paths point to the same directory, which would be deleted once its files
        // were moved, so move them through a temporary directory instead. Such storage lists the directory under its
        // current name only, so an entry listed under the new name means the storage is case-sensitive, and the paths
        // are separate directories that the usual move below can handle. It creates every directory before moving any
        // file, so a file in the way stops it before anything moves.
        if (mb_convert_case($targetPath, MB_CASE_FOLD) === mb_convert_case($sourcePath, MB_CASE_FOLD)) {
            $parentPath = str_contains($sourcePath, '/') ? substr($sourcePath, 0, strrpos($sourcePath, '/') + 1) : '';
            $siblings = array_map(
                fn (string $path): string => trim($path, '/'),
                [...$disk->files($parentPath), ...$disk->directories($parentPath)],
            );

            if (! in_array($targetPath, $siblings, true)) {
                // Use a short name, since appending to a long one could exceed the filesystem's name limit
                $tempPath = $parentPath.Str::random(16);
                $this->renameDirectoryOnDisk($disk, $sourcePath, $tempPath);
                $this->renameDirectoryOnDisk($disk, $tempPath, $targetPath);

                return;
            }
        }

        if (! $disk->makeDirectory($targetPath)) {
            throw new FilesystemException("Unable to create directory at path: $targetPath");
        }

        $directories = $disk->allDirectories($sourcePath);
        usort($directories, fn (string $a, string $b): int => substr_count($a, '/') <=> substr_count($b, '/'));

        foreach ($directories as $directory) {
            $targetDirectory = preg_replace(
                '/^'.preg_quote($sourcePath, '/').'(?=\/|$)/',
                $targetPath,
                trim((string) $directory, '/'),
                1,
            ) ?? trim((string) $directory, '/');

            if (! $disk->makeDirectory($targetDirectory)) {
                throw new FilesystemException("Unable to create directory at path: $targetDirectory");
            }
        }

        foreach ($disk->allFiles($sourcePath) as $file) {
            $targetFile = preg_replace(
                '/^'.preg_quote($sourcePath, '/').'(?=\/|$)/',
                $targetPath,
                trim((string) $file, '/'),
                1,
            ) ?? trim((string) $file, '/');

            if (! $disk->move($file, $targetFile)) {
                throw new FilesystemException("Unable to move $file to $targetFile");
            }
        }

        $disk->deleteDirectory($sourcePath);
    }
}
