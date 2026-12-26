<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Http\Controllers\Assets\ActionController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/action-controller-test/test-disk'),
    ]);

    $this->volume = Volume::factory()->create(['disk' => 'test-disk']);
    $this->folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id]);
});

describe('deleteAsset', function () {
    it('requires authentication', function () {
        auth()->logout();

        postJson(action([ActionController::class, 'deleteAsset']), [
            'assetId' => 1,
        ])->assertUnauthorized();
    });

    it('can delete an asset', function () {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
        ]);

        postJson(action([ActionController::class, 'deleteAsset']), [
            'assetId' => $asset->id,
        ])->assertOk();
    });

    it('returns 400 for missing asset id', function () {
        postJson(action([ActionController::class, 'deleteAsset']))->assertBadRequest();
    });
});

describe('moveAsset', function () {
    it('requires authentication', function () {
        auth()->logout();

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => 1,
        ])->assertUnauthorized();
    });

    it('validates move asset input', function () {
        postJson(action([ActionController::class, 'moveAsset']))
            ->assertJsonValidationErrors(['assetId']);

        postJson(action([ActionController::class, 'moveAsset']), ['assetId' => 'x'])
            ->assertJsonValidationErrors(['assetId']);
    });

    it('replaces a conflicting asset when forced', function () {
        $user = UserModel::factory()->create(['admin' => false]);
        actingAs($user);

        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'conflict.jpg',
            'uploaderId' => $user->id,
        ]);

        $targetVolume = Volume::factory()->create(['disk' => 'test-disk']);
        $targetFolder = VolumeFolderModel::factory()->create(['volumeId' => $targetVolume->id]);
        $conflictingAsset = AssetModel::factory()->createElement([
            'volumeId' => $targetVolume->id,
            'folderId' => $targetFolder->id,
            'filename' => 'conflict.jpg',
            'uploaderId' => $user->id,
        ]);

        app(UserPermissions::class)->saveUserPermissions($user->id, [
            'accessCp',
            "viewAssets:{$this->volume->uid}",
            "saveAssets:{$this->volume->uid}",
            "deleteAssets:{$this->volume->uid}",
            "viewAssets:{$targetVolume->uid}",
            "saveAssets:{$targetVolume->uid}",
            "deleteAssets:{$targetVolume->uid}",
        ]);

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $asset->id,
            'folderId' => $targetFolder->id,
            'force' => true,
        ])->assertOk()->assertJsonMissingPath('conflict');

        expect(Asset::find()->id($asset->id)->one()->folderId)->toBe($targetFolder->id)
            ->and(Asset::find()->id($conflictingAsset->id)->one())->toBeNull();
    });

    it('replaces only the asset with the new filename when forced', function () {
        $disk = Storage::fake('test-disk');
        $root = app(Folders::class)->getRootFolderByVolumeId($this->volume->id);
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'parentId' => $root->id, 'name' => 'Banners', 'path' => 'Banners/']);
        $asset = AssetModel::factory()->createElement(['volumeId' => $this->volume->id, 'folderId' => $banners->id, 'filename' => 'photo.png']);
        $sameName = AssetModel::factory()->createElement(['volumeId' => $this->volume->id, 'folderId' => $root->id, 'filename' => 'photo.png']);
        $newName = AssetModel::factory()->createElement(['volumeId' => $this->volume->id, 'folderId' => $root->id, 'filename' => 'My-Photo.png']);
        $disk->put('Banners/photo.png', 'moved');
        $disk->put('photo.png', 'same name');
        $disk->put('My-Photo.png', 'new name');

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $asset->id,
            'folderId' => $root->id,
            'filename' => 'My Photo.png',
            'force' => true,
        ])->assertOk()->assertJsonMissingPath('conflict');

        expect(Asset::find()->id($asset->id)->one())->folderId->toBe($root->id)->filename->toBe('My-Photo.png')
            ->and(Asset::find()->id($sameName->id)->exists())->toBeTrue()
            ->and(Asset::find()->id($newName->id)->exists())->toBeFalse()
            ->and($disk->get('photo.png'))->toBe('same name')
            ->and($disk->get('My-Photo.png'))->toBe('moved');
    });

    it('renames an asset within its folder when forced', function () {
        $disk = Storage::fake('test-disk');
        $root = app(Folders::class)->getRootFolderByVolumeId($this->volume->id);
        $asset = AssetModel::factory()->createElement(['volumeId' => $this->volume->id, 'folderId' => $root->id, 'filename' => 'photo.png']);
        $disk->put('photo.png', 'contents');

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $asset->id,
            'folderId' => $root->id,
            'filename' => 'renamed.png',
            'force' => true,
        ])->assertOk()->assertJsonMissingPath('conflict');

        expect(Asset::find()->id($asset->id)->one()?->filename)->toBe('renamed.png')
            ->and($disk->get('renamed.png'))->toBe('contents')
            ->and($disk->exists('photo.png'))->toBeFalse();
    });
});

describe('downloadAsset', function () {
    it('requires authentication', function () {
        auth()->logout();

        postJson(action([ActionController::class, 'downloadAsset']), [
            'assetId' => 1,
        ])->assertUnauthorized();
    });

    it('validates download asset input', function () {
        postJson(action([ActionController::class, 'downloadAsset']))
            ->assertJsonValidationErrors(['assetId']);
    });
});

describe('showInFolder', function () {
    it('requires authentication', function () {
        auth()->logout();

        postJson(action([ActionController::class, 'showInFolder']), [
            'assetId' => 1,
        ])->assertUnauthorized();
    });

    it('validates show in folder input', function () {
        postJson(action([ActionController::class, 'showInFolder']))
            ->assertJsonValidationErrors(['assetId']);
    });

    it('rejects a non-integer asset id', function () {
        postJson(action([ActionController::class, 'showInFolder']), [
            'assetId' => ['filename' => 'findme.jpg'],
        ])->assertJsonValidationErrors(['assetId']);
    });

    it('can show asset in folder', function () {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'findme.jpg',
        ]);

        postJson(action([ActionController::class, 'showInFolder']), [
            'assetId' => $asset->id,
        ])
            ->assertOk()
            ->assertJsonStructure(['filename', 'sourcePath'])
            ->assertJsonPath('filename', 'findme.jpg');
    });
});

describe('moveInfo', function () {
    it('rejects invalid folder IDs', function () {
        postJson(action([ActionController::class, 'moveInfo']), ['folderIds' => ['x']])
            ->assertJsonValidationErrors(['folderIds.0']);
    });

    it('requires authentication', function () {
        auth()->logout();

        postJson(action([ActionController::class, 'moveInfo']))
            ->assertUnauthorized();
    });

    it('can get move info', function () {
        $asset = AssetModel::factory()->create([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
        ]);

        postJson(action([ActionController::class, 'moveInfo']), [
            'assetIds' => [$asset->id],
        ])
            ->assertOk()
            ->assertJsonStructure(['count', 'totalSize']);
    });

    it('returns count and total size for folder ids', function () {
        AssetModel::factory()->count(3)->create([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
        ]);

        postJson(action([ActionController::class, 'moveInfo']), [
            'folderIds' => [$this->folder->id],
        ])
            ->assertOk()
            ->assertJsonPath('count', 3);
    });
});
