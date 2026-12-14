<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Asset\Data\AssetIngest;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Exceptions\FileException;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\ElementActions;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Filesystem\Data\UploadedFile;
use CraftCms\Cms\Http\Controllers\Assets\ActionController;
use CraftCms\Cms\Http\Controllers\Elements\PerformElementActionController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    foreach (['asset-trash-source', 'asset-trash-volume', 'asset-trash-trash'] as $disk) {
        config()->set("filesystems.disks.$disk", [
            'driver' => 'local',
            'root' => storage_path("framework/testing/$disk"),
        ]);
    }
    Storage::fake('asset-trash-source');
    $this->volumeDisk = Storage::fake('asset-trash-volume');
    $this->trashDisk = Storage::fake('asset-trash-trash');
    Cms::config()->assets->trashDisk('asset-trash-trash');

    $volume = Volume::factory()->create(['disk' => 'asset-trash-volume']);
    $folderModel = VolumeFolderModel::factory()->create([
        'volumeId' => $volume->id,
        'path' => '',
    ]);
    $folder = app(Folders::class)->getFolderById($folderModel->id);

    $this->upload = function (string $filename, string $contents) use ($folder): Asset {
        Storage::disk('asset-trash-source')->put($filename, $contents);

        $result = app(AssetUploadHandler::class)->ingest(new AssetIngest(
            source: new UploadedFile(Storage::disk('asset-trash-source'), $filename, $filename),
            filename: $filename,
            mimeType: 'application/octet-stream',
            folder: $folder,
            sanitizeOnUpload: false,
        ));

        return Asset::findOne($result->asset->id);
    };
    $this->volume = $volume;
    $this->findTrashed = fn (int $id): Asset => Asset::find()->id($id)->trashed()->one();
});

afterEach(function () {
    Cms::config()->assets->trashDisk(null);
});

it('moves a soft-deleted asset’s file to the trashed asset disk', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);

    expect($this->volumeDisk->exists('report.pdf'))->toBeFalse()
        ->and($this->trashDisk->get("$asset->id.pdf"))->toBe('pdf bytes')
        ->and(($this->findTrashed)($asset->id)->trashedFileExists)->toBeTrue();
});

it('names trashed files without an extension after just their asset’s ID', function () {
    $asset = new Asset(['id' => 5]);
    $asset->setFilename('LICENSE');

    expect($asset->getTrashedFilePath())->toBe('5');
});

it('respects a reserved restore destination and holds it through rollback', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    Elements::deleteElement($asset);
    $lock = app(Assets::class)->replacementLock($asset->getFolder(), 'report.pdf');
    $restore = fn () => Elements::restoreElement(($this->findTrashed)($asset->id));

    expect($lock->get())->toBeTrue();
    try {
        expect($restore)->toThrow(FileException::class);
        $this->volumeDisk->assertMissing('report.pdf');
    } finally {
        $lock->release();
    }

    DB::beginTransaction();
    try {
        expect($restore())->toBeTrue()
            ->and($this->volumeDisk->get('report.pdf'))->toBe('pdf bytes')
            ->and($lock->get())->toBeFalse();
    } finally {
        DB::rollBack();
    }

    $this->volumeDisk->assertMissing('report.pdf');
    expect($this->trashDisk->get($asset->getTrashedFilePath()))->toBe('pdf bytes')
        ->and($restore())->toBeTrue();
});

it('moves a restored asset’s file back into its volume', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);

    expect(Elements::restoreElement(($this->findTrashed)($asset->id)))->toBeTrue()
        ->and($this->volumeDisk->get('report.pdf'))->toBe('pdf bytes')
        ->and($this->trashDisk->exists("$asset->id.pdf"))->toBeFalse()
        ->and(Asset::findOne($asset->id)->trashedFileExists)->toBeFalse();
});

it('deletes a soft-deleted asset’s file when there’s no trashed asset disk, and can’t restore it', function () {
    Cms::config()->assets->trashDisk(null);
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);

    expect($this->volumeDisk->exists('report.pdf'))->toBeFalse()
        ->and($this->trashDisk->allFiles())->toBe([])
        ->and(Elements::restoreElement(($this->findTrashed)($asset->id)))->toBeFalse();
});

it('can’t restore an asset once the trashed asset disk is no longer set', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);
    Cms::config()->assets->trashDisk(null);

    expect(Elements::restoreElement(($this->findTrashed)($asset->id)))->toBeFalse();
});

it('won’t restore an asset over a file that has taken its place', function () {
    actingAs(User::findOne());
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);
    $this->volumeDisk->put('report.pdf', 'newer bytes');

    $elementActions = app(ElementActions::class);
    $body = $elementActions->serializeActionItems([
        $elementActions->createAction(Restore::class, Asset::class),
    ])[0]['action']['body'];

    postJson(action(PerformElementActionController::class), [
        ...$body,
        'context' => 'index',
        'source' => "volume:{$this->volume->uid}",
        'viewState' => ['mode' => 'table', 'static' => false],
        'elementType' => Asset::class,
        'elementIds' => [$asset->id],
        'criteria' => ['trashed' => true],
    ])->assertBadRequest()->assertJsonPath('message', 'Assets not restored.');

    expect($this->volumeDisk->get('report.pdf'))->toBe('newer bytes')
        ->and($this->trashDisk->get("$asset->id.pdf"))->toBe('pdf bytes')
        ->and(($this->findTrashed)($asset->id))->not->toBeNull();
});

it('deletes a trashed file when its asset is hard-deleted', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);
    Elements::deleteElement(($this->findTrashed)($asset->id), hardDelete: true);

    expect($this->trashDisk->exists("$asset->id.pdf"))->toBeFalse()
        ->and(AssetModel::find($asset->id))->toBeNull();
});

it('leaves a file that has taken a trashed asset’s place when the asset is hard-deleted', function (bool $useTrashDisk) {
    if (! $useTrashDisk) {
        Cms::config()->assets->trashDisk(null);
    }

    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset);
    $this->volumeDisk->put('report.pdf', 'newer bytes');
    Elements::deleteElement(($this->findTrashed)($asset->id), hardDelete: true);

    expect($this->volumeDisk->get('report.pdf'))->toBe('newer bytes')
        ->and(AssetModel::find($asset->id))->toBeNull();
})->with([
    'with a trashed asset disk' => true,
    'without a trashed asset disk' => false,
]);

it('deletes the file of an asset deleted with its volume when the asset is hard-deleted', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    $asset->deletedWithVolume = true;
    $asset->keepFileOnDelete = true;

    Elements::deleteElement($asset);
    Elements::deleteElement(($this->findTrashed)($asset->id), hardDelete: true);

    expect($this->volumeDisk->exists('report.pdf'))->toBeFalse();
});

it('doesn’t move files to the trashed asset disk when an asset is hard-deleted', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');

    Elements::deleteElement($asset, hardDelete: true);

    expect($this->volumeDisk->exists('report.pdf'))->toBeFalse()
        ->and($this->trashDisk->allFiles())->toBe([]);
});

it('leaves the files of assets deleted with their volume in place, and restores them', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    $asset->deletedWithVolume = true;
    $asset->keepFileOnDelete = true;

    Elements::deleteElement($asset);

    expect($this->volumeDisk->get('report.pdf'))->toBe('pdf bytes')
        ->and($this->trashDisk->allFiles())->toBe([])
        ->and(Elements::restoreElement(($this->findTrashed)($asset->id)))->toBeTrue();
});

it('leaves a file in its volume if trashing its asset is rolled back', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    Event::listen(ElementLifecycleDeleted::class, fn () => throw new RuntimeException('Nope'));

    expect(fn () => Elements::deleteElement($asset))->toThrow(RuntimeException::class)
        ->and($this->volumeDisk->get('report.pdf'))->toBe('pdf bytes')
        ->and($this->trashDisk->allFiles())->toBe([])
        ->and(Asset::findOne($asset->id)->trashedFileExists)->toBeFalse();
});

it('undoes a trash restore before rolling back a move from the same path', function () {
    actingAs(User::findOne());
    $trashed = ($this->upload)('a.txt', 'trashed');
    Elements::deleteElement($trashed);
    $source = ($this->upload)('a.txt', 'source');
    $target = ($this->upload)('b.txt', 'target');

    DB::beginTransaction();
    try {
        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'filename' => 'b.txt',
            'force' => true,
        ])->assertOk();
        expect(Elements::restoreElement(($this->findTrashed)($trashed->id)))->toBeTrue()
            ->and($this->volumeDisk->get('a.txt'))->toBe('trashed')
            ->and($this->volumeDisk->get('b.txt'))->toBe('source');
    } finally {
        DB::rollBack();
    }

    expect($this->volumeDisk->get('a.txt'))->toBe('source')
        ->and($this->volumeDisk->get('b.txt'))->toBe('target')
        ->and($this->trashDisk->get($trashed->getTrashedFilePath()))->toBe('trashed')
        ->and(($this->findTrashed)($trashed->id)->trashedFileExists)->toBeTrue()
        ->and(Asset::findOne($source->id)?->getPath())->toBe('a.txt')
        ->and(Asset::findOne($target->id)?->getPath())->toBe('b.txt');
});

it('leaves a file in the trash if restoring its asset is rolled back', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    Elements::deleteElement($asset);
    Event::listen(ElementRestored::class, fn () => throw new RuntimeException('Nope'));

    expect(fn () => Elements::restoreElement(($this->findTrashed)($asset->id)))->toThrow(RuntimeException::class)
        ->and($this->volumeDisk->exists('report.pdf'))->toBeFalse()
        ->and($this->trashDisk->get("$asset->id.pdf"))->toBe('pdf bytes')
        ->and(($this->findTrashed)($asset->id)->trashedFileExists)->toBeTrue();
});

it('keeps a trashed file if hard-deleting its asset is rolled back', function () {
    $asset = ($this->upload)('report.pdf', 'pdf bytes');
    Elements::deleteElement($asset);
    Event::listen(ElementLifecycleDeleted::class, fn () => throw new RuntimeException('Nope'));

    expect(fn () => Elements::deleteElement(($this->findTrashed)($asset->id), hardDelete: true))->toThrow(RuntimeException::class)
        ->and($this->trashDisk->get("$asset->id.pdf"))->toBe('pdf bytes');
});
