<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Controllers\Elements\SaveElementController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    Edition::set(Edition::Pro);
    Queue::fake();

    foreach (['save-asset-a', 'save-asset-b', 'save-asset-temp'] as $disk) {
        config()->set("filesystems.disks.$disk", ['driver' => 'local', 'root' => storage_path("framework/testing/$disk")]);
        Storage::fake($disk);
    }

    Cms::config()->assets->tempUploadDisk = 'save-asset-temp';

    $this->volumeA = Volume::factory()->create(['disk' => 'save-asset-a']);
    $this->volumeB = Volume::factory()->create(['disk' => 'save-asset-b']);
    $this->tempDiskVolume = Volume::factory()->create(['disk' => 'save-asset-temp']);
    $this->rootA = app(Folders::class)->getRootFolderByVolumeId($this->volumeA->id);
    $this->rootB = app(Folders::class)->getRootFolderByVolumeId($this->volumeB->id);
    $this->subA = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volumeA->id,
        'parentId' => $this->rootA->id,
        'name' => 'sub',
        'path' => 'sub/',
    ]);

    $this->actAs = function (array $permissions): User {
        $model = UserModel::factory()->active()->withPermissions(['accessCp', ...$permissions])->create(['admin' => false]);
        $user = User::findOne($model->id);
        actingAs($user);

        return $user;
    };

    $this->ownAsset = function (User $user, ?int $volumeId, int $folderId, string $disk, string $path = ''): Asset {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $volumeId,
            'folderId' => $folderId,
            'uploaderId' => $user->id,
            'filename' => 'document.txt',
            'kind' => FileKind::Text->value,
        ]);
        Storage::disk($disk)->put("{$path}document.txt", 'contents');

        return $asset;
    };

    $this->save = fn (Asset $asset, array $params) => postJson(action([SaveElementController::class, 'store']), [
        'elementType' => Asset::class,
        'elementId' => $asset->id,
        'siteId' => $asset->siteId,
        ...$params,
    ]);
});

it('moves an asset within a volume the user can save to', function (): void {
    $user = ($this->actAs)(["saveAssets:{$this->volumeA->uid}", "viewAssets:{$this->volumeA->uid}"]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, ['newLocation' => "{folder:{$this->subA->id}}document.txt"])->assertOk();

    expect(Asset::findOne($asset->id)->folderId)->toBe($this->subA->id);
    Storage::disk('save-asset-a')->assertExists('sub/document.txt');
});

it('does not move an asset into a volume the user can’t save to', function (array $params): void {
    $user = ($this->actAs)(["saveAssets:{$this->volumeA->uid}", "viewAssets:{$this->volumeA->uid}"]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, $params)->assertForbidden();

    $saved = Asset::findOne($asset->id);
    expect($saved->folderId)->toBe($this->rootA->id)
        ->and($saved->getVolumeId())->toBe($this->volumeA->id);
    Storage::disk('save-asset-a')->assertExists('document.txt');
    Storage::disk('save-asset-b')->assertMissing('document.txt');
})->with([
    'newLocation' => fn () => ['newLocation' => "{folder:{$this->rootB->id}}document.txt"],
    'newFolderId' => fn () => ['newFolderId' => $this->rootB->id],
    'permitted newLocation, unpermitted newFolderId' => fn () => [
        'newLocation' => "{folder:{$this->subA->id}}document.txt",
        'newFolderId' => $this->rootB->id,
    ],
]);

it('moves an asset into another volume the user can save to', function (): void {
    $user = ($this->actAs)([
        "saveAssets:{$this->volumeA->uid}",
        "viewAssets:{$this->volumeA->uid}",
        "viewAssets:{$this->volumeB->uid}",
        "saveAssets:{$this->volumeB->uid}",
    ]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, ['newLocation' => "{folder:{$this->rootB->id}}document.txt"])->assertOk();

    $saved = Asset::findOne($asset->id);
    expect($saved->folderId)->toBe($this->rootB->id)
        ->and($saved->getVolumeId())->toBe($this->volumeB->id);
    Storage::disk('save-asset-b')->assertExists('document.txt');
});

it('ignores a posted folderId and volumeId', function (array $params): void {
    $user = ($this->actAs)([
        "saveAssets:{$this->volumeA->uid}",
        "viewAssets:{$this->volumeA->uid}",
        "viewAssets:{$this->volumeB->uid}",
        "saveAssets:{$this->volumeB->uid}",
    ]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, $params)->assertOk();

    $saved = Asset::findOne($asset->id);
    expect($saved->folderId)->toBe($this->rootA->id)
        ->and($saved->getVolumeId())->toBe($this->volumeA->id)
        ->and($saved->title)->toBe('Renamed title');
    Storage::disk('save-asset-a')->assertExists('document.txt');
})->with([
    'folderId' => fn () => ['folderId' => $this->rootB->id, 'title' => 'Renamed title'],
    'volumeId' => fn () => ['volumeId' => $this->volumeB->id, 'title' => 'Renamed title'],
]);

it('does not move a temporary upload into a volume the user can’t save to', function (): void {
    $user = ($this->actAs)([]);
    $tempFolder = app(Assets::class)->getUserTemporaryUploadFolder($user);
    $asset = ($this->ownAsset)($user, null, $tempFolder->id, 'save-asset-temp', $tempFolder->path);

    ($this->save)($asset, ['newLocation' => "{folder:{$this->rootB->id}}document.txt"])->assertForbidden();

    expect(Asset::findOne($asset->id)->folderId)->toBe($tempFolder->id);
    Storage::disk('save-asset-b')->assertMissing('document.txt');
});

it('moves a temporary upload into a volume the user can save to', function (): void {
    $user = ($this->actAs)(["viewAssets:{$this->volumeB->uid}", "saveAssets:{$this->volumeB->uid}"]);
    $tempFolder = app(Assets::class)->getUserTemporaryUploadFolder($user);
    $asset = ($this->ownAsset)($user, null, $tempFolder->id, 'save-asset-temp', $tempFolder->path);

    ($this->save)($asset, ['newLocation' => "{folder:{$this->rootB->id}}document.txt"])->assertOk();

    expect(Asset::findOne($asset->id)->folderId)->toBe($this->rootB->id);
    Storage::disk('save-asset-b')->assertExists('document.txt');
});

it('does not move a temporary upload into another user’s temporary folder', function (): void {
    $user = ($this->actAs)([]);
    $otherUser = User::findOne(UserModel::factory()->active()->create(['admin' => false])->id);
    $tempFolder = app(Assets::class)->getUserTemporaryUploadFolder($user);
    $otherTempFolder = app(Assets::class)->getUserTemporaryUploadFolder($otherUser);
    $asset = ($this->ownAsset)($user, null, $tempFolder->id, 'save-asset-temp', $tempFolder->path);

    ($this->save)($asset, ['newLocation' => "{folder:{$otherTempFolder->id}}document.txt"])->assertForbidden();

    expect(Asset::findOne($asset->id)->folderId)->toBe($tempFolder->id);
    Storage::disk('save-asset-temp')->assertMissing("{$otherTempFolder->path}document.txt");
});

it('requires permission to save assets in a volume that shares the temporary upload disk', function (): void {
    $user = ($this->actAs)([]);
    $root = app(Folders::class)->getRootFolderByVolumeId($this->tempDiskVolume->id);
    $asset = ($this->ownAsset)($user, $this->tempDiskVolume->id, $root->id, 'save-asset-temp');

    expect(Gate::forUser($user)->allows('save', $asset))->toBeFalse();

    $permitted = ($this->actAs)(["viewAssets:{$this->tempDiskVolume->uid}", "saveAssets:{$this->tempDiskVolume->uid}"]);
    $asset->uploaderId = $permitted->id;

    expect(Gate::forUser($permitted)->allows('save', $asset))->toBeTrue();
});

it('requires permission to save assets in the original volume when the volume ID changes', function (): void {
    $user = ($this->actAs)(["viewAssets:{$this->volumeB->uid}", "saveAssets:{$this->volumeB->uid}"]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    $asset->setVolumeId($this->volumeB->id);

    expect(Gate::forUser($user)->allows('save', $asset))->toBeFalse();
});

it('ignores a posted filename', function (): void {
    $user = ($this->actAs)(["saveAssets:{$this->volumeA->uid}", "viewAssets:{$this->volumeA->uid}"]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, ['filename' => 'document.php', 'title' => 'Renamed title'])->assertOk();

    $saved = Asset::findOne($asset->id);
    expect($saved->getFilename())->toBe('document.txt')
        ->and($saved->title)->toBe('Renamed title');
});

it('renames an asset with a posted newFilename', function (): void {
    $user = ($this->actAs)(["saveAssets:{$this->volumeA->uid}", "viewAssets:{$this->volumeA->uid}"]);
    $asset = ($this->ownAsset)($user, $this->volumeA->id, $this->rootA->id, 'save-asset-a');

    ($this->save)($asset, ['newFilename' => 'renamed.txt'])->assertOk();

    expect(Asset::findOne($asset->id)->getFilename())->toBe('renamed.txt');
    Storage::disk('save-asset-a')->assertExists('renamed.txt');
});
