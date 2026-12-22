<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Yii2Adapter\Http\FallbackTransformController;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\Crypt;

use function Illuminate\Filesystem\join_paths;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    config()->set('filesystems.disks.fallback-transform-test', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/fallback-transform-test'),
    ]);

    $this->volume = Volume::factory()->create(['disk' => 'fallback-transform-test']);
    $this->folder = VolumeFolder::factory()->create(['volumeId' => $this->volume->id]);
});

it('rejects an invalid transform parameter', function(): void {
    $this->get(action(FallbackTransformController::class, ['transform' => 'invalid-data']))
        ->assertStatus(400);
});

it('serves originals from the source filesystem', function(): void {
    $asset = Asset::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'source.jpg',
        'kind' => 'image',
    ]);
    $asset->getVolume()->sourceDisk()->put($asset->getPath(), 'original-bytes');

    $response = $this->get(action(FallbackTransformController::class, [
        'transform' => Crypt::encrypt($asset->id . ',original'),
    ]))
        ->assertOk()
        ->assertStreamedContent('original-bytes')
        ->assertHeader('Cache-Control', 'max-age=86400, public');

    // A shared cache could replay a session cookie to other visitors.
    expect($response->headers->getCookies())->toBe([]);
});

it('serves existing fallback transform files', function(): void {
    $asset = Asset::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'source.jpg',
        'kind' => 'image',
    ]);
    $transformString = '_101x99_crop_center-center_none';
    $path = Path::imageTransforms(join_paths($transformString, "{$asset->id}.jpg"));
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, 'transform-bytes');

    $this->get(action(FallbackTransformController::class, [
        'transform' => Crypt::encrypt("{$asset->id},{$transformString}"),
    ]))
        ->assertOk()
        ->assertStreamedContent('transform-bytes')
        ->assertHeader('Cache-Control', 'max-age=86400, public');
});

it('picks the transform from the query string, not the request body', function(): void {
    $create = function(string $filename, string $bytes): \CraftCms\Cms\Asset\Elements\Asset {
        $asset = Asset::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => $filename,
            'kind' => 'image',
        ]);
        $asset->getVolume()->sourceDisk()->put($asset->getPath(), $bytes);

        return $asset;
    };
    $requested = $create('requested.jpg', 'requested-bytes');
    $other = $create('other.jpg', 'other-bytes');

    $this->json('GET', action(FallbackTransformController::class, [
        'transform' => Crypt::encrypt($requested->id . ',original'),
    ]), ['transform' => Crypt::encrypt($other->id . ',original')])
        ->assertOk()
        ->assertStreamedContent('requested-bytes');
});
