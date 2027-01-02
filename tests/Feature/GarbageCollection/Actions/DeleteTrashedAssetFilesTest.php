<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\GarbageCollection\Actions\DeleteTrashedAssetFiles;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    config()->set('filesystems.disks.gc-trashed-assets', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/gc-trashed-assets'),
    ]);
    $this->disk = Storage::fake('gc-trashed-assets');
});

afterEach(function (): void {
    Cms::config()->assets->trashDisk(null);
});

it('deletes trashed asset files whose assets aren’t holding them anymore', function (): void {
    Cms::config()->assets->trashDisk('gc-trashed-assets');
    $trashed = Asset::factory()->create(['trashedFileExists' => true]);
    $restored = Asset::factory()->create(['trashedFileExists' => false]);

    $this->disk->put("$trashed->id.jpg", 'kept');
    $this->disk->put("$restored->id.jpg", 'restored');
    $this->disk->put('999999.png', 'hard-deleted');
    $this->disk->put('notes.txt', 'not an asset file');
    foreach ($this->disk->allFiles() as $path) {
        touch($this->disk->path($path), now()->subDays(2)->getTimestamp());
    }

    app(DeleteTrashedAssetFiles::class)();

    expect($this->disk->allFiles())->toEqualCanonicalizing(["$trashed->id.jpg", 'notes.txt']);
});

it('keeps recent files whose assets might still be being trashed', function (): void {
    Cms::config()->assets->trashDisk('gc-trashed-assets');
    // The asset’s row doesn’t claim the file until the transaction that trashes it is committed
    $trashing = Asset::factory()->create(['trashedFileExists' => false]);
    $this->disk->put("$trashing->id.jpg", 'trashing');

    app(DeleteTrashedAssetFiles::class)();

    expect($this->disk->allFiles())->toBe(["$trashing->id.jpg"]);
});

it('does nothing without a trashed asset disk', function (): void {
    $this->disk->put('999999.png', 'hard-deleted');
    touch($this->disk->path('999999.png'), now()->subDays(2)->getTimestamp());

    app(DeleteTrashedAssetFiles::class)();

    expect($this->disk->allFiles())->toBe(['999999.png']);
});
