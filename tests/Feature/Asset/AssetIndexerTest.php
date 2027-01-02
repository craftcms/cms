<?php

declare(strict_types=1);

use CraftCms\Cms\Ai\AiTasks;
use CraftCms\Cms\Ai\Settings;
use CraftCms\Cms\Asset\Analysis\Jobs\AnalyzeImage;
use CraftCms\Cms\Asset\AssetIndexer;
use CraftCms\Cms\Asset\Data\Volume as VolumeData;
use CraftCms\Cms\Asset\Enums\AssetIndexStatus;
use CraftCms\Cms\Asset\Exceptions\AssetException;
use CraftCms\Cms\Asset\Exceptions\MissingAssetException;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\AssetIndexData;
use CraftCms\Cms\Asset\Models\AssetIndexingSession;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Filesystem\Data\FsListing;
use CraftCms\Cms\Support\Facades\AssetIndexer as AssetIndexerFacade;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Tests\Support\Ai\CaptionImageTask;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalFlysystemAdapter;

beforeEach(function (): void {
    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-indexer-test/test-disk'),
    ]);

    $this->indexer = app(AssetIndexer::class);
    $this->volumes = app(Volumes::class);
});

it('is a singleton', function (): void {
    expect(AssetIndexerFacade::getFacadeRoot())->toBe(app(AssetIndexer::class));
    expect($this->indexer)->toBe(app(AssetIndexer::class));
});

it('can create an indexing session', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession(
        volumeList: [$volumeData],
        isCli: true,
        listEmptyFolders: false,
    );

    expect($session)->toBeInstanceOf(AssetIndexingSession::class);
    expect($session->id)->not()->toBeNull();
    expect($session->totalEntries)->toBe(0);
    expect($session->processedEntries)->toBe(0);
    expect($session->isCli)->toBeTrue();
    expect($session->listEmptyFolders)->toBeFalse();
    expect($session->actionRequired)->toBeFalse();
    expect($session->toArray())->toMatchArray([
        'skippedEntries' => [],
        'missingEntries' => [],
        'forceStop' => false,
    ]);

    expect(AssetIndexingSession::find($session->id))->not()->toBeNull();
});

it('can get an indexing session by id', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    $found = $this->indexer->getIndexingSessionById($session->id);

    expect($found)->toBeInstanceOf(AssetIndexingSession::class);
    expect($found->id)->toBe($session->id);
});

it('returns null for non-existent indexing session', function (): void {
    expect($this->indexer->getIndexingSessionById(999999))->toBeNull();
});

it('can get existing non-cli indexing sessions', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $this->indexer->createIndexingSession([$volumeData], isCli: false);
    $this->indexer->createIndexingSession([$volumeData], isCli: true);

    $sessions = $this->indexer->getExistingIndexingSessions();

    expect($sessions)->toHaveCount(1);
    expect($sessions[0]->isCli)->toBeFalse();
});

it('can remove cli indexing sessions', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $this->indexer->createIndexingSession([$volumeData], isCli: false);

    expect(AssetIndexingSession::count())->toBe(3);

    $removed = $this->indexer->removeCliIndexingSessions();

    expect($removed)->toBe(2);
    expect(AssetIndexingSession::count())->toBe(1);
});

it('can stop an indexing session', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    expect(AssetIndexingSession::find($session->id))->not()->toBeNull();

    $this->indexer->stopIndexingSession($session);

    expect(AssetIndexingSession::find($session->id))->toBeNull();
});

it('can store an index list from a generator', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    $listings = createIndexerTestListings();

    $count = $this->indexer->storeIndexList($listings, $session->id, $volumeData);

    expect($count)->toBe(3);
    expect(AssetIndexData::where('sessionId', $session->id)->count())->toBe(3);

    $entries = AssetIndexData::where('sessionId', $session->id)->orderBy('id')->get();

    expect($entries[0]->uri)->toBe('images');
    expect($entries[0]->isDir)->toBeTrue();

    expect($entries[1]->uri)->toBe('images/photo.jpg');
    expect($entries[1]->isDir)->toBeFalse();

    expect($entries[2]->uri)->toBe('document.pdf');
    expect($entries[2]->isDir)->toBeFalse();
});

it('stores bounded batches in order with one timestamp', function (int $total): void {
    $this->freezeSecond();
    $volume = resolveIndexerVolumeData(createIndexerTestVolume());
    $session = $this->indexer->createIndexingSession([$volume]);
    $started = now();
    $listings = (function () use ($total) {
        for ($i = 0; $i < $total; $i++) {
            if ($i === 1000) {
                expect(AssetIndexData::count())->toBeGreaterThan(0);
                $this->travel(1)->second();
            }
            yield new FsListing(['basename' => ($i % 1000).'.txt', 'type' => 'file']);
        }
    })();

    expect($this->indexer->storeIndexList($listings, $session->id, $volume))->toBe($total);
    $entries = AssetIndexData::orderBy('id')->get();
    expect($entries->pluck('uri')->all())->toBe(array_map(fn ($i) => ($i % 1000).'.txt', $total ? range(0, $total - 1) : []));
    expect($entries->pluck('dateCreated')->map->getTimestamp()->unique()->all())->toBe($total ? [$started->getTimestamp()] : []);
})->with([0, 1003]);

it('rolls back earlier batches when listing or database work fails', function (bool $databaseFailure): void {
    $volume = resolveIndexerVolumeData(createIndexerTestVolume());
    $session = $this->indexer->createIndexingSession([$volume]);
    $listings = (function () use ($databaseFailure) {
        for ($i = 0; $i < 1000; $i++) {
            yield new FsListing(['basename' => "$i.txt", 'type' => 'file']);
        }
        expect(AssetIndexData::count())->toBeGreaterThan(0);
        if ($databaseFailure) {
            DB::statement('SELECT * FROM nonexistent_asset_index_table');
        }
        throw new RuntimeException('Listing failed');
    })();

    expect(fn () => $this->indexer->storeIndexList($listings, $session->id, $volume))
        ->toThrow($databaseFailure ? QueryException::class : RuntimeException::class, $databaseFailure ? 'nonexistent_asset_index_table' : 'Listing failed');
    expect(AssetIndexData::count())->toBe(0);
})->with([false, true]);

it('can get the next index entry', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);

    $entry = $this->indexer->getNextIndexEntry($session);

    expect($entry)->toBeInstanceOf(AssetIndexData::class);
    expect($entry->uri)->toBe('images');
    expect($entry->isDir)->toBeTrue();
    expect($entry->status)->toBe(AssetIndexStatus::Pending);
});

it('returns null when no more index entries', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    expect($this->indexer->getNextIndexEntry($session))->toBeNull();
});

it('can transition an index entry', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);

    $entry = $this->indexer->getNextIndexEntry($session);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Processing);

    expect(AssetIndexData::findOrFail($entry->id)->status)->toBe(AssetIndexStatus::Processing);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Indexed, 42);

    $updated = AssetIndexData::findOrFail($entry->id);
    expect($updated->status)->toBe(AssetIndexStatus::Indexed)
        ->and($updated->recordId)->toBe(42);
});

it('rejects invalid index entry transitions', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);

    $entry = $this->indexer->getNextIndexEntry($session);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Indexed, 42);
})->throws(LogicException::class, 'cannot transition from pending to indexed');

it('requires a record ID when an entry is indexed', function (): void {
    $volume = createIndexerTestVolume();
    $session = $this->indexer->createIndexingSession([resolveIndexerVolumeData($volume)]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, resolveIndexerVolumeData($volume));
    $entry = $this->indexer->getNextIndexEntry($session);
    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Processing);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Indexed);
})->throws(LogicException::class, 'require a record ID');

it('skips completed and in-progress entries when getting next entry', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);

    $first = $this->indexer->getNextIndexEntry($session);
    $this->indexer->transitionIndexEntry($first->id, AssetIndexStatus::Processing);

    $second = $this->indexer->getNextIndexEntry($session);
    expect($second->id)->not()->toBe($first->id);
    expect($second->uri)->toBe('images/photo.jpg');
});

it('reclaims entries abandoned while processing', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);
    $first = $this->indexer->getNextIndexEntry($session);
    $this->indexer->transitionIndexEntry($first->id, AssetIndexStatus::Processing);

    $this->travel(299)->seconds();
    expect($this->indexer->getNextIndexEntry($session)->id)->not->toBe($first->id);

    $this->travel(2)->seconds();
    $reclaimed = $this->indexer->getNextIndexEntry($session);
    expect($reclaimed->id)->toBe($first->id)
        ->and($reclaimed->claim())->toBeTrue()
        ->and($reclaimed->status)->toBe(AssetIndexStatus::Processing)
        ->and($reclaimed->claim())->toBeFalse();
});

it('rejects a second claim for the same entry', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);
    $entry = $this->indexer->getNextIndexEntry($session);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Processing);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Processing);
})->throws(LogicException::class, 'cannot transition from processing to processing');

it('can retry failed and missing entries', function (AssetIndexStatus $status): void {
    $volume = createIndexerTestVolume();
    $session = $this->indexer->createIndexingSession([resolveIndexerVolumeData($volume)]);
    $entry = AssetIndexData::create([
        'sessionId' => $session->id,
        'volumeId' => $volume->id,
        'status' => $status,
        'recordId' => 42,
    ]);

    $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Pending);

    expect($entry->refresh()->status)->toBe(AssetIndexStatus::Pending)
        ->and($entry->recordId)->toBeNull();
})->with([AssetIndexStatus::Failed, AssetIndexStatus::Missing]);

it('can get non-indexed terminal items for a session', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $this->indexer->storeIndexList(createIndexerTestListings(), $session->id, $volumeData);

    foreach ([AssetIndexStatus::Skipped, AssetIndexStatus::Missing, AssetIndexStatus::Failed] as $status) {
        $entry = $this->indexer->getNextIndexEntry($session);
        $this->indexer->transitionIndexEntry($entry->id, AssetIndexStatus::Processing);
        $this->indexer->transitionIndexEntry($entry->id, $status);
    }

    $skipped = $this->indexer->getSkippedItemsForSession($session);

    expect($skipped)->toHaveCount(3);
});

it('persists direct indexing success', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('direct.txt', 'content');
    $listing = new FsListing([
        'dirname' => '',
        'basename' => 'direct.txt',
        'type' => 'file',
        'fileSize' => 7,
        'dateModified' => time(),
    ]);

    try {
        $asset = $this->indexer->indexFileByListing($volumeData, $listing, $session->id);
        $entry = AssetIndexData::where('sessionId', $session->id)->where('uri', 'direct.txt')->firstOrFail();

        expect($entry->status)->toBe(AssetIndexStatus::Indexed)
            ->and($entry->recordId)->toBe($asset->id);
    } finally {
        $volumeData->sourceDisk()->delete('direct.txt');
    }
});

it('persists missing direct index entries before rethrowing', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $listing = new FsListing([
        'dirname' => '',
        'basename' => 'missing.txt',
        'type' => 'file',
        'fileSize' => 7,
        'dateModified' => time(),
    ]);

    expect(fn () => $this->indexer->indexFileByListing($volumeData, $listing, $session->id, createIfMissing: false))
        ->toThrow(MissingAssetException::class);

    expect(AssetIndexData::where('sessionId', $session->id)->where('uri', 'missing.txt')->value('status'))
        ->toBe(AssetIndexStatus::Missing);
});

it('throws when getting missing entries for unfinished session', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    $this->indexer->getMissingEntriesForSession($session);
})->throws(AssetException::class, 'A session must be finished before missing entries can be fetched');

it('returns empty missing entries for finished session with no actual content', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);
    $session->actionRequired = true;

    $missing = $this->indexer->getMissingEntriesForSession($session);

    expect($missing)->toHaveKey('folders');
    expect($missing)->toHaveKey('files');
    expect($missing['folders'])->toBeEmpty();
    expect($missing['files'])->toBeEmpty();
});

it('finds missing entries with a fixed number of queries', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $rootFolder = VolumeFolder::factory()->create([
        'volumeId' => $volume->id,
        'parentId' => null,
        'path' => '',
    ]);
    $parentFolder = VolumeFolder::factory()->create([
        'volumeId' => $volume->id,
        'parentId' => $rootFolder->id,
        'path' => 'images/',
        'dateCreated' => now()->subMinute(),
    ]);
    $childFolder = VolumeFolder::factory()->create([
        'volumeId' => $volume->id,
        'parentId' => $parentFolder->id,
        'path' => 'images/nested/',
        'dateCreated' => now()->subMinute(),
    ]);
    $asset = Asset::factory()->create([
        'volumeId' => $volume->id,
        'folderId' => $childFolder->id,
        'dateCreated' => now()->subMinute(),
    ]);
    $session = $this->indexer->createIndexingSession([$volumeData], listEmptyFolders: true);
    $session->actionRequired = true;
    $queryCount = 0;

    DB::listen(function () use (&$queryCount): void {
        $queryCount++;
    });

    $missing = $this->indexer->getMissingEntriesForSession($session);

    expect($queryCount)->toBe(2)
        ->and($missing['folders'])->toHaveKeys([$parentFolder->id, $childFolder->id])
        ->and($missing['files'])->toHaveKey($asset->id);
});

it('ignores other open indexing sessions when finding missing entries', function (bool $listEmptyFolders, array $expectedFolders): void {
    $volumeData = resolveIndexerVolumeData(createIndexerTestVolume());
    $disk = $volumeData->sourceDisk();

    try {
        $disk->put('kept.txt', 'kept');
        $disk->put('gone.txt', 'gone');
        $disk->makeDirectory('empty-gone');
        $disk->put('full-gone/inside.txt', 'inside');
        indexWholeIndexerTestVolume($volumeData);

        $disk->delete('gone.txt');
        $disk->deleteDirectory('empty-gone');
        $disk->deleteDirectory('full-gone');
        $this->travel(1)->minute();

        $missing = $this->indexer->getMissingEntriesForSession(indexWholeIndexerTestVolume($volumeData, $listEmptyFolders));

        expect(array_values($missing['folders']))->toEqualCanonicalizing(array_map(fn (string $path) => "$volumeData->name/$path", $expectedFolders))
            ->and(array_values($missing['files']))->toEqualCanonicalizing(["$volumeData->name/gone.txt", "$volumeData->name/full-gone/inside.txt"]);
    } finally {
        File::deleteDirectory(storage_path('framework/testing/asset-indexer-test/test-disk'));
    }
})->with([
    'without listing empty folders' => [false, ['empty-gone/']],
    'listing empty folders' => [true, ['empty-gone/', 'full-gone/']],
]);

it('keeps missing entries inside the scanned path', function (string $scanned, string $sibling): void {
    $volumeData = resolveIndexerVolumeData(createIndexerTestVolume());
    $disk = $volumeData->sourceDisk();

    try {
        $disk->put("$sibling/b.txt", 'b');
        $disk->makeDirectory("$sibling-empty");
        $disk->put("$scanned/c.txt", 'c');
        $this->indexer->stopIndexingSession(indexWholeIndexerTestVolume($volumeData));

        $disk->delete("$scanned/c.txt");
        $this->travel(1)->minute();

        $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
        foreach ($this->indexer->getIndexListOnVolume($volumeData, $scanned) as $listing) {
            $listing->getIsDir()
                ? $this->indexer->indexFolderByListing($volumeData, $listing, $session->id)
                : $this->indexer->indexFileByListing($volumeData, $listing, $session->id);
        }
        $session->actionRequired = true;

        $missing = $this->indexer->getMissingEntriesForSession($session, $scanned);

        expect($missing['folders'])->toBe([])
            ->and(array_values($missing['files']))->toBe(["$volumeData->name/$scanned/c.txt"]);
    } finally {
        File::deleteDirectory(storage_path('framework/testing/asset-indexer-test/test-disk'));
    }
})->with([
    ['photos', 'photos-old'],
    ['100%', '100-old'],
    ['a_b', 'axb'],
]);

it('stores session options correctly', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession(
        volumeList: [$volumeData],
        isCli: false,
        listEmptyFolders: true,
    );

    $record = AssetIndexingSession::findOrFail($session->id);

    expect($record->isCli)->toBeFalse();
    expect($record->listEmptyFolders)->toBeTrue();
});

it('encodes indexed volumes as json', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $session = $this->indexer->createIndexingSession([$volumeData]);

    $decoded = json_decode((string) $session->indexedVolumes, true);

    expect($decoded)->toBeArray();
    expect($decoded)->toHaveKey((string) $volumeData->id);
    expect($decoded[(string) $volumeData->id])->toBe($volumeData->name);
});

it('can start an indexing session with files on disk', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $diskRoot = storage_path('framework/testing/asset-indexer-test/test-disk');
    @mkdir("$diskRoot/subfolder", 0777, true);
    file_put_contents("$diskRoot/test-file.txt", 'hello');
    file_put_contents("$diskRoot/subfolder/nested.txt", 'world');

    $session = $this->indexer->startIndexingSession(
        volumes: [$volumeData->id],
        listEmptyFolders: false,
    );

    expect($session)->toBeInstanceOf(AssetIndexingSession::class);
    expect($session->totalEntries)->toBeGreaterThanOrEqual(2);

    $indexEntries = AssetIndexData::where('sessionId', $session->id)->count();
    expect($indexEntries)->toBe($session->totalEntries);

    File::delete("$diskRoot/test-file.txt");
    File::delete("$diskRoot/subfolder/nested.txt");
    @rmdir("$diskRoot/subfolder");
});

it('sets processIfRootEmpty when volume has no files', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $diskRoot = storage_path('framework/testing/asset-indexer-test/test-disk');
    @mkdir($diskRoot, 0777, true);

    // Remove any leftover files
    array_map(File::delete(...), glob("$diskRoot/*") ?: []);

    $session = $this->indexer->startIndexingSession(
        volumes: [$volumeData->id],
        listEmptyFolders: false,
    );

    expect($session->totalEntries)->toBe(0);
    expect($session->processIfRootEmpty)->toBeTrue();
});

it('stores scoped disk listings as volume-relative paths', function (): void {
    $volume = createIndexerTestVolume(['subpath' => 'assets']);
    $volumeData = resolveIndexerVolumeData($volume);
    Storage::disk('test-disk')->deleteDirectory('assets');

    try {
        $volumeData->sourceDisk()->put('photo.txt', 'content');

        $session = $this->indexer->startIndexingSession(
            volumes: [$volumeData->id],
            listEmptyFolders: false,
        );

        expect(AssetIndexData::where('sessionId', $session->id)->pluck('uri'))
            ->toContain('photo.txt');
    } finally {
        Storage::disk('test-disk')->deleteDirectory('assets');
    }
});

it('can get index list on volume', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $diskRoot = storage_path('framework/testing/asset-indexer-test/test-disk');
    @mkdir($diskRoot, 0777, true);
    file_put_contents("$diskRoot/sample.txt", 'content');

    $listings = iterator_to_array($this->indexer->getIndexListOnVolume($volumeData));

    expect($listings)->not()->toBeEmpty();

    $uris = array_map(fn (FsListing $l) => $l->uri, $listings);
    expect($uris)->toContain('sample.txt');

    File::delete("$diskRoot/sample.txt");
});

it('skips directories starting with underscore in index list', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);

    $diskRoot = storage_path('framework/testing/asset-indexer-test/test-disk');
    @mkdir("$diskRoot/_private", 0777, true);
    file_put_contents("$diskRoot/_private/secret.txt", 'hidden');
    file_put_contents("$diskRoot/visible.txt", 'shown');

    $listings = iterator_to_array($this->indexer->getIndexListOnVolume($volumeData));
    $uris = array_map(fn (FsListing $l) => $l->uri, $listings);

    expect($uris)->toContain('visible.txt');
    expect($uris)->not()->toContain('_private/secret.txt');
    expect($uris)->not()->toContain('_private');

    File::delete("$diskRoot/_private/secret.txt");
    @rmdir("$diskRoot/_private");
    File::delete("$diskRoot/visible.txt");
});

// --- Helper functions ---

function createIndexerTestVolume(array $attributes = []): Volume
{
    return Volume::factory()->create([
        'disk' => 'test-disk',
        ...$attributes,
    ]);
}

function resolveIndexerVolumeData(Volume $volume): VolumeData
{
    app()->forgetInstance(Volumes::class);

    return app(Volumes::class)->getVolumeById($volume->id);
}

function indexWholeIndexerTestVolume(VolumeData $volume, bool $listEmptyFolders = false): AssetIndexingSession
{
    $indexer = app(AssetIndexer::class);
    $session = $indexer->startIndexingSession([$volume->id], $listEmptyFolders);

    while (! $session->actionRequired && ! $session->forceStop) {
        $session = $indexer->processIndexSession($session);
    }

    expect($session->actionRequired)->toBeTrue();

    return $session;
}

function createIndexerTestListings(): Generator
{
    $listings = [
        new FsListing([
            'dirname' => '',
            'basename' => 'images',
            'type' => 'dir',
            'fileSize' => null,
            'dateModified' => null,
        ]),
        new FsListing([
            'dirname' => 'images',
            'basename' => 'photo.jpg',
            'type' => 'file',
            'fileSize' => 204800,
            'dateModified' => time(),
        ]),
        new FsListing([
            'dirname' => '',
            'basename' => 'document.pdf',
            'type' => 'file',
            'fileSize' => 102400,
            'dateModified' => time(),
        ]),
    ];

    foreach ($listings as $listing) {
        yield $listing;
    }
}

it('stores the colors of an indexed image', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);

    $image = imagecreatetruecolor(100, 100);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 40));
    ob_start();
    imagepng($image);
    $volumeData->sourceDisk()->put('red.png', ob_get_clean());

    $listing = new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]);

    try {
        $asset = $this->indexer->indexFileByListing($volumeData, $listing, $session->id);

        expect($asset->analysis->colors->dominant)->toBe('#c81e28')
            ->and($asset->analysis->colors->grid)->toBe(array_fill(0, 3, array_fill(0, 4, '#c81e28')))
            ->and(Asset::findOrFail($asset->id)->analysis['colors'])->toEqual($asset->analysis->colors->toArray());
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
});

it('doesn’t sample colors it has already sampled, even inconclusively', function (array $stored): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);

    $image = imagecreatetruecolor(100, 100);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 40));
    ob_start();
    imagepng($image);
    $volumeData->sourceDisk()->put('red.png', ob_get_clean());

    $index = fn () => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]), $session->id);

    try {
        $asset = $index();
        Asset::whereKey($asset->id)->update(['analysis' => json_encode(['colors' => $stored, 'metadata' => []])]);

        expect($index()->analysis->colors->toArray())->toBe($stored)
            ->and(Asset::findOrFail($asset->id)->analysis['colors'])->toEqual($stored);
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
})->with([
    'found' => [['dominant' => '#123456', 'grid' => [['#123456']], 'palette' => ['#123456'], 'luminance' => [[[0.039, 0.039]]], 'weights' => [1.0]]],
    'inconclusive' => [['dominant' => null, 'grid' => [], 'palette' => [], 'luminance' => [], 'weights' => []]],
]);

it('samples the colors of unchanged images that are missing them, or were sampled before palettes were, when asked to analyze images', function (?array $stored): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('red.png', file_get_contents(dirname(__DIR__, 3).'/resources/ai/probes/image/red.png'));
    $index = fn (bool $analyzeImages) => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]), $session->id, analyzeImages: $analyzeImages);

    try {
        $asset = $index(false);
        Asset::whereKey($asset->id)->update(['analysis' => $stored === null ? null : json_encode(['colors' => $stored, 'metadata' => []])]);

        expect($index(false)->analysis?->colors?->palette)->toBe($stored === null ? null : [])
            ->and($index(true)->analysis->colors->palette)->toBe(['#dc1e1e']);
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
})->with([
    'missing' => [null],
    'sampled before palettes' => [['dominant' => '#123456', 'grid' => [['#123456']]]],
]);

it('samples unchanged images again that were sampled before luminance was, when asked to analyze images', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('red.png', file_get_contents(dirname(__DIR__, 3).'/resources/ai/probes/image/red.png'));
    $index = fn (bool $analyzeImages) => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]), $session->id, analyzeImages: $analyzeImages);

    try {
        $asset = $index(false);
        Asset::whereKey($asset->id)->update(['analysis' => json_encode([
            'colors' => ['dominant' => '#dc1e1e', 'grid' => [['#dc1e1e']], 'palette' => ['#dc1e1e']],
            'hash' => '0000000000000000',
            'metadata' => [],
        ])]);

        expect($index(false)->analysis->colors->luminance)->toBe([])
            ->and($index(true)->analysis->colors->luminance)->not->toBe([]);
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
});

it('reads the metadata of unchanged images that are missing it, when asked to analyze images', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('harbor.jpg', file_get_contents(metadataJpeg(xmpPacket('<dc:creator><rdf:Seq><rdf:li>Ada Park</rdf:li></rdf:Seq></dc:creator>'))));
    $index = fn (bool $analyzeImages) => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'harbor.jpg',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('harbor.jpg'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('harbor.jpg'),
    ]), $session->id, analyzeImages: $analyzeImages);

    try {
        $asset = $index(false);
        $colors = $asset->analysis->colors->toArray();
        expect($asset->analysis->metadata->creator)->toBe('Ada Park');

        Asset::whereKey($asset->id)->update(['analysis' => json_encode(['colors' => $colors, 'hash' => $asset->analysis->hash])]);

        expect($index(false)->analysis->metadata)->toBeNull()
            ->and($index(true)->analysis->metadata->creator)->toBe('Ada Park');
    } finally {
        $volumeData->sourceDisk()->delete('harbor.jpg');
        deleteMetadataJpegs();
    }
});

it('fingerprints unchanged images that were sampled before hashes were, when asked to analyze images', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('red.png', file_get_contents(dirname(__DIR__, 3).'/resources/ai/probes/image/red.png'));
    $index = fn (bool $analyzeImages) => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]), $session->id, analyzeImages: $analyzeImages);

    try {
        $asset = $index(false);
        Asset::whereKey($asset->id)->update(['analysis' => json_encode([
            'colors' => ['dominant' => '#dc1e1e', 'grid' => [['#dc1e1e']], 'palette' => ['#dc1e1e'], 'luminance' => [[[0.2, 0.2]]]],
            'metadata' => [],
        ])]);

        expect($index(false)->analysis->hash)->toBeNull()
            ->and($index(true)->analysis->hash)->toMatch('/^[0-9a-f]{16}$/');
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
});

it('samples the colors again once the file has changed', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);

    $image = imagecreatetruecolor(100, 100);
    imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 40));
    ob_start();
    imagepng($image);
    $volumeData->sourceDisk()->put('red.png', ob_get_clean());

    $index = fn () => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'red.png',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('red.png'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('red.png'),
    ]), $session->id);

    try {
        $asset = $index();
        Asset::whereKey($asset->id)->update([
            'analysis' => json_encode(['colors' => ['dominant' => '#123456', 'grid' => [['#123456']]]]),
            'dateModified' => now()->subDay(),
        ]);

        expect($index()->analysis->colors->dominant)->toBe('#c81e28')
            ->and(Asset::findOrFail($asset->id)->analysis['colors']['dominant'])->toBe('#c81e28');
    } finally {
        $volumeData->sourceDisk()->delete('red.png');
    }
});

it('stores the preview text of an indexed text file', function (): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('notes.txt', 'Some text.');

    try {
        $asset = $this->indexer->indexFileByListing($volumeData, new FsListing([
            'dirname' => '',
            'basename' => 'notes.txt',
            'type' => 'file',
            'fileSize' => $volumeData->sourceDisk()->size('notes.txt'),
            'dateModified' => $volumeData->sourceDisk()->lastModified('notes.txt'),
        ]), $session->id);

        expect(Asset::findOrFail($asset->id)->previewText)->toBe('Some text.');
    } finally {
        $volumeData->sourceDisk()->delete('notes.txt');
    }
});

it('doesn’t read preview text it has already read, even with nothing to show, until the file changes', function (string $stored): void {
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('notes.txt', 'Some text.');

    $index = fn () => $this->indexer->indexFileByListing($volumeData, new FsListing([
        'dirname' => '',
        'basename' => 'notes.txt',
        'type' => 'file',
        'fileSize' => $volumeData->sourceDisk()->size('notes.txt'),
        'dateModified' => $volumeData->sourceDisk()->lastModified('notes.txt'),
    ]), $session->id);

    try {
        $asset = $index();
        Asset::whereKey($asset->id)->update(['previewText' => $stored]);

        $index();
        expect(Asset::findOrFail($asset->id)->previewText)->toBe($stored);

        Asset::whereKey($asset->id)->update(['dateModified' => now()->subDay()]);
        $index();
        expect(Asset::findOrFail($asset->id)->previewText)->toBe('Some text.');
    } finally {
        $volumeData->sourceDisk()->delete('notes.txt');
    }
})->with([
    'found' => ['Old text.'],
    'nothing to show' => [''],
]);

describe('remote images', function (): void {
    beforeEach(function (): void {
        $root = storage_path('framework/testing/asset-indexer-test/remote-disk');
        File::ensureDirectoryExists($root);
        File::cleanDirectory($root);

        // Anything but Laravel's local adapter counts as remote to the indexer.
        Storage::extend('remote-test', function ($app, array $config): FilesystemAdapter {
            $adapter = new LocalFlysystemAdapter($config['root']);

            return new FilesystemAdapter(new Flysystem($adapter, $config), $adapter, $config);
        });
        config()->set('filesystems.disks.remote-test-disk', ['driver' => 'remote-test', 'root' => $root]);

        $this->volumeData = resolveIndexerVolumeData(createIndexerTestVolume(['disk' => 'remote-test-disk']));
        $this->session = $this->indexer->createIndexingSession([$this->volumeData], isCli: true);

        $image = imagecreatetruecolor(100, 100);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 40));
        ob_start();
        imagepng($image);
        $this->volumeData->sourceDisk()->put('red.png', ob_get_clean());

        $this->index = fn () => $this->indexer->indexFileByListing($this->volumeData, new FsListing([
            'dirname' => '',
            'basename' => 'red.png',
            'type' => 'file',
            'fileSize' => $this->volumeData->sourceDisk()->size('red.png'),
            'dateModified' => $this->volumeData->sourceDisk()->lastModified('red.png'),
        ]), $this->session->id);
    });

    it('downloads one missing its colors, then cleans up after itself', function (): void {
        $tempFiles = fn () => glob(Path::temp('assets*')) ?: [];
        $before = $tempFiles();

        $asset = ($this->index)();

        expect($asset->analysis->colors->dominant)->toBe('#c81e28')
            ->and(Asset::findOrFail($asset->id)->analysis['colors']['dominant'])->toBe('#c81e28')
            ->and($tempFiles())->toBe($before);
    });

    it('doesn’t download one whose colors came up inconclusive', function (): void {
        $tempFiles = fn () => glob(Path::temp('assets*')) ?: [];
        $asset = ($this->index)();
        Asset::whereKey($asset->id)->update(['analysis' => json_encode(['colors' => ['dominant' => null, 'grid' => []]])]);
        $before = $tempFiles();

        $reindexed = ($this->index)();

        expect($reindexed->analysis->colors->dominant)->toBeNull()
            ->and($reindexed->getWidth())->toBe(100)
            ->and($tempFiles())->toBe($before);
    });

    it('reads the dimensions of a downloaded image the image driver can’t load from its header', function (): void {
        // A TIFF with dimensions but no image data
        $tiff = "MM\x00\x2A".pack('Nn', 8, 2).pack('nnNN', 256, 3, 1, 37 << 16).pack('nnNN', 257, 3, 1, 19 << 16).pack('N', 0);
        $this->volumeData->sourceDisk()->put('header-only.tif', $tiff);

        $asset = $this->indexer->indexFileByListing($this->volumeData, new FsListing([
            'dirname' => '',
            'basename' => 'header-only.tif',
            'type' => 'file',
            'fileSize' => strlen($tiff),
            'dateModified' => $this->volumeData->sourceDisk()->lastModified('header-only.tif'),
        ]), $this->session->id);

        $record = Asset::findOrFail($asset->id);

        expect([$record->width, $record->height])->toBe([37, 19]);
    });

    it('downloads one whose file has changed', function (): void {
        $asset = ($this->index)();
        Asset::whereKey($asset->id)->update([
            'analysis' => json_encode(['colors' => ['dominant' => '#123456', 'grid' => [['#123456']]]]),
            'dateModified' => now()->subDay(),
        ]);

        expect(($this->index)()->analysis->colors->dominant)->toBe('#c81e28');
    });

    it('doesn’t download one that already has colors', function (): void {
        $asset = ($this->index)();
        Asset::whereKey($asset->id)->update(['analysis' => json_encode(['colors' => ['dominant' => '#123456', 'grid' => [], 'palette' => ['#123456']]])]);

        $reindexed = ($this->index)();

        expect($reindexed->analysis->colors->dominant)->toBe('#123456')
            ->and($reindexed->getWidth())->toBe(100);
    });
});

it('queues new and changed images to be analyzed', function (): void {
    Queue::fake();
    config(['ai.providers' => ['openai' => ['driver' => 'openai', 'key' => 'sk-test']]]);
    app(AiTasks::class)->register(CaptionImageTask::class);
    app()->instance(Settings::class, new Settings(['defaults' => ['text' => ['provider' => 'openai']]]));
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true);
    $volumeData->sourceDisk()->put('photo.png', file_get_contents(dirname(__DIR__, 3).'/resources/ai/probes/image/red.png'));
    $listing = fn (int $time): FsListing => new FsListing([
        'dirname' => '',
        'basename' => 'photo.png',
        'type' => 'file',
        'fileSize' => 99,
        'dateModified' => $time,
    ]);

    try {
        $asset = $this->indexer->indexFileByListing($volumeData, $listing(1_700_000_000), $session->id);
        $this->indexer->indexFileByListing($volumeData, $listing(1_700_000_000), $session->id);

        Queue::assertPushed(AnalyzeImage::class, 1);

        // Once the first job has run, a changed file is analyzed again
        new UniqueLock(app(Cache::class))->release(new AnalyzeImage($asset->id));
        $this->indexer->indexFileByListing($volumeData, $listing(1_700_000_500), $session->id);

        Queue::assertPushed(AnalyzeImage::class, fn (AnalyzeImage $job): bool => $job->assetId === $asset->id);
        Queue::assertPushed(AnalyzeImage::class, 2);
    } finally {
        $volumeData->sourceDisk()->delete('photo.png');
    }
});

it('queues unchanged images to be analyzed when asked to', function (): void {
    Queue::fake();
    config(['ai.providers' => ['openai' => ['driver' => 'openai', 'key' => 'sk-test']]]);
    app(AiTasks::class)->register(CaptionImageTask::class);
    app()->instance(Settings::class, new Settings(['defaults' => ['text' => ['provider' => 'openai']]]));
    $volume = createIndexerTestVolume();
    $volumeData = resolveIndexerVolumeData($volume);
    $session = $this->indexer->createIndexingSession([$volumeData], isCli: true, analyzeImages: true);
    $volumeData->sourceDisk()->put('photo.png', file_get_contents(dirname(__DIR__, 3).'/resources/ai/probes/image/red.png'));
    $listing = new FsListing([
        'dirname' => '',
        'basename' => 'photo.png',
        'type' => 'file',
        'fileSize' => 99,
        'dateModified' => 1_700_000_000,
    ]);

    try {
        $asset = $this->indexer->indexFileByListing($volumeData, $listing, $session->id);
        new UniqueLock(app(Cache::class))->release(new AnalyzeImage($asset->id));

        $this->indexer->indexFileByListing($volumeData, $listing, $session->id);
        Queue::assertPushed(AnalyzeImage::class, 1);

        $this->indexer->indexFileByListing($volumeData, $listing, $session->id, analyzeImages: true);
        Queue::assertPushed(AnalyzeImage::class, 2);

        // The utility indexes over several requests, so the session remembers it
        expect($session->fresh()->analyzeImages)->toBeTrue();
    } finally {
        $volumeData->sourceDisk()->delete('photo.png');
    }
});
