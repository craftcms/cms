<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetIndexer;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Database\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->diskRoot = storage_path('framework/testing/index-one-asset-command-test');
    config()->set('filesystems.disks.index-one-asset-command-test', [
        'driver' => 'local',
        'root' => $this->diskRoot,
    ]);

    $volume = Volume::factory()->create(['disk' => 'index-one-asset-command-test']);
    app()->forgetInstance(Volumes::class);
    $this->volume = app(Volumes::class)->getVolumeById($volume->id);
});

afterEach(function (): void {
    File::deleteDirectory($this->diskRoot);
});

it('only deletes missing assets when no listings were skipped', function (bool $fileExists, int $startAt, bool $deleted): void {
    $disk = $this->volume->sourceDisk();
    $disk->put('file.txt', 'file');
    $indexer = app(AssetIndexer::class);
    $session = $indexer->startIndexingSession([$this->volume->id]);

    while (! $session->actionRequired && ! $session->forceStop) {
        $session = $indexer->processIndexSession($session);
    }

    $indexer->stopIndexingSession($session);
    $assetId = DB::table(Table::ASSETS)->where('volumeId', $this->volume->id)->where('filename', 'file.txt')->value('id');
    expect($assetId)->not->toBeNull();

    if (! $fileExists) {
        $disk->delete('file.txt');
    }

    $this->travel(1)->minute();

    $this->artisan('craft:index-assets:one', [
        'handle' => $this->volume->handle,
        'startAt' => $startAt,
        '--deleteMissingAssets' => 'true',
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect(DB::table(Table::ELEMENTS)->where('id', $assetId)->value('dateDeleted') !== null)->toBe($deleted);
})->with([
    'resuming past an existing file' => [true, 2, false],
    'starting past every listing' => [false, 2, true],
]);
