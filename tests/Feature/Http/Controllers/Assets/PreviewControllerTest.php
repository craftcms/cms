<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Http\Controllers\Assets\PreviewController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/preview-controller-test/test-disk'),
    ]);

    $this->volume = Volume::factory()->create(['disk' => 'test-disk']);
    $this->folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id]);
});

it('requires authentication', function (): void {
    auth()->logout();

    postJson(action([PreviewController::class, 'previewThumb']), [
        'assetId' => 1,
        'width' => 100,
        'height' => 100,
    ])->assertUnauthorized();
});

it('validates preview thumb input', function (): void {
    postJson(action([PreviewController::class, 'previewThumb']))
        ->assertJsonValidationErrors(['assetId', 'width', 'height']);
});

it('can preview a thumb', function (): void {
    Queue::fake();
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'test.jpg',
        'kind' => 'image',
    ]);

    $response = postJson(action([PreviewController::class, 'previewThumb']), [
        'assetId' => $asset->id,
        'width' => 100,
        'height' => 100,
    ])
        ->assertOk()
        ->assertJsonStructure(['img']);

    expect($response->json('img'))->toContain('<craft-thumbnail');
});

it('flags an animated preview thumb', function (): void {
    Queue::fake();
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'test.gif',
        'kind' => 'image',
    ]);

    $response = postJson(action([PreviewController::class, 'previewThumb']), [
        'assetId' => $asset->id,
        'width' => 100,
        'height' => 100,
    ])->assertOk();

    expect($response->json('img'))->toContain('animated');
});

it('validates preview file input', function (): void {
    postJson(action([PreviewController::class, 'previewFile']))
        ->assertJsonValidationErrors(['assetId', 'requestId']);
});

it('can preview a file', function (): void {
    // Create the file on disk so the preview handler can open it
    $diskRoot = storage_path('framework/testing/preview-controller-test/test-disk');
    if (! is_dir($diskRoot)) {
        mkdir($diskRoot, 0755, true);
    }
    file_put_contents($diskRoot.'/test.txt', 'Hello world');

    $asset = AssetModel::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'test.txt',
        'kind' => 'text',
    ]);

    postJson(action([PreviewController::class, 'previewFile']), [
        'assetId' => $asset->id,
        'requestId' => 'req-123',
    ])
        ->assertOk()
        ->assertJsonStructure(['previewHtml', 'requestId'])
        ->assertJsonPath('requestId', 'req-123');
});

describe('image previews', function (): void {
    beforeEach(function (): void {
        $this->volume->update(['hasUrls' => true]);
        $this->image = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'uploaderId' => auth()->id(),
            'width' => 640,
            'height' => 480,
        ]);
    });

    it('respects focal point permissions', function (array $permissions, string|false $mode): void {
        $uid = $this->volume->uid;
        actingAs(UserModel::factory()->withPermissions([
            'accessCp', "viewAssets:$uid", "viewPeerAssets:$uid",
            ...array_map(fn (string $permission) => "$permission:$uid", $permissions),
        ])->createElement());

        $html = postJson(action([PreviewController::class, 'previewFile']), [
            'assetId' => $this->image->id,
            'requestId' => 'req-123',
        ])->assertOk()->json('previewHtml');

        expect($html)->toContainTag('img', ['data-uid' => $this->image->uid])
            ->toContainTag('div', ['data-focal-point' => $mode, 'data-focal-point-toggle' => $mode === 'edit']);
    })->with([
        'view only' => [[], false],
        'edit own images only' => [['saveAssets', 'savePeerAssets', 'editImages'], 'view'],
        'edit peer images' => [['saveAssets', 'savePeerAssets', 'editImages', 'editPeerImages'], 'edit'],
    ]);

    it('forbids previewing another user’s image without permission to view it', function (): void {
        actingAs(UserModel::factory()->withPermissions(['accessCp', "viewAssets:{$this->volume->uid}"])->createElement());

        postJson(action([PreviewController::class, 'previewFile']), [
            'assetId' => $this->image->id,
            'requestId' => 'req-123',
        ])->assertForbidden();
    });
});
