<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset;

use Closure;
use CraftCms\Cms\Asset\Analysis\Data\ImageAnalysis;
use CraftCms\Cms\Asset\Analysis\ImageAnalyzer;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\AssetIndexStatus;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Exceptions\AssetDisallowedExtensionException;
use CraftCms\Cms\Asset\Exceptions\AssetException;
use CraftCms\Cms\Asset\Exceptions\AssetNotIndexableException;
use CraftCms\Cms\Asset\Exceptions\MissingAssetException;
use CraftCms\Cms\Asset\Exceptions\MissingVolumeFolderException;
use CraftCms\Cms\Asset\Exceptions\VolumeException;
use CraftCms\Cms\Asset\Models\AssetIndexData;
use CraftCms\Cms\Asset\Models\AssetIndexingSession;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Filesystem\Data\FsListing;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Support\Facades\Images;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Generator;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use League\Flysystem\StorageAttributes;
use RuntimeException;
use Throwable;
use Tpetry\QueryExpressions\Function\String\Concat;
use Tpetry\QueryExpressions\Value\Value;

/**
 * @since 6.0.0
 */
#[Singleton]
class AssetIndexer
{
    /** @var Collection<int, AssetIndexingSession> */
    public Collection $existingIndexingSessions {
        get => $this->getExistingIndexingSessions();
    }

    public function __construct(
        private readonly Elements $elements,
        private readonly Folders $folders,
        private readonly Volumes $volumes,
        private readonly ImageAnalyzer $imageAnalyzer,
    ) {}

    /** @return Generator<int, FsListing> */
    public function getIndexListOnVolume(Volume $volume, string $directory = ''): Generator
    {
        try {
            $fileList = $volume->sourceDisk()->listContents(trim($directory, '/'), true);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        try {
            foreach ($fileList as $listing) {
                if (! $listing instanceof StorageAttributes) {
                    continue;
                }

                $uri = trim($listing->path(), '/');
                if ($uri === '') {
                    continue;
                }

                $dirname = pathinfo($uri, PATHINFO_DIRNAME);
                if ($dirname === '.') {
                    $dirname = '';
                }

                $listing = new FsListing([
                    'dirname' => $dirname,
                    'basename' => pathinfo($uri, PATHINFO_BASENAME),
                    'type' => $listing->isDir() ? 'dir' : 'file',
                    'dateModified' => $listing->lastModified(),
                    'fileSize' => ! $listing->isDir() && method_exists($listing, 'fileSize') ? $listing->fileSize() : null,
                ]);

                $path = $listing->getUri();
                $segments = preg_split('/\\\\|\//', $path);
                $lastSegmentIndex = count($segments) - 1;

                foreach ($segments as $i => $segment) {
                    if (str_starts_with($segment, '_') && ($listing->getIsDir() || $i < $lastSegmentIndex)) {
                        continue 2;
                    }
                }

                yield $listing;
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return Collection<int, AssetIndexingSession> */
    public function getExistingIndexingSessions(): Collection
    {
        return AssetIndexingSession::query()
            ->where('isCli', false)
            ->get();
    }

    public function removeCliIndexingSessions(): int
    {
        return AssetIndexingSession::query()
            ->where('isCli', true)
            ->delete();
    }

    public function getIndexingSessionById(int $sessionId): ?AssetIndexingSession
    {
        return AssetIndexingSession::find($sessionId);
    }

    /** @param array<int|string> $volumes */
    public function startIndexingSession(
        array $volumes,
        bool $listEmptyFolders = false,
        bool $analyzeImages = false,
    ): AssetIndexingSession {
        $volumeList = [];

        foreach ($volumes as $volumeId) {
            if ($volume = $this->volumes->getVolumeById((int) $volumeId)) {
                $volumeList[] = $volume;
            }
        }

        $session = $this->createIndexingSession($volumeList, listEmptyFolders: $listEmptyFolders, analyzeImages: $analyzeImages);
        $total = 0;

        /** @var Volume $volume */
        foreach ($volumeList as $volume) {
            $fileList = $this->getIndexListOnVolume($volume);
            $total += $this->storeIndexList($fileList, $session->id, $volume);
        }

        if ($total === 0) {
            $session->processIfRootEmpty = true;
        }

        $session->totalEntries = $total;
        $session->save();

        return $session;
    }

    public function stopIndexingSession(AssetIndexingSession $session): void
    {
        $session->delete();
    }

    /** @param Volume[] $volumeList */
    public function createIndexingSession(
        array $volumeList,
        bool $isCli = false,
        bool $listEmptyFolders = false,
        bool $analyzeImages = false,
    ): AssetIndexingSession {
        $indexedVolumes = [];

        foreach ($volumeList as $volume) {
            $indexedVolumes[$volume->id] = $volume->name;
        }

        $session = new AssetIndexingSession([
            'totalEntries' => 0,
            'indexedVolumes' => Json::encode($indexedVolumes),
            'processedEntries' => 0,
            'listEmptyFolders' => $listEmptyFolders,
            'analyzeImages' => $analyzeImages,
            'actionRequired' => false,
            'isCli' => $isCli,
            'processIfRootEmpty' => false,
        ]);

        $session->save();

        return $session;
    }

    /**
     * @param  Generator  $indexList  Index list generated by `AssetIndexer::getIndexListOnVolume()`
     * @return int Number of entries inserted
     */
    public function storeIndexList(Generator $indexList, int $sessionId, Volume $volume): int
    {
        return DB::transaction(function () use ($indexList, $sessionId, $volume): int {
            $values = [];
            $inserted = 0;
            $now = Query::prepareDateForDb(now());

            /** @var FsListing $volumeListing */
            foreach ($indexList as $volumeListing) {
                if ($volumeListing->getIsDir()) {
                    $timestamp = null;
                } else {
                    $dateModified = $volumeListing->getDateModified();
                    $timestamp = $dateModified !== null ? Query::prepareDateForDb(Date::createFromTimestampUTC($dateModified)) : $now;
                }

                $values[] = [
                    'volumeId' => $volume->id,
                    'sessionId' => $sessionId,
                    'uri' => $volumeListing->getUri(),
                    'size' => $volumeListing->getFileSize(),
                    'timestamp' => $timestamp,
                    'isDir' => $volumeListing->getIsDir(),
                    'status' => AssetIndexStatus::Pending,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => Str::uuid(),
                ];

                if (count($values) === 500) {
                    $inserted += DB::table(Table::ASSETINDEXDATA)->insertOrIgnore($values);
                    $values = [];
                }
            }

            return $inserted + DB::table(Table::ASSETINDEXDATA)->insertOrIgnore($values);
        });
    }

    /**
     * @throws VolumeException if unable to index file because of volume issue
     * @throws LockTimeoutException if unable to acquire a lock
     */
    public function processIndexSession(AssetIndexingSession $indexingSession): AssetIndexingSession
    {
        $lockName = "idx--{$indexingSession->id}--";
        $indexEntry = null;

        Cache::lock($lockName, 3)->block(3, function () use ($indexingSession, &$indexEntry): void {
            $indexEntry = $this->getNextIndexEntry($indexingSession);

            if (! $indexEntry && ! $indexingSession->processIfRootEmpty) {
                if ($indexingSession->processedEntries < $indexingSession->totalEntries) {
                    $count = AssetIndexData::query()
                        ->where('sessionId', $indexingSession->id)
                        ->whereIn('status', [AssetIndexStatus::Pending, AssetIndexStatus::Processing])
                        ->count();

                    if ($count === 0) {
                        Log::info("The assetindexdata table is empty; Can't proceed with indexing.");
                        $indexingSession->forceStop = true;
                    }
                }

                return;
            }

            if ($indexEntry && ! $indexEntry->claim()) {
                $indexEntry = null;
            }
        });

        if ($indexEntry) {
            try {
                if ($indexEntry->isDir) {
                    $recordId = $this->indexFolderByEntry($indexEntry)->id;
                } else {
                    $recordId = $this->indexFileByEntry($indexEntry, analyzeImages: $indexingSession->analyzeImages)->id;
                }

                $indexEntry->transitionTo(AssetIndexStatus::Indexed, $recordId);
            } catch (AssetDisallowedExtensionException|AssetNotIndexableException) {
                $indexEntry->transitionTo(AssetIndexStatus::Skipped);
            } catch (Throwable $exception) {
                report($exception);
                $indexEntry->transitionTo(AssetIndexStatus::Failed);
            }

            $this->incrementProcessedEntryCount($indexingSession);
        }

        if ($indexingSession->processedEntries == $indexingSession->totalEntries) {
            $indexingSession->actionRequired = true;

            if ($indexingSession->processIfRootEmpty) {
                $indexingSession->processIfRootEmpty = false;
            }

            $indexingSession->save();
        }

        return $indexingSession;
    }

    /** @return string[] */
    public function getSkippedItemsForSession(AssetIndexingSession $session): array
    {
        $skippedItems = DB::table(Table::ASSETINDEXDATA)
            ->select(['volumeId', 'uri'])
            ->where('sessionId', $session->id)
            ->whereIn('status', [
                AssetIndexStatus::Skipped,
                AssetIndexStatus::Missing,
                AssetIndexStatus::Failed,
            ])
            ->get();

        $skipped = [];

        foreach ($skippedItems as $skippedItem) {
            $skipped[] = $this->volumes->getVolumeById((int) $skippedItem->volumeId)->name.'/'.$skippedItem->uri;
        }

        return $skipped;
    }

    /**
     * @return array{
     *     folders: array<int, string>,
     *     files: array<int, string>,
     * }
     *
     * @throws AssetException
     */
    public function getMissingEntriesForSession(AssetIndexingSession $session, string $path = ''): array
    {
        if (! $session->actionRequired) {
            throw new AssetException('A session must be finished before missing entries can be fetched');
        }

        $missing = [
            'folders' => [],
            'files' => [],
        ];

        $cutoff = Query::prepareDateForDb($session->dateCreated);

        $volumeList = Json::decodeIfJson($session->indexedVolumes);
        if (! $volumeList || ! is_array($volumeList)) {
            return $missing;
        }

        $volumeList = array_keys($volumeList);
        $pathPattern = strtr(rtrim($path, '/').'/', ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $whereInPath = fn (Builder $query) => $query->whereRaw(
            $query->getGrammar()->wrap('folders.path')." like ? escape '!'",
            [$pathPattern],
        );

        $missingFolders = DB::table(Table::VOLUMEFOLDERS, 'folders')
            ->select([
                'folders.path as path',
                'volumes.name as volumeName',
                'folders.id as folderId',
            ])
            ->selectSub($this->folderAssetCountQuery($session), 'assetCount')
            ->when(
                $session->listEmptyFolders,
                fn (Builder $query) => $query->selectSub($this->folderAssetCountQuery($session, true), 'missingAssetCount'),
            )
            ->leftJoin(Table::VOLUMES.' as volumes', 'volumes.id', 'folders.volumeId')
            ->where('folders.dateCreated', '<', $cutoff)
            ->whereIn('folders.volumeId', $volumeList)
            ->whereNotNull('folders.parentId')
            ->when(
                $path !== '',
                $whereInPath,
            )
            ->unless(
                $session->listEmptyFolders,
                fn (Builder $query) => $query
                    ->leftJoin(Table::ASSETINDEXDATA.' as indexData', function (JoinClause $join) use ($session): void {
                        $join->whereColumn('folders.id', 'indexData.recordId')
                            ->where('indexData.sessionId', $session->id)
                            ->where('indexData.isDir', true);
                    })
                    ->whereNull('indexData.id'),
            )
            ->get()
            ->map(fn (object $row): array => (array) $row);

        $missingFiles = DB::table(Table::ASSETS, 'assets')
            ->select([
                'folders.path as path',
                'volumes.name as volumeName',
                'assets.filename as filename',
                'assets.id as assetId',
            ])
            ->leftJoin(Table::ELEMENTS.' as elements', 'elements.id', 'assets.id')
            ->leftJoin(Table::VOLUMEFOLDERS.' as folders', 'folders.id', 'assets.folderId')
            ->leftJoin(Table::VOLUMES.' as volumes', 'volumes.id', 'assets.volumeId')
            ->leftJoin(Table::ASSETINDEXDATA.' as indexData', function (JoinClause $join) use ($session): void {
                $join->whereColumn('assets.id', 'indexData.recordId')
                    ->where('indexData.sessionId', $session->id)
                    ->where('indexData.isDir', false);
            })
            ->where('assets.dateCreated', '<', $cutoff)
            ->whereIn('assets.volumeId', $volumeList)
            ->whereNull('elements.dateDeleted')
            ->whereNull('indexData.id')
            ->when(
                $path !== '',
                $whereInPath,
            )
            ->get()
            ->map(fn (object $row): array => (array) $row);

        foreach ($missingFolders as $folder) {
            $hasAssets = (int) $folder['assetCount'];

            if ($hasAssets === 0 || ($session->listEmptyFolders && $hasAssets === (int) $folder['missingAssetCount'])) {
                $missing['folders'][$folder['folderId']] = "{$folder['volumeName']}/{$folder['path']}";
            }
        }

        foreach ($missingFiles as ['assetId' => $assetId, 'path' => $path, 'volumeName' => $volumeName, 'filename' => $filename]) {
            $missing['files'][$assetId] = "$volumeName/$path$filename";
        }

        return $missing;
    }

    private function folderAssetCountQuery(AssetIndexingSession $session, bool $missing = false): Builder
    {
        $query = DB::table(Table::ASSETS, 'countedAssets')
            ->selectRaw('count(*)')
            ->join(Table::VOLUMEFOLDERS.' as countedFolders', 'countedFolders.id', 'countedAssets.folderId')
            ->leftJoin(Table::ELEMENTS.' as countedElements', 'countedElements.id', 'countedAssets.id')
            ->whereColumn('countedAssets.volumeId', 'folders.volumeId')
            ->where('countedFolders.path', 'like', new Concat(['folders.path', new Value('%')]));

        if (! $missing) {
            return $query->whereNull('countedElements.dateDeleted');
        }

        return $query
            ->leftJoin(Table::ASSETINDEXDATA.' as countedIndexData', fn (JoinClause $join) => $join
                ->whereColumn('countedAssets.id', 'countedIndexData.recordId')
                ->where('countedIndexData.sessionId', $session->id)
                ->where('countedIndexData.isDir', false))
            ->where('countedAssets.dateCreated', '<', Query::prepareDateForDb($session->dateCreated))
            ->whereNull('countedElements.dateDeleted')
            ->whereNull('countedIndexData.id');
    }

    public function getNextIndexEntry(AssetIndexingSession $session): ?AssetIndexData
    {
        return AssetIndexData::processingClaim()->whereClaimable(AssetIndexData::query())
            ->where('sessionId', $session->id)
            ->orderBy('id')
            ->first();
    }

    public function transitionIndexEntry(
        int $entryId,
        AssetIndexStatus $status,
        ?int $recordId = null,
    ): void {
        $entry = AssetIndexData::find($entryId);

        if (! $entry) {
            throw new RuntimeException("Asset index entry $entryId does not exist.");
        }

        $entry->transitionTo($status, $recordId);
    }

    /**
     * @throws AssetDisallowedExtensionException
     * @throws MissingAssetException
     * @throws VolumeException
     */
    public function indexFile(
        Volume $volume,
        string $path,
        int $sessionId,
        bool $createIfMissing = true,
        bool $analyzeImages = false,
    ): Asset {
        $dirname = dirname($path);
        if (in_array($dirname, ['.', '/', '\\'], true)) {
            $dirname = '';
        }

        $listing = new FsListing([
            'dirname' => $dirname,
            'basename' => pathinfo($path, PATHINFO_BASENAME),
            'type' => 'file',
            'dateModified' => $volume->sourceDisk()->lastModified($path),
            'fileSize' => $volume->sourceDisk()->size($path),
        ]);

        return $this->indexFileByListing($volume, $listing, $sessionId, $createIfMissing, $analyzeImages);
    }

    /**
     * @throws AssetDisallowedExtensionException
     * @throws VolumeException
     * @throws MissingAssetException
     * @throws MissingVolumeFolderException
     */
    public function indexFileByListing(
        Volume $volume,
        FsListing $listing,
        int $sessionId,
        bool $createIfMissing = true,
        bool $analyzeImages = false,
    ): Asset {
        $indexEntry = new AssetIndexData([
            'volumeId' => $volume->id,
            'sessionId' => $sessionId,
            'uri' => $listing->getUri(),
            'size' => $listing->getFileSize(),
            'timestamp' => $listing->getDateModified(),
            'isDir' => $listing->getIsDir(),
        ]);

        return $this->indexByListing(
            $indexEntry,
            fn (): Asset => $this->indexFileByEntry($indexEntry, $createIfMissing, $analyzeImages),
        );
    }

    /**
     * @throws AssetNotIndexableException
     * @throws VolumeException
     * @throws MissingVolumeFolderException
     */
    public function indexFolderByListing(
        Volume $volume,
        FsListing $listing,
        int $sessionId,
        bool $createIfMissing = true,
    ): VolumeFolder {
        $indexEntry = new AssetIndexData([
            'volumeId' => $volume->id,
            'sessionId' => $sessionId,
            'uri' => $listing->getUri(),
            'size' => $listing->getFileSize(),
            'timestamp' => $listing->getDateModified(),
            'isDir' => $listing->getIsDir(),
        ]);

        return $this->indexByListing(
            $indexEntry,
            fn (): VolumeFolder => $this->indexFolderByEntry($indexEntry, $createIfMissing),
        );
    }

    /**
     * @template T of Asset|VolumeFolder
     *
     * @param  Closure():T  $index
     * @return T
     */
    private function indexByListing(AssetIndexData $indexEntry, Closure $index): Asset|VolumeFolder
    {
        $indexEntry->save();
        $indexEntry->transitionTo(AssetIndexStatus::Processing);

        try {
            $record = $index();
        } catch (Throwable $exception) {
            $status = match (true) {
                $exception instanceof MissingAssetException,
                $exception instanceof MissingVolumeFolderException => AssetIndexStatus::Missing,
                $exception instanceof AssetDisallowedExtensionException,
                $exception instanceof AssetNotIndexableException => AssetIndexStatus::Skipped,
                default => AssetIndexStatus::Failed,
            };

            $indexEntry->transitionTo($status);

            throw $exception;
        }

        $indexEntry->transitionTo(AssetIndexStatus::Indexed, $record->id);

        return $record;
    }

    /**
     * @throws AssetDisallowedExtensionException
     * @throws AssetNotIndexableException
     * @throws MissingAssetException
     * @throws VolumeException
     */
    public function indexFileByEntry(
        AssetIndexData $indexEntry,
        bool $createIfMissing = true,
        bool $analyzeImages = false,
    ): Asset {
        $uriPath = $indexEntry->uri;
        $dirname = dirname((string) $uriPath);

        foreach (preg_split('/\\\\|\//', $dirname) as $part) {
            if ($part[0] === '_') {
                throw new AssetNotIndexableException("File \"{$indexEntry->uri}\" is in a directory that cannot be indexed.");
            }
        }

        $extension = pathinfo((string) $indexEntry->uri, PATHINFO_EXTENSION);
        $filename = basename((string) $indexEntry->uri);

        if (preg_match(AssetsHelper::INDEX_SKIP_ITEMS_PATTERN, $filename)) {
            throw new AssetNotIndexableException("File \"{$indexEntry->uri}\" will not be indexed.");
        }

        if (! in_array(strtolower($extension), Cms::config()->assets->allowedFileExtensions, true)) {
            throw new AssetDisallowedExtensionException("File \"{$indexEntry->uri}\" was not indexed because extension \"{$extension}\" is not allowed.");
        }

        if ($dirname === '.') {
            $parentId = ':empty:';
            $path = '';
        } else {
            $parentId = false;
            $path = "$dirname/";
        }

        $folder = $this->folders->findFolder([
            'volumeId' => $indexEntry->volumeId,
            'path' => $path,
            'parentId' => $parentId,
        ]);

        if (! $folder) {
            /** @var Volume $volume */
            $volume = $this->volumes->getVolumeById($indexEntry->volumeId);
            $folder = $this->folders->ensureFolderByFullPathAndVolume($path, $volume);
        } else {
            $volume = $folder->getVolume();
        }

        $isLocalFs = $volume->sourceDisk() instanceof LocalFilesystemAdapter;

        /** @var Asset|null $asset */
        $asset = app(Assets::class)->findAcrossSites()
            ->filename(Query::escapeParam($filename))
            ->folderId($folder->id)
            ->one();

        if (! $asset) {
            if (! $createIfMissing) {
                throw new MissingAssetException($indexEntry, $volume, $folder, $filename);
            }

            $asset = new Asset;
            $asset->setVolumeId((int) $volume->id);
            $asset->folderId = $folder->id;
            $asset->folderPath = $folder->path;
            $asset->setFilename($filename);
            $asset->kind = AssetsHelper::getFileKindByExtension($filename);
        }

        $asset->size = $indexEntry->size;
        $timeModified = $indexEntry->timestamp;
        // A file that's been modified since it was last indexed may not look the same anymore
        $fileChanged = $asset->dateModified !== null
            && $timeModified !== null
            && $asset->dateModified->getTimestamp() !== $timeModified->getTimestamp();
        $isNew = ! $asset->id;
        // New and changed files are always sampled. Unchanged ones that are missing colors or metadata, or were sampled
        // before palettes, luminance, weights, or hashes were (but not inconclusively), are only sampled when asked to
        // analyze images, since a remote file has to be downloaded to sample it.
        $needsSampling = $isNew
            || $fileChanged
            || ($analyzeImages && $this->imageAnalyzer->needsSampling($asset));

        $asset->ruleset->useScenario(AssetRules::SCENARIO_INDEX);
        $tempPath = null;

        try {
            if ($isLocalFs) {
                $asset->setMimeType($asset->getMimeType());
            }

            if ($asset->kind === FileKind::Image->value) {
                $dimensions = null;
                // The file the colors are sampled from, when there's one on hand
                $localPath = null;

                if ($isLocalFs) {
                    $transformSourcePath = $asset->getImageTransformSourcePath();
                    $dimensions = ImageHelper::imageSize($transformSourcePath);
                    $localPath = $transformSourcePath;
                } else {
                    // An image that needs sampling is downloaded anyway, so its dimensions are read from the download
                    if (! $needsSampling) {
                        try {
                            $stream = $asset->getStream();

                            if (is_resource($stream)) {
                                $dimensions = ImageHelper::imageSizeByStream($stream);
                                fclose($stream);
                            }
                        } catch (VolumeException $e) {
                            Log::info($e->getMessage());
                        }
                    }

                    // A remote image is downloaded when its dimensions couldn't be read from a stream, or
                    // it needs sampling
                    if (! is_array($dimensions) || $needsSampling) {
                        $tempPath = AssetsHelper::tempFilePath(pathinfo($filename, PATHINFO_EXTENSION));
                        AssetsHelper::downloadFile($volume->sourceDisk(), $indexEntry->uri, $tempPath);
                        $dimensions = ImageHelper::imageSize($tempPath);

                        // The image driver can't load every image, such as GD with TIFFs, but the header may still have
                        // its dimensions
                        if ($dimensions === [0, 0] && ($stream = @fopen($tempPath, 'rb')) !== false) {
                            try {
                                $size = ImageHelper::imageSizeByStream($stream);

                                // Asset dimensions are stored as signed 32-bit integers
                                if (is_array($size) && count($size) === 2 && max($size) <= 0x7FFFFFFF) {
                                    $dimensions = $size;
                                }
                            } catch (Throwable) {
                                // Leave the dimensions unset, as they would've been without the header
                            } finally {
                                fclose($stream);
                            }
                        }

                        $localPath = $tempPath;

                        $asset->setMimeType(File::getMimeType($tempPath));
                    }
                }

                [$w, $h] = $dimensions;
                $asset->setWidth($w);
                $asset->setHeight($h);

                // Images that have been sampled already, even inconclusively, aren't sampled again unless the
                // file has changed
                if ($localPath !== null && $needsSampling) {
                    $sample = Images::sample($localPath);
                    $metadata = Images::metadata($localPath);
                    // What was found in a file that's changed doesn't describe it anymore
                    $asset->analysis = $fileChanged || $asset->analysis === null
                        ? ImageAnalysis::fromSample($sample, $metadata)
                        : $asset->analysis->withSample($sample)->withMetadata($metadata);
                }
                $asset->dateModified = $timeModified;

                $this->elements->saveElement($asset);

                // New and changed images are analyzed, such as for alt text, by any AI tasks that are set up, and
                // unchanged ones are too when asked. Images that aren't missing anything aren't queued.
                if ($isNew || $fileChanged || $analyzeImages) {
                    $this->imageAnalyzer->queue($asset);
                }
            } else {
                // Like colors, preview text that's been read already, even with nothing to show, isn't read again
                // unless the file has changed
                if (
                    FileKind::tryFrom($asset->kind ?? '')?->isText() &&
                    ($fileChanged || ! $asset->id || ! DB::table(Table::ASSETS)
                        ->where('id', $asset->id)
                        ->whereNotNull('previewText')
                        ->exists())
                ) {
                    $stream = $asset->getStream();

                    try {
                        $asset->previewText = AssetsHelper::previewText((string) fread($stream, AssetsHelper::PREVIEW_TEXT_SOURCE_LENGTH));
                    } finally {
                        fclose($stream);
                    }
                }

                $asset->dateModified = $timeModified;
                $this->elements->saveElement($asset);
            }
        } catch (Throwable $exception) {
            Log::info($exception->getMessage());
        } finally {
            if ($tempPath !== null && file_exists($tempPath)) {
                File::delete($tempPath);
            }
        }

        return $asset;
    }

    /**
     * @throws VolumeException
     * @throws AssetNotIndexableException
     * @throws MissingVolumeFolderException
     */
    public function indexFolderByEntry(AssetIndexData $indexEntry, bool $createIfMissing = true): VolumeFolder
    {
        if ($indexEntry->uri !== null) {
            foreach (preg_split('/\\\\|\//', $indexEntry->uri) as $part) {
                if ($part[0] === '_') {
                    throw new AssetNotIndexableException("The directory \"{$indexEntry->uri}\" cannot be indexed.");
                }
            }
        }

        $folder = $this->folders->findFolder([
            'path' => "$indexEntry->uri/",
            'volumeId' => $indexEntry->volumeId,
        ]);

        /** @var Volume $volume */
        $volume = $this->volumes->getVolumeById($indexEntry->volumeId);

        if (! $folder && ! $createIfMissing) {
            throw new MissingVolumeFolderException($indexEntry, $volume, $indexEntry->uri);
        }

        return $this->folders->ensureFolderByFullPathAndVolume($indexEntry->uri ?? '', $volume);
    }

    private function incrementProcessedEntryCount(AssetIndexingSession $session): void
    {
        $lockName = "idx--update-{$session->id}--";

        Cache::lock($lockName, 5)->block(5, function () use ($session): void {
            $session->refresh();
            $session->increment('processedEntries');
        });
    }
}
