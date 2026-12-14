<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\FileKind;
use CraftCms\Cms\Asset\Events\AssetReplacing;
use CraftCms\Cms\Asset\Events\PreviewHandlerResolving;
use CraftCms\Cms\Asset\Events\ThumbUrlResolving;
use CraftCms\Cms\Asset\Exceptions\AssetDisallowedExtensionException;
use CraftCms\Cms\Asset\Exceptions\AssetTransformDriverNotFoundException;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Asset\PreviewHandlers\Text;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Image\Data\ImageColors;
use CraftCms\Cms\Image\Data\ImageSample;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidating;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Facades\Assets as AssetsFacade;
use CraftCms\Cms\Support\Facades\Images as ImagesFacade;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Tests\TestClasses\Asset\ControlPanelAssetTransformDriver;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->assets = app(Assets::class);

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/assets-test/test-disk'),
    ]);
});

it('is a singleton', function () {
    expect(AssetsFacade::getFacadeRoot())->toBe(app(Assets::class));
    expect($this->assets)->toBe(app(Assets::class));
});

it('can get an asset by id', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $assetModel = AssetModel::factory()->create([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
    ]);

    $asset = $this->assets->getAssetById($assetModel->id);

    expect($asset)->toBeInstanceOf(Asset::class);
});

it('returns null for non-existent asset id', function () {
    expect($this->assets->getAssetById(999))->toBeNull();
});

it('can get total assets', function () {
    expect($this->assets->getTotalAssets())->toBe(0);

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    AssetModel::factory()->count(3)->create([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
    ]);

    expect($this->assets->getTotalAssets())->toBe(3);
});

it('resolves thumbnail dimensions for table and card sizes', function (?int $width, ?int $height, int $size, array $expected) {
    $asset = AssetModel::factory()->createElement(['width' => $width, 'height' => $height]);

    expect($this->assets->getThumbDimensions($asset, $size))->toBe($expected);
})->with([
    'landscape' => [800, 400, 30, [30, 15]],
    'portrait' => [400, 600, 60, [40, 60]],
    'card' => [800, 400, 128, [128, 128]],
    'missing dimensions' => [null, null, 30, [30, 30]],
]);

it('dispatches ThumbUrlResolving event in getThumbUrl', function () {
    Event::fake([ThumbUrlResolving::class]);

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.txt',
        'kind' => 'text',
    ]);

    $this->assets->getThumbUrl($asset, 100);

    Event::assertDispatched(fn (ThumbUrlResolving $event) => $event->asset->id === $asset->id
        && $event->width === 100
        && $event->height === 100
        && $event->mode === ImageTransformMode::Crop);
});

it('uses ThumbUrlResolving event url when set', function () {
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) {
        $event->url = 'https://example.com/custom-thumb.jpg';
    });

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.jpg',
        'kind' => 'image',
    ]);

    $url = $this->assets->getThumbUrl($asset, 100);

    expect($url)->toBe('https://example.com/custom-thumb.jpg');
});

it('renders non-image thumbnails and previews through the selected driver', function () {
    $driver = new ControlPanelAssetTransformDriver;
    $driver->register();
    useAssetTransformer('test');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.pdf',
        'kind' => FileKind::Pdf->value,
        'width' => 600,
        'height' => 800,
    ]);

    expect($this->assets->getThumbUrl($asset, 120, 80))->toBe('/transforms/120x80.webp')
        ->and($this->assets->getImagePreviewUrl($asset, 1000, 1000))->toBe('/transforms/1000x1000.webp')
        ->and(array_column($driver->requests, 'parameters'))->toBe([
            ['height' => 80, 'mode' => 'crop', 'width' => 120],
            ['height' => 1000, 'mode' => 'crop', 'width' => 1000],
        ]);
});

it('uses file-kind images only when the selected driver does not support the source', function () {
    new ControlPanelAssetTransformDriver(
        new NotSupportedException('unsupported'),
    )->register();
    useAssetTransformer('test');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.pdf',
        'kind' => FileKind::Pdf->value,
    ]);
    expect($this->assets->getThumbUrl($asset, 100))->toBe(Url::actionUrl('assets/icon', ['extension' => 'pdf']))
        ->and($this->assets->getThumbUrl($asset, 100, iconFallback: false))->toBeNull()
        ->and($this->assets->getImagePreviewUrl($asset, 1000, 1000))->toBe(Url::actionUrl('assets/icon', ['extension' => 'pdf']));

    request()->cookies->set(Theme::COOKIE, 'dark');

    expect($this->assets->getThumbUrl($asset, 100))->toBe(Url::actionUrl('assets/icon', ['extension' => 'pdf', 'theme' => 'dark']));
});

it('does not disguise control-panel transform configuration failures as file-kind images', function () {
    useAssetTransformer('missing');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.pdf',
        'kind' => FileKind::Pdf->value,
    ]);

    expect(fn () => $this->assets->getThumbUrl($asset, 100))
        ->toThrow(AssetTransformDriverNotFoundException::class)
        ->and(fn () => $this->assets->getImagePreviewUrl($asset, 1000, 1000))
        ->toThrow(AssetTransformDriverNotFoundException::class);
});

it('dispatches PreviewHandlerResolving event', function () {
    Event::fake([PreviewHandlerResolving::class]);

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.txt',
        'kind' => 'text',
    ]);

    $this->assets->getAssetPreviewHandler($asset);

    Event::assertDispatched(PreviewHandlerResolving::class);
});

it('returns default preview handler for known asset kinds', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);

    $textAsset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.txt',
        'kind' => FileKind::Text->value,
    ]);

    $handler = $this->assets->getAssetPreviewHandler($textAsset);

    expect($handler)->toBeInstanceOf(Text::class);
});

it('marks text previews with the language to highlight them as', function (string $filename, string $kind, string $contents, string $expected) {
    $disk = Storage::fake('test-disk');
    config()->set('filesystems.disks.test-disk.root', $disk->path(''));
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => $filename,
        'kind' => $kind,
    ]);
    $disk->put($filename, $contents);

    $html = $this->assets->getAssetPreviewHandler($asset)->getPreviewHtml();

    expect($html)->toContain("<code data-language=\"$kind\">$expected</code>")
        ->and($html)->not->toContain('Prism');
})->with([
    'pretty-printed JSON' => ['data.json', FileKind::Json->value, '{"a":1}', "{\n    \"a\": 1\n}"],
    'Markdown' => ['readme.md', FileKind::Markdown->value, '# Hi', '# Hi'],
    'escaped HTML' => ['page.html', FileKind::Html->value, '<b>hi</b>', '&lt;b&gt;hi&lt;/b&gt;'],
]);

it('returns null preview handler for unknown asset kinds', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);

    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'test.xyz',
        'kind' => 'unknown',
    ]);

    $handler = $this->assets->getAssetPreviewHandler($asset);

    expect($handler)->toBeNull();
});

it('can get the temporary asset upload disk', function () {
    $disk = $this->assets->getTempAssetUploadDisk();

    expect($disk)->toBeInstanceOf(FilesystemAdapter::class);
});

it('can create a temp asset query', function () {
    $query = $this->assets->createTempAssetQuery();

    expect($query)->toBeInstanceOf(AssetQuery::class);
});

it('can get name replacement in folder when no conflict', function () {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);

    app()->forgetInstance(Folders::class);

    $rootFolder = app(Folders::class)->getRootFolderByVolumeId($volume->id);

    $result = $this->assets->getNameReplacementInFolder('unique-file.jpg', $rootFolder->id);

    expect($result)->toBe('unique-file.jpg');
});

it('dispatches AssetReplacing event with filename', function () {
    Event::fake([AssetReplacing::class]);

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
    ]);

    $tempFile = tempnam(sys_get_temp_dir(), 'craft_test_');
    file_put_contents($tempFile, 'test content');

    try {
        $this->assets->replaceAssetFile($asset, $tempFile, 'new-filename.jpg');
    } catch (Throwable) {
        // The save may fail due to missing filesystem setup, but the event should still fire
    }

    Event::assertDispatched(fn (AssetReplacing $event) => $event->asset->id === $asset->id
        && $event->filename === 'new-filename.jpg');

    @unlink($tempFile);
});

it('invalidates asset transforms once for each source lifecycle operation', function (Closure $operation) {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $rootFolder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $folder = VolumeFolderModel::factory()->create([
        'volumeId' => $volume->id,
        'name' => 'source',
        'parentId' => $rootFolder->id,
        'path' => 'source/',
    ]);
    $destination = VolumeFolderModel::factory()->create([
        'volumeId' => $volume->id,
        'name' => 'destination',
        'parentId' => $rootFolder->id,
        'path' => 'destination/',
    ]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => fake()->uuid().'.txt',
        'kind' => FileKind::Text->value,
    ]);
    $asset->getVolume()->sourceDisk()->put($asset->getPath(), 'source');
    Event::fake([AssetTransformsInvalidating::class]);

    $operation($this->assets, $asset, $destination->id);

    Event::assertDispatchedTimes(AssetTransformsInvalidating::class, 1);
})->with([
    'replacement' => [function (Assets $assets, Asset $asset): void {
        $replacement = tempnam(sys_get_temp_dir(), 'craft-asset-replacement-');
        file_put_contents($replacement, 'replacement');
        $assets->replaceAssetFile($asset, $replacement, $asset->getFilename());
    }],
    'movement' => [function (Assets $assets, Asset $asset, int $destinationId): void {
        $result = $assets->moveAsset($asset, app(Folders::class)->getFolderById($destinationId));

        expect($result)->toBeTrue();
    }],
    'renaming' => [function (Assets $assets, Asset $asset): void {
        $assets->moveAsset($asset, $asset->getFolder(), 'renamed-'.$asset->getFilename());
    }],
    'deletion' => [function (Assets $assets, Asset $asset): void {
        app(Elements::class)->deleteElement($asset, true);
    }],
]);

it('preserves visibility when renaming an asset within its volume', function (string $subpath) {
    $disk = Storage::fake('test-disk');
    config()->set('filesystems.disks.test-disk.root', $disk->path(''));
    $volume = Volume::factory()->create(['disk' => 'test-disk', 'subpath' => $subpath]);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'document.txt',
        'kind' => FileKind::Text->value,
    ]);
    $disk->put($subpath.'document.txt', 'contents', 'public');

    expect($this->assets->moveAsset($asset, $folder, 'renamed.txt'))->toBeTrue();

    $disk->assertMissing($subpath.'document.txt');
    expect($disk->get($subpath.'renamed.txt'))->toBe('contents')
        ->and($disk->getVisibility($subpath.'renamed.txt'))->toBe('public')
        ->and(Asset::findOne($asset->id)->filename)->toBe('renamed.txt');
})->with(['root' => '', 'subpath' => 'uploads/']);

it('refuses to move an asset when either path is reserved outside the controller', function (bool $direct, string $reserved) {
    $disk = Storage::fake('test-disk');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'source.txt',
        'kind' => FileKind::Text->value,
    ]);
    $disk->put('source.txt', 'contents');
    $lock = $this->assets->replacementLock($folder, $reserved);
    expect($lock->get())->toBeTrue();
    try {
        if ($direct) {
            $asset->newFilename = 'My File';
            expect(app(Elements::class)->saveElement($asset))->toBeFalse();
        } else {
            expect($this->assets->moveAsset($asset, $folder, 'My File'))->toBeFalse();
        }
    } finally {
        $lock->release();
    }

    expect($disk->get('source.txt'))->toBe('contents')
        ->and(Asset::findOne($asset->id)->getPath())->toBe('source.txt');
    $disk->assertMissing('My-File.txt');
})->with(['direct save' => true, 'move' => false])->with(['source.txt', 'My-File.txt']);

it('uses the disk native move when renaming within a volume', function () {
    $disk = Storage::fake('test-disk');
    config()->set('filesystems.disks.test-disk.root', $disk->path(''));
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'document.txt',
        'kind' => FileKind::Text->value,
    ]);
    $nativeDisk = Mockery::mock(FilesystemAdapter::class);
    $nativeDisk->shouldReceive('path')->with('document.txt')->andReturn('/document.txt');
    $nativeDisk->shouldReceive('path')->with('renamed.txt')->andReturn('/renamed.txt');
    $nativeDisk->shouldReceive('exists')->with('renamed.txt')->andReturnFalse();
    $nativeDisk->shouldReceive('move')->once()->with('document.txt', 'renamed.txt')->andReturnTrue();
    Storage::set('test-disk', $nativeDisk);

    expect($this->assets->moveAsset($asset, $folder, 'renamed.txt'))->toBeTrue();
});

it('protects existing files when uploading with a folder already assigned', function (bool $reserved) {
    $disk = Storage::fake('test-disk');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $disk->put('document.txt', 'original');
    $upload = UploadedFile::fake()->createWithContent('document.txt', 'incoming');
    $asset = new Asset;
    $asset->tempFilePath = $upload->getPathname();
    $asset->setFilename('document.txt');
    $asset->folderId = $folder->id;
    $asset->setVolumeId($volume->id);
    $asset->avoidFilenameConflicts = true;

    if ($reserved) {
        $asset->newFolderId = $folder->id;
        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);
        $lock = $this->assets->replacementLock($folder, 'document.txt');
        expect($lock->get())->toBeTrue();
    }
    try {
        $saved = app(Elements::class)->saveElement($asset);
    } finally {
        if ($reserved) {
            $lock->release();
        }
    }

    expect($disk->get('document.txt'))->toBe('original');
    if ($reserved) {
        expect($saved)->toBeFalse()
            ->and(Asset::find()->folderId($folder->id)->exists())->toBeFalse();
    } else {
        expect($saved)->toBeTrue()
            ->and($disk->get(Asset::findOne($asset->id)->getPath()))->toBe('incoming');
    }
})->with(['reserved' => true, 'available' => false]);

it('keeps replacement bytes in a volume with a subpath unless reserved', function (bool $reserved) {
    $disk = Storage::fake('test-disk');
    config()->set('filesystems.disks.test-disk.root', $disk->path(''));
    $volume = Volume::factory()->create(['disk' => 'test-disk', 'subpath' => 'uploads/']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'document.txt',
        'kind' => FileKind::Text->value,
    ]);
    $disk->put('uploads/document.txt', 'original');
    $replacement = UploadedFile::fake()->createWithContent('document.txt', 'replacement');

    if ($reserved) {
        $lock = $this->assets->replacementLock($folder, 'document.txt');
        expect($lock->get())->toBeTrue();
    }
    try {
        $this->assets->replaceAssetFile($asset, $replacement->getPathname(), 'document.txt');
    } finally {
        if ($reserved) {
            $lock->release();
        }
    }

    if ($reserved) {
        expect($disk->get('uploads/document.txt'))->toBe('original')
            ->and($asset->errors()->isNotEmpty())->toBeTrue();

        return;
    }

    expect($asset->errors()->getMessages())->toBe([]);
    expect($disk->get('uploads/document.txt'))->toBe('replacement')
        ->and(Asset::findOne($asset->id)->size)->toBe(11);
})->with(['reserved' => true, 'available' => false]);

it('rejects replacing an asset file under a filename with a disallowed extension', function (string $filename) {
    $disk = Storage::fake('test-disk');
    config()->set('filesystems.disks.test-disk.root', $disk->path(''));
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $folder = app(Folders::class)->getRootFolderByVolumeId($volume->id);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => $filename,
        'kind' => FileKind::Unknown->value,
    ]);
    $replacement = UploadedFile::fake()->createWithContent('document.txt', 'replacement');

    expect(fn () => $this->assets->replaceAssetFile($asset, $replacement->getPathname(), $asset->getFilename()))
        ->toThrow(AssetDisallowedExtensionException::class);

    $disk->assertMissing($filename);
})->with(['document.php', 'document.txt.php', 'document']);

it('moves existing assets between volumes while preserving their contents and metadata', function (bool $sameDisk) {
    config()->set('filesystems.disks.asset-move-destination', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-move-destination'),
    ]);
    $sourceDisk = Storage::fake('test-disk');
    $destinationDisk = $sameDisk ? $sourceDisk : Storage::fake('asset-move-destination');
    $sourceVolume = Volume::factory()->create(['disk' => 'test-disk']);
    $destinationVolume = Volume::factory()->create(['disk' => $sameDisk ? 'test-disk' : 'asset-move-destination']);
    $sourceFolder = app(Folders::class)->getRootFolderByVolumeId($sourceVolume->id);
    $destinationFolder = app(Folders::class)->getRootFolderByVolumeId($destinationVolume->id);
    $image = UploadedFile::fake()->image('photo.png', 13, 17);
    $bytes = file_get_contents($image->getPathname());
    $modified = now()->subDay()->startOfSecond();
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $sourceVolume->id,
        'folderId' => $sourceFolder->id,
        'filename' => 'photo.png',
        'kind' => FileKind::Image->value,
        'size' => strlen($bytes),
        'width' => 13,
        'height' => 17,
        'dateModified' => $modified,
    ]);
    $sourceDisk->put('photo.png', $bytes);
    $asset = Asset::findOne($asset->id);
    $modified = $asset->dateModified;
    $filename = 'moved.png';

    expect($this->assets->moveAsset($asset, $destinationFolder, $filename))->toBeTrue();

    expect($destinationDisk->get($filename))->toBe($bytes);
    $sourceDisk->assertMissing('photo.png');

    $saved = Asset::findOne($asset->id);
    expect($saved->folderId)->toBe($destinationFolder->id)
        ->and($saved->getVolumeId())->toBe($destinationVolume->id)
        ->and($saved->getFilename())->toBe($filename)
        ->and($saved->kind)->toBe(FileKind::Image->value)
        ->and($saved->size)->toBe(strlen($bytes))
        ->and($saved->getWidth())->toBe(13)
        ->and($saved->getHeight())->toBe(17)
        ->and($saved->dateModified->getTimestamp())->toBe($modified->getTimestamp());
})->with([
    'same disk' => [true],
    'different disks' => [false],
]);

it('resets caches', function () {
    $this->assets->reset();

    // No error means the reset worked
    expect(true)->toBeTrue();
});

it('passes explicit modes and bounds to the driver without treating event mode as a control', function (ImageTransformMode $mode) {
    $driver = new ControlPanelAssetTransformDriver;
    $driver->register();
    useAssetTransformer('test');
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $asset = AssetModel::factory()->createElement(['volumeId' => $volume->id]);
    $requests = [];
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) use (&$requests) {
        $requests[] = [$event->asset, $event->width, $event->height, $event->mode];
        $event->mode = ImageTransformMode::Crop;
    });

    expect($this->assets->getThumbUrl($asset, 120, 80, mode: $mode))->toBe('/transforms/120x80.webp')
        ->and($requests)->toBe([[$asset, 120, 80, $mode]])
        ->and($driver->requests[0]->parameters)->toBe(['height' => 80, 'mode' => $mode->value, 'width' => 120])
        ->and(new ThumbUrlResolving($asset, 120, 80)->mode)->toBe(ImageTransformMode::Crop);
})->with([
    'crop' => ImageTransformMode::Crop,
    'fit' => ImageTransformMode::Fit,
    'stretch' => ImageTransformMode::Stretch,
    'letterbox' => ImageTransformMode::Letterbox,
]);

it('honors empty thumbnail URL overrides without calling the driver', function () {
    useAssetTransformer('missing');
    $asset = AssetModel::factory()->createElement();
    Event::listen(ThumbUrlResolving::class, function (ThumbUrlResolving $event) {
        $event->url = '';
    });

    expect($this->assets->getThumbUrl($asset, 120, mode: ImageTransformMode::Fit))->toBe('');
});

describe('colors', function () {
    beforeEach(function () {
        $volume = Volume::factory()->create(['disk' => 'test-disk']);
        $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
        $this->asset = AssetModel::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => 'photo.png',
            'kind' => FileKind::Image->value,
        ]);
    });

    function colorsImage(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'craft-colors-').'.png';
        $image = imagecreatetruecolor(100, 100);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 40));
        imagepng($image, $path);

        return $path;
    }

    it('are stored when an image file comes in', function () {
        $this->assets->replaceAssetFile($this->asset, colorsImage(), 'photo.png');

        expect(Asset::find()->id($this->asset->id)->one()->analysis?->colors?->dominant)->toBe('#c81e28');
    });

    it('are cleared when the file is replaced by one that isn’t an image', function () {
        $this->assets->replaceAssetFile($this->asset, colorsImage(), 'photo.png');

        $replacement = tempnam(sys_get_temp_dir(), 'craft-colors-');
        file_put_contents($replacement, 'not an image');
        $this->assets->replaceAssetFile(Asset::find()->id($this->asset->id)->one(), $replacement, 'photo.txt');

        expect(Asset::find()->id($this->asset->id)->one()->analysis)->toBeNull();
    });

    it('are stored as inconclusive when none can be sampled', function () {
        $images = Mockery::mock(ImagesFacade::getFacadeRoot());
        $images->shouldReceive('sample')->andReturn(new ImageSample);
        ImagesFacade::swap($images);

        $this->assets->replaceAssetFile($this->asset, colorsImage(), 'photo.png');

        expect(AssetModel::findOrFail($this->asset->id)->analysis['colors'])->toEqual(['dominant' => null, 'grid' => [], 'palette' => [], 'luminance' => [], 'weights' => []])
            ->and(Asset::find()->id($this->asset->id)->one()->analysis?->colors)->toEqual(new ImageColors);
    });

    it('forgets what was found in the old file when the file is replaced', function () {
        $this->assets->replaceAssetFile($this->asset, colorsImage(), 'photo.png');
        $asset = Asset::find()->id($this->asset->id)->one();
        $asset->analysis = $asset->analysis->withTags(['harbor'], 'Pier 9');
        app(Elements::class)->saveElement($asset);

        $this->assets->replaceAssetFile(Asset::find()->id($this->asset->id)->one(), colorsImage(), 'photo.png');
        $analysis = Asset::find()->id($this->asset->id)->one()->analysis;

        expect($analysis?->colors?->dominant)->toBe('#c81e28')
            ->and($analysis?->keywords)->toBeNull()
            ->and($analysis?->text)->toBeNull();
    });

    it('can’t be set from a request', function () {
        $this->asset->setAttributesFromRequest([
            'analysis' => ['colors' => ['dominant' => '#000000'], 'keywords' => ['harbor']],
            'colors' => ['dominant' => '#000000'],
        ]);

        expect($this->asset->analysis)->toBeNull();
    });
});

it('dates a replaced file by where it was stored, so indexing doesn’t mistake it for a changed file', function () {
    $path = tempnam(sys_get_temp_dir(), 'craft-colors-');
    file_put_contents($path, 'not an image');
    touch($path, time() - 3600);
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    $original = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolderModel::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'notes.txt',
    ]);

    $this->assets->replaceAssetFile($original, $path, 'notes.txt');
    $asset = Asset::find()->id($original->id)->one();

    expect($asset->dateModified->getTimestamp())
        ->toBe(Storage::disk('test-disk')->lastModified($asset->getPath()));
});

describe('metadata', function () {
    beforeEach(function () {
        $volume = Volume::factory()->create(['disk' => 'test-disk']);
        $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
        $this->asset = AssetModel::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => 'photo.jpg',
            'kind' => FileKind::Image->value,
        ]);
    });

    afterEach(function () {
        deleteMetadataJpegs();
    });

    it('is read when an image file comes in, before the file is cleaned', function () {
        $path = metadataJpeg(xmpPacket(
            '<dc:creator><rdf:Seq><rdf:li>Ada Park</rdf:li></rdf:Seq></dc:creator>',
            'photoshop:DateCreated="2026-05-01T19:42:10"',
        ));

        $this->assets->replaceAssetFile($this->asset, $path, 'photo.jpg');

        expect(Asset::find()->id($this->asset->id)->one()->analysis->metadata)
            ->creator->toBe('Ada Park')
            ->dateTaken->toBe('2026-05-01T19:42:10');
    });

    it('fills in missing alt text', function (?string $alt, string $expected) {
        $this->asset->alt = $alt;
        $path = metadataJpeg(xmpPacket('<dc:description><rdf:Alt><rdf:li xml:lang="x-default">Boats at dusk</rdf:li></rdf:Alt></dc:description>'));

        $this->assets->replaceAssetFile($this->asset, $path, 'photo.jpg');

        expect(Asset::find()->id($this->asset->id)->one()->alt)->toBe($expected);
    })->with([
        'missing' => [null, 'Boats at dusk'],
        'already set' => ['A pier', 'A pier'],
    ]);

    it('keeps where an image was taken, even once cleaning strips its GPS coordinates from the file', function (bool $sanitize) {
        $this->asset->sanitizeOnUpload = $sanitize;

        $this->assets->replaceAssetFile($this->asset, metadataJpeg(exif: ['gps' => [
            'latitude' => [48, 12, 30],
            'latitudeRef' => 'N',
            'longitude' => [16, 22, 12],
            'longitudeRef' => 'E',
        ]]), 'photo.jpg');
        $metadata = Asset::find()->id($this->asset->id)->one()->analysis->metadata;

        expect([$metadata->latitude, $metadata->longitude])->toBe([48.208333, 16.37]);
    })->with([
        'cleaned' => [true],
        'not cleaned' => [false],
    ])->skip(! function_exists('exif_read_data'), 'Needs the exif extension.');

    it('makes images searchable by the keywords they were tagged with', function () {
        $path = metadataJpeg(iptc: ['2#025' => ['harbor', 'boats']]);

        $this->assets->replaceAssetFile($this->asset, $path, 'photo.jpg');

        expect(Asset::find()->id($this->asset->id)->one()->getSearchKeywords('keywords'))->toBe('harbor boats');
    });

    it('makes images searchable by their embedded description, along with their keywords', function () {
        $path = metadataJpeg(iptc: ['2#025' => ['harbor'], '2#120' => 'Boats at dusk']);

        $this->assets->replaceAssetFile($this->asset, $path, 'photo.jpg');

        expect(Asset::find()->id($this->asset->id)->one()->getSearchKeywords('keywords'))->toBe('harbor Boats at dusk');
    });
});

describe('titles', function () {
    beforeEach(function () {
        $this->volume = Volume::factory()->create(['disk' => 'test-disk']);
        $this->folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id]);
    });

    afterEach(function () {
        deleteMetadataJpegs();
    });

    it('come from the file’s embedded title when it’s uploaded', function (?string $embedded) {
        $path = metadataJpeg($embedded === null ? null : xmpPacket("<dc:title><rdf:Alt><rdf:li xml:lang=\"x-default\">$embedded</rdf:li></rdf:Alt></dc:title>"));
        $asset = new Asset;
        $asset->tempFilePath = $path;
        $asset->setFilename($filename = uniqid('IMG_').'.jpg');
        $asset->newFolderId = $this->folder->id;
        $asset->setVolumeId($this->volume->id);
        $asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);

        expect(app(Elements::class)->saveElement($asset))->toBeTrue()
            ->and(Asset::find()->id($asset->id)->one()->title)->toBe($embedded ?? AssetsHelper::filename2Title(pathinfo($filename, PATHINFO_FILENAME)));
    })->with([
        'embedded' => ['Harbor at dusk'],
        'none' => [null],
    ]);

    it('stay as they are when the file is replaced', function () {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => $filename = uniqid('IMG_').'.jpg',
            'kind' => FileKind::Image->value,
        ]);
        $asset->title = 'IMG 4759';
        app(Elements::class)->saveElement($asset);

        $this->assets->replaceAssetFile($asset, metadataJpeg(xmpPacket('<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Harbor at dusk</rdf:li></rdf:Alt></dc:title>')), $filename);

        expect(Asset::find()->id($asset->id)->one()->title)->toBe('IMG 4759');
    });

    it('come from a replacement file’s embedded title while they’re still the filename one', function () {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => $filename = 'IMG_4759.jpg',
            'kind' => FileKind::Image->value,
        ]);
        $asset->title = AssetsHelper::filename2Title(pathinfo($filename, PATHINFO_FILENAME));
        app(Elements::class)->saveElement($asset);

        $this->assets->replaceAssetFile($asset, metadataJpeg(xmpPacket('<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Harbor at dusk</rdf:li></rdf:Alt></dc:title>')), $filename);

        expect(Asset::find()->id($asset->id)->one()->title)->toBe('Harbor at dusk');
    });
});
