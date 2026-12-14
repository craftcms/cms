<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset;

use Closure;
use CraftCms\Cms\Asset\Contracts\AssetPreviewHandlerInterface;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Events\AssetReplaced;
use CraftCms\Cms\Asset\Events\AssetReplacing;
use CraftCms\Cms\Asset\Events\PreviewHandlerResolving;
use CraftCms\Cms\Asset\Events\ThumbUrlResolving;
use CraftCms\Cms\Asset\Exceptions\AssetDisallowedExtensionException;
use CraftCms\Cms\Asset\Exceptions\AssetNotPreviewableException;
use CraftCms\Cms\Asset\Exceptions\AssetOperationException;
use CraftCms\Cms\Asset\Exceptions\VolumeException;
use CraftCms\Cms\Asset\PreviewHandlers\Image as ImagePreview;
use CraftCms\Cms\Asset\PreviewHandlers\Pdf;
use CraftCms\Cms\Asset\PreviewHandlers\Text;
use CraftCms\Cms\Asset\PreviewHandlers\Video;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Scoped]
class Assets
{
    /** @var array<string, DatabaseTransactionRecord> */
    private array $reservedDestinations = [];

    /** @var WeakMap<DatabaseTransactionRecord, list<Closure>> */
    private WeakMap $overwriteRollbacks;

    /** @var array<int|string, VolumeFolder> */
    private array $userTempFolders = [];

    /**
     * Thumbnail URLs that `ThumbUrlResolving` listeners resolved while preloading, keyed by size and mode.
     * A null URL means no listener set one, so the thumbnail is transformed.
     *
     * @var WeakMap<Asset, array<string, string|null>>
     */
    private WeakMap $preloadedThumbUrls;

    public function __construct(
        private readonly Folders $folders,
        private readonly Elements $elements,
        private readonly AssetTransformers $assetTransformers,
    ) {
        $this->preloadedThumbUrls = new WeakMap;
        $this->overwriteRollbacks = new WeakMap;
    }

    /**
     * Returns an asset by its ID.
     *
     * If no site ID is passed, the asset will be returned in the requested site if it exists there,
     * or in another site it exists in otherwise (e.g. for volumes with custom propagation).
     */
    public function getAssetById(int $assetId, ?int $siteId = null): ?Asset
    {
        if ($siteId !== null) {
            return $this->elements->getElementById($assetId, Asset::class, $siteId);
        }

        /** @var Asset|null */
        return $this->findAcrossSites()->id($assetId)->one();
    }

    /**
     * Returns an asset query that isn't limited to a single site.
     *
     * Each asset will be returned once, in the requested site if it exists there, or in another site
     * it exists in otherwise (e.g. for volumes with custom propagation).
     *
     * @return AssetQuery<Asset>
     */
    public function findAcrossSites(): AssetQuery
    {
        $preferredSite = app(RequestedSite::class)->get() ?? Sites::getCurrentSite();

        return Asset::find()
            ->site('*')
            ->preferSites([$preferredSite->id])
            ->unique();
    }

    public function replacementLock(VolumeFolder $folder, string $filename): Lock
    {
        return Cache::lock($this->destinationKey($folder, $filename), 3600);
    }

    private function destinationKey(VolumeFolder $folder, string $filename): string
    {
        $volume = $folder->getVolume();
        $path = mb_strtolower($volume->getSubpath().$folder->path.$filename);

        return 'asset-replacement:'.hash('sha256', $volume->getResolvedDisk().':'.$path);
    }

    public function findConflictingAsset(int $folderId, string $filename): ?Asset
    {
        $candidates = $this->filenameCandidates($folderId, $filename);
        $id = $candidates->search($filename, strict: true);
        if ($id === false) {
            $lower = mb_strtolower($filename);
            $id = $candidates->search(fn (string $name) => mb_strtolower($name) === $lower);
        }
        if ($id === false) {
            return null;
        }

        $query = $this->findAcrossSites()->status(null)->folderId($folderId)->id($id);

        return $query->one() ?? $query->archived()->one();
    }

    /** @return Collection<int, string> */
    private function filenameCandidates(int $folderId, string $pattern): Collection
    {
        // SQLite's LIKE only folds ASCII. Let PHP compare the non-ASCII characters.
        if (DB::isSqlite()) {
            $pattern = preg_replace('/[^\x00-\x7f]+/', '%', $pattern);
        }

        return DB::table(Table::ASSETS, 'assets')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', 'assets.id')
            ->where('assets.folderId', $folderId)
            ->whereNull('elements.dateDeleted')
            ->whereLike('assets.filename', $pattern)
            ->pluck('assets.filename', 'assets.id');
    }

    public function getTotalAssets(mixed $criteria = null): int
    {
        if ($criteria instanceof AssetQuery) {
            return $criteria->count();
        }

        $query = Asset::find();

        if ($criteria) {
            Typecast::configure($query, $criteria);
        }

        return $query->count();
    }

    public function replaceAssetFile(Asset $asset, string $pathOnServer, string $filename, ?string $mimeType = null): void
    {
        event($event = new AssetReplacing(
            asset: $asset,
            replaceWith: $pathOnServer,
            filename: $filename,
        ));

        $filename = $event->filename;

        // The filename may be the asset's current one, which won't get validated when saving
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($extension, Cms::config()->assets->allowedFileExtensions, true)) {
            throw new AssetDisallowedExtensionException(t('“{extension}” is not an allowed file extension.', [
                'extension' => $extension,
            ]));
        }

        $asset->tempFilePath = $pathOnServer;
        $asset->newFilename = $filename;
        $asset->setMimeType(File::getMimeType($pathOnServer, checkExtension: false) ?? $mimeType);
        $asset->uploaderId = currentUser()?->getCraftUserId();
        $asset->avoidFilenameConflicts = true;
        $asset->ruleset->useScenario(AssetRules::SCENARIO_REPLACE);
        if (! $this->elements->saveElement($asset)) {
            if ($asset->errors()->isEmpty()) {
                $asset->errors()->add('filename', t('Couldn’t save {type}.', ['type' => Asset::displayName()]));
            }

            return;
        }

        event(new AssetReplaced(
            asset: $asset,
            filename: $filename,
        ));
    }

    public function moveAsset(Asset $asset, VolumeFolder $folder, string $filename = ''): bool
    {
        $filename = $asset->filenameWithExtension($filename);
        $folderChanging = $asset->folderId != $folder->id;
        $filenameChanging = $filename !== '' && $filename !== $asset->getFilename();

        if (! $folderChanging && ! $filenameChanging) {
            return true;
        }

        if ($folderChanging) {
            $asset->newFolderId = $folder->id;
        }

        if ($filenameChanging) {
            $asset->newFilename = $filename;
            $asset->ruleset->useScenario(AssetRules::SCENARIO_FILEOPS);
        } else {
            $asset->ruleset->useScenario(AssetRules::SCENARIO_MOVE);
        }

        return $this->elements->saveElement($asset);
    }

    /** @internal */
    public function releaseAfterTransaction(Lock $lock): void
    {
        DB::afterRollBack($lock->release(...));
        DB::afterCommit($lock->release(...));
    }

    private function rootTransaction(): ?DatabaseTransactionRecord
    {
        $connection = DB::connection()->getName();

        return app('db.transactions')->callbackApplicableTransactions()
            ->first(fn (DatabaseTransactionRecord $record) => $record->connection === $connection);
    }

    /** @internal */
    public function hasOuterTransaction(): bool
    {
        return $this->rootTransaction()->level < DB::transactionLevel();
    }

    /** @internal */
    public function hasPendingOverwrites(): bool
    {
        return ! empty($this->overwriteRollbacks[$this->rootTransaction()]);
    }

    /** @internal */
    public function onOverwriteRollback(Closure $restore): void
    {
        // Laravel rolls back sibling saves in registration order. For A → B → C, restore B before A.
        $transaction = $this->rootTransaction();
        $this->overwriteRollbacks[$transaction] ??= [];
        $this->overwriteRollbacks[$transaction][] = $restore;
        DB::afterRollBack(function () use ($transaction) {
            $restore = array_pop($this->overwriteRollbacks[$transaction]);
            $restore();
        });
    }

    /** @internal Returns the cleanup to run when the element save finishes. */
    public function reserveSaveDestinations(AssetRules $rules): ?Closure
    {
        // The move controller keeps its reservation through a possible forced retry.
        if ($rules->lockDestination !== null || $rules->replaceLocation !== null) {
            return null;
        }

        $transaction = $this->rootTransaction();
        $locks = [];
        $rules->lockDestination = function (string $filename, VolumeFolder $folder) use ($transaction, &$locks): bool {
            $key = $this->destinationKey($folder, $filename);
            if (isset($locks[$key]) || ($transaction !== null && ($this->reservedDestinations[$key] ?? null) === $transaction)) {
                return true;
            }

            $lock = $this->replacementLock($folder, $filename);
            if (! $lock->get()) {
                return false;
            }

            $locks[$key] = $lock;

            return true;
        };

        return function () use ($rules, $transaction, &$locks): void {
            $rules->lockDestination = null;
            foreach ($locks as $key => $lock) {
                if ($transaction !== null) {
                    $this->reservedDestinations[$key] = $transaction;
                }
                $release = function () use ($key, $lock) {
                    unset($this->reservedDestinations[$key]);
                    $lock->release();
                };
                DB::afterRollBack($release);
                DB::afterCommit($release);
            }
        };
    }

    /**
     * Let the filesystem overwrite the authorized destination as part of the move.
     * Deleting it first would lose the file if validation or the move failed.
     *
     * @internal The filename must already be cleaned and authorized for replacement.
     */
    public function moveAssetOverFile(Asset $asset, int $folderId, string $filename): bool
    {
        /** @var AssetRules $rules */
        $rules = $asset->ruleset;
        $rules->replaceLocation = $asset->newLocation = "{folder:$folderId}$filename";

        try {
            return DB::transaction(fn () => $this->elements->saveElement($asset));
        } finally {
            $rules->replaceLocation = null;
        }
    }

    /**
     * Loads the transform indexes for assets' thumbnails up front, so they aren't looked up one at a time.
     *
     * When `ThumbUrlResolving` has listeners, it's triggered for each asset and size here instead of in
     * {@see getThumbUrl()}, and only the thumbnails that no listener set a URL for are preloaded.
     *
     * @param  list<Asset>  $assets
     * @param  list<int|array{int, int}>  $sizes  The sizes of square thumbnails, or their widths and heights
     */
    public function preloadThumbs(array $assets, array $sizes, ImageTransformMode $mode = ImageTransformMode::Fit): void
    {
        $assets = array_values(array_filter($assets, fn (Asset $asset): bool => $asset::class === Asset::class
            && ! $asset->isFolder
            && empty($asset->getFieldLayout()->thumbSources)));

        $sizes = array_map(fn (int|array $size): array => is_array($size) ? $size : [$size, $size], $sizes);
        $hasListeners = Event::hasListeners(ThumbUrlResolving::class);

        $this->assetTransformers->preload($assets, function (Asset $asset) use ($sizes, $mode, $hasListeners): array {
            $transforms = [];

            foreach ($sizes as [$width, $height]) {
                if ($hasListeners) {
                    $url = $this->resolveThumbUrlOverride($asset, $width, $height, $mode);
                    $this->preloadedThumbUrls[$asset] = [
                        ...$this->preloadedThumbUrls[$asset] ?? [],
                        "{$width}x{$height}:{$mode->value}" => $url,
                    ];

                    if ($url !== null) {
                        continue;
                    }
                }

                $transforms[] = [
                    'width' => $width,
                    'height' => $height,
                    'mode' => $mode->value,
                ];
            }

            return $transforms;
        });
    }

    /** @return array{int, int} */
    public function getThumbDimensions(Asset $asset, int $size): array
    {
        if ($size % 128 !== 0 && $asset->getWidth() && $asset->getHeight()) {
            return AssetsHelper::scaledDimensions((int) $asset->getWidth(), (int) $asset->getHeight(), $size, $size);
        }

        return [$size, $size];
    }

    public function getThumbUrl(Asset $asset, int $width, ?int $height = null, bool $iconFallback = true, ImageTransformMode $mode = ImageTransformMode::Crop): ?string
    {
        $height ??= $width;
        $preloadedUrls = $this->preloadedThumbUrls[$asset] ?? [];
        $key = "{$width}x{$height}:{$mode->value}";
        $url = array_key_exists($key, $preloadedUrls)
            ? $preloadedUrls[$key]
            : $this->resolveThumbUrlOverride($asset, $width, $height, $mode);

        if ($url !== null) {
            return $url;
        }

        $extension = $asset->getExtension();

        try {
            $url = $this->assetTransformers->transform($asset, [
                'width' => $width,
                'height' => $height,
                'mode' => $mode->value,
            ])->url;
        } catch (NotSupportedException|FilesystemException) {
            return $iconFallback ? self::iconUrl($extension) : null;
        }

        return AssetsHelper::revUrl($url, $asset, fsOnly: true);
    }

    /**
     * Returns the thumbnail URL a `ThumbUrlResolving` listener set, if any.
     */
    private function resolveThumbUrlOverride(Asset $asset, int $width, int $height, ImageTransformMode $mode): ?string
    {
        event($event = new ThumbUrlResolving(
            asset: $asset,
            width: $width,
            height: $height,
            mode: $mode,
        ));

        return $event->url;
    }

    /**
     * Returns the URL of a file icon, in the variant for the control panel
     * theme that's showing, since icon responses are cached by URL.
     */
    private static function iconUrl(string $extension): string
    {
        return Url::actionUrl('assets/icon', array_filter([
            'extension' => $extension,
            'theme' => Theme::resolveFor(currentUserElement()) === Theme::Dark ? Theme::Dark->value : null,
        ]));
    }

    /**
     * @throws AssetNotPreviewableException if a preview URL can't be generated for the asset
     */
    public function getImagePreviewUrl(Asset $asset, int $maxWidth, int $maxHeight): string
    {
        $isWebSafe = ImageHelper::isWebSafe($asset->getExtension());
        $originalWidth = (int) $asset->getWidth();
        $originalHeight = (int) $asset->getHeight();
        [$width, $height] = AssetsHelper::scaledDimensions((int) $asset->getWidth(), (int) $asset->getHeight(), $maxWidth, $maxHeight);

        if (
            ! $isWebSafe ||
            ! $asset->getVolume()->sourceHasUrls() ||
            $originalWidth > $width ||
            $originalHeight > $height
        ) {
            $transform = [
                'width' => $width,
                'height' => $height,
                'mode' => 'crop',
            ];
        } else {
            $transform = null;
        }

        try {
            $url = $transform !== null
                ? $this->assetTransformers->withImmediateTransforms(
                    fn (): string => $this->assetTransformers->transform($asset, $transform)->url,
                )
                : $asset->getUrl();
        } catch (NotSupportedException) {
            return self::iconUrl($asset->getExtension());
        }

        if (! $url) {
            throw new AssetNotPreviewableException("A preview URL couldn't be generated for the asset.");
        }

        return AssetsHelper::revUrl($url, $asset, fsOnly: true);
    }

    /**
     * @throws AssetOperationException
     * @throws RuntimeException
     */
    public function getNameReplacementInFolder(string $originalFilename, int $folderId): string
    {
        $folder = $this->folders->getFolderById($folderId);

        if (! $folder) {
            throw new InvalidArgumentException("Invalid folder ID: $folderId");
        }

        $volume = $folder->getVolume();
        $extension = pathinfo($originalFilename, PATHINFO_EXTENSION);

        $buildFilename = function (string $name, string $suffix = '') use ($extension) {
            $maxLength = 255 - strlen($suffix);
            if ($extension !== '') {
                $maxLength -= strlen($extension) + 1;
            }
            if (strlen($name) > $maxLength) {
                $name = substr($name, 0, $maxLength);
            }

            return $name.$suffix;
        };

        $baseFileName = $buildFilename(pathinfo($originalFilename, PATHINFO_FILENAME));

        $dbFileList = $this->filenameCandidates($folderId, $baseFileName.'%'.($extension !== '' ? ".$extension" : ''));

        $potentialConflicts = [];

        foreach ($dbFileList as $filename) {
            $potentialConflicts[mb_strtolower((string) $filename)] = true;
        }

        $canUse = static fn ($filenameToTest) => ! isset($potentialConflicts[mb_strtolower((string) $filenameToTest)])
            && ! $volume->sourceDisk()->exists($folder->path.$filenameToTest);

        if ($canUse($originalFilename)) {
            return $originalFilename;
        }

        if (preg_match('/.*_\d{4}-\d{2}-\d{2}-\d{6}$/', $baseFileName, $matches)) {
            $base = $baseFileName;
        } else {
            $timestamp = now('UTC')->format('Y-m-d-His');
            $base = $buildFilename($baseFileName, '_'.$timestamp);
        }

        $base = $buildFilename($base, sprintf('_%s', Str::random(4)));

        $increment = 0;

        while (true) {
            $suffix = $increment ? "_$increment" : '';
            $newFilename = $buildFilename($base, $suffix).($extension !== '' ? ".$extension" : '');

            if ($canUse($newFilename)) {
                break;
            }

            if ($increment === 50) {
                throw new AssetOperationException(t('Could not find a suitable replacement filename for “{filename}”.', [
                    'filename' => $originalFilename,
                ]));
            }

            $increment++;
        }

        return $newFilename;
    }

    public function getAssetPreviewHandler(Asset $asset): ?AssetPreviewHandlerInterface
    {
        event($event = new PreviewHandlerResolving(asset: $asset));

        if ($event->previewHandler instanceof AssetPreviewHandlerInterface) {
            return $event->previewHandler;
        }

        return match ($asset->kind) {
            FileKind::Image->value => new ImagePreview($asset),
            FileKind::Pdf->value => new Pdf($asset),
            FileKind::Video->value => new Video($asset),
            FileKind::Html->value, FileKind::Javascript->value, FileKind::Json->value, FileKind::Markdown->value, FileKind::Php->value, FileKind::Text->value, FileKind::Xml->value => new Text($asset),
            default => null,
        };
    }

    /**
     * @throws RuntimeException
     */
    public function getTempAssetUploadDisk(): FilesystemAdapter
    {
        $disk = Storage::disk(Cms::config()->assets->getTempUploadDisk());

        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The temporary asset upload disk did not resolve to a Laravel filesystem adapter.');
        }

        return $disk;
    }

    /** @return AssetQuery<Asset> */
    public function createTempAssetQuery(): AssetQuery
    {
        return new AssetQuery()->volumeId(':empty:');
    }

    /**
     * @throws VolumeException
     */
    public function getUserTemporaryUploadFolder(?User $user = null): VolumeFolder
    {
        $user ??= currentUserElement();
        $cacheKey = $user->id ?? '__GUEST__';

        if (isset($this->userTempFolders[$cacheKey])) {
            return $this->userTempFolders[$cacheKey];
        }

        $folders = $this->folders;

        if ($user) {
            $folderName = "user_{$user->id}";
        } elseif (app()->runningInConsole()) {
            $folderName = 'temp_'.sha1((string) now()->getTimestamp());
        } else {
            $folderName = 'user_'.sha1(session()->id());
        }

        $volumeTopFolder = $folders->findFolder([
            'volumeId' => ':empty:',
            'parentId' => ':empty:',
        ]);

        if (! $volumeTopFolder) {
            $volumeTopFolder = new VolumeFolder;
            $volumeTopFolder->name = t('Temporary Uploads');
            $folders->storeFolderModel($volumeTopFolder);
        }

        $folder = $folders->findFolder([
            'name' => $folderName,
            'parentId' => $volumeTopFolder->id,
        ]);

        if (! $folder) {
            $folder = new VolumeFolder;
            $folder->parentId = $volumeTopFolder->id;
            $folder->name = $folderName;
            $folder->path = $folderName.'/';
            $folders->storeFolderModel($folder);
        }

        $disk = $this->getTempAssetUploadDisk();

        try {
            if (! $disk->directoryExists($folderName) && ! $disk->makeDirectory($folderName)) {
                throw new VolumeException('Unable to create directory for temporary uploads.');
            }
        } catch (Throwable) {
            throw new VolumeException('Unable to create directory for temporary uploads.');
        }

        $folder->name = t('Temporary Uploads');

        return $this->userTempFolders[$cacheKey] = $folder;
    }

    public function reset(): void
    {
        $this->userTempFolders = [];
    }
}
