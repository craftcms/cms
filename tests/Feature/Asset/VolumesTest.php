<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Data\Volume as VolumeData;
use CraftCms\Cms\Asset\Events\FolderCreated;
use CraftCms\Cms\Asset\Events\VolumeDeleted;
use CraftCms\Cms\Asset\Events\VolumeDeleting;
use CraftCms\Cms\Asset\Events\VolumeDeletionApplied;
use CraftCms\Cms\Asset\Events\VolumeSaved;
use CraftCms\Cms\Asset\Events\VolumeSaving;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Volumes as VolumesFacade;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->volumes = app(Volumes::class);

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volumes-test/test-disk'),
    ]);
});

it('is a singleton', function (): void {
    expect(VolumesFacade::getFacadeRoot())->toBe(app(Volumes::class));
    expect($this->volumes)->toBe(app(Volumes::class));
});

it('can get all volumes', function (): void {
    expect($this->volumes->getAllVolumes())->toBeEmpty();
    expect($this->volumes->getAllVolumeIds())->toBeEmpty();
    expect($this->volumes->getTotalVolumes())->toBe(0);

    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getAllVolumes()->pluck('id'))->toContain($volume->id);
    expect($this->volumes->getAllVolumeIds())->toContain($volume->id);
    expect($this->volumes->getTotalVolumes())->toBe(1);
});

it('can get viewable volumes in console', function (): void {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    // In console, all volumes are viewable
    expect($this->volumes->getViewableVolumes()->pluck('id'))->toContain($volume->id);
    expect($this->volumes->getViewableVolumeIds())->toContain($volume->id);
    expect($this->volumes->getTotalViewableVolumes())->toBe(1);
});

it('can get a volume by id', function (): void {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getVolumeById($volume->id))->toBeInstanceOf(VolumeData::class);
    expect($this->volumes->getVolumeById(999))->toBeNull();
});

it('can get a volume by uid', function (): void {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getVolumeByUid($volume->uid))->toBeInstanceOf(VolumeData::class);
    expect($this->volumes->getVolumeByUid(Str::uuid()->toString()))->toBeNull();
});

it('can get a volume by handle', function (): void {
    $volume = Volume::factory()->create(['disk' => 'test-disk']);
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getVolumeByHandle($volume->handle))->toBeInstanceOf(VolumeData::class);
    expect($this->volumes->getVolumeByHandle('some-other-handle'))->toBeNull();
});

it('can save a new volume', function (): void {
    Event::fake([
        VolumeSaving::class,
        VolumeSaved::class,
    ]);

    Event::listen(VolumeSaving::class, fn () => null);
    Event::listen(VolumeSaved::class, fn () => null);

    expect(Volume::count())->toBe(0);
    expect(Folders::getRootFolderByVolumeId(1))->toBeNull();

    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Test Volume',
        'handle' => 'testVolume',
        'disk' => 'test-disk',
    ]));

    expect(Volume::count())->toBe(1);
    expect(Folders::getRootFolderByVolumeId(Volume::firstOrFail()->id))->not->toBeNull();

    tap(Volume::firstOrFail(), function ($volume): void {
        expect($volume->name)->toBe('Test Volume');
        expect($volume->handle)->toBe('testVolume');
    });

    Event::assertDispatchedOnce(VolumeSaving::class);
    Event::assertDispatchedOnce(VolumeSaved::class);
});

it('clears an existing volume’s transform index when its asset transformer changes', function (): void {
    foreach (['images', 'other'] as $handle) {
        expect($this->volumes->saveVolume(new VolumeData([
            'name' => $handle,
            'handle' => $handle,
            'disk' => 'test-disk',
            'subpath' => $handle,
        ])))->toBeTrue();
    }
    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);
    $volume = $this->volumes->getVolumeByHandle('images');
    $other = $this->volumes->getVolumeByHandle('other');
    $indexRow = fn (int $volumeId): int => DB::table(Table::IMAGETRANSFORMINDEX)->insertGetId([
        'assetId' => Asset::factory()->createElement(['volumeId' => $volumeId])->id,
        'transformString' => '_100x_auto',
        'fileExists' => true,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'uid' => (string) Str::uuid(),
    ]);
    $changed = $indexRow($volume->id);
    $untouched = $indexRow($other->id);
    $data = $volume;

    $data->name = 'Renamed';
    expect($this->volumes->saveVolume($data))->toBeTrue();
    $afterRename = DB::table(Table::IMAGETRANSFORMINDEX)->whereIn('id', [$changed, $untouched])->pluck('id')->all();

    $data->assetTransformer = 'craft';
    expect($this->volumes->saveVolume($data))->toBeTrue();

    expect($afterRename)->toEqualCanonicalizing([$changed, $untouched])
        ->and(DB::table(Table::IMAGETRANSFORMINDEX)->whereIn('id', [$changed, $untouched])->pluck('id')->all())->toBe([$untouched]);
});

it('dispatches FolderCreated for a new volume’s root folder with a resolvable volume', function (): void {
    $this->volumes->getAllVolumes();
    $handles = [];
    Event::listen(function (FolderCreated $event) use (&$handles): void {
        $handles[] = $event->folder->getVolume()->handle;
    });

    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Test Volume',
        'handle' => 'testVolume',
        'disk' => 'test-disk',
    ]));

    expect($handles)->toBe(['testVolume']);
});

it('can save an existing volume', function (): void {
    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Original Name',
        'handle' => 'originalHandle',
        'disk' => 'test-disk',
    ]));

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    $volume = $this->volumes->getVolumeByHandle('originalHandle');
    $root = Folders::getRootFolderByVolumeId($volume->id);
    Folders::getFolderById($root->id);
    Folders::getFolderByUid($root->uid);
    $volume->name = 'Updated Name';

    $this->volumes->saveVolume($volume);

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getVolumeByHandle('originalHandle')->name)->toBe('Updated Name');
    expect(Folders::getRootFolderByVolumeId($volume->id)->name)->toBe('Updated Name')
        ->and(Folders::getFolderById($root->id)->name)->toBe('Updated Name')
        ->and(Folders::getFolderByUid($root->uid)->name)->toBe('Updated Name');
});

it('returns false when validation fails on save', function (): void {
    $result = $this->volumes->saveVolume(new VolumeData([
        'name' => '',
        'handle' => '',
    ]));

    expect($result)->toBeFalse();
    expect(Volume::count())->toBe(0);
});

it('can delete a volume by id', function (): void {
    Event::fake([
        VolumeDeleting::class,
        VolumeDeletionApplied::class,
        VolumeDeleted::class,
    ]);

    Event::listen(VolumeDeleting::class, fn () => null);
    Event::listen(VolumeDeletionApplied::class, fn () => null);
    Event::listen(VolumeDeleted::class, fn () => null);

    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Delete Me',
        'handle' => 'deleteMe',
        'disk' => 'test-disk',
    ]));

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect(Volume::count())->toBe(1);

    $volume = $this->volumes->getVolumeByHandle('deleteMe');
    Folders::getRootFolderByVolumeId($volume->id);
    ProjectConfig::rebuild();

    expect($this->volumes->deleteVolumeById($volume->id))->toBeTrue();
    expect(Folders::getRootFolderByVolumeId($volume->id))->toBeNull();

    expect(Volume::count())->toBe(0);
    expect(Volume::withTrashed()->count())->toBe(1);

    Event::assertDispatchedOnce(VolumeDeleting::class);
    Event::assertDispatchedOnce(VolumeDeletionApplied::class);
    Event::assertDispatchedOnce(VolumeDeleted::class);
});

it('can delete a volume', function (): void {
    Event::fake([
        VolumeDeleting::class,
        VolumeDeletionApplied::class,
        VolumeDeleted::class,
    ]);

    Event::listen(VolumeDeleting::class, fn () => null);
    Event::listen(VolumeDeletionApplied::class, fn () => null);
    Event::listen(VolumeDeleted::class, fn () => null);

    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Delete Me Too',
        'handle' => 'deleteMeToo',
        'disk' => 'test-disk',
    ]));

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect(Volume::count())->toBe(1);

    $volume = $this->volumes->getVolumeByHandle('deleteMeToo');
    ProjectConfig::rebuild();

    expect($this->volumes->deleteVolume($volume))->toBeTrue();

    expect(Volume::count())->toBe(0);
    expect(Volume::withTrashed()->count())->toBe(1);

    Event::assertDispatchedOnce(VolumeDeleting::class);
    Event::assertDispatchedOnce(VolumeDeletionApplied::class);
    Event::assertDispatchedOnce(VolumeDeleted::class);
});

it('returns false when deleting a non-existent volume by id', function (): void {
    expect($this->volumes->deleteVolumeById(999))->toBeFalse();
});

it('can reorder volumes', function (): void {
    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Volume A',
        'handle' => 'volumeA',
        'disk' => 'test-disk',
        'subpath' => 'a',
    ]));

    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Volume B',
        'handle' => 'volumeB',
        'disk' => 'test-disk',
        'subpath' => 'b',
    ]));

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    $volumeA = $this->volumes->getVolumeByHandle('volumeA');
    $volumeB = $this->volumes->getVolumeByHandle('volumeB');

    expect($volumeA->sortOrder)->toBeLessThan($volumeB->sortOrder);

    ProjectConfig::rebuild();

    $this->volumes->reorderVolumes([$volumeB->id, $volumeA->id]);

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    expect($this->volumes->getVolumeByHandle('volumeB')->sortOrder)
        ->toBeLessThan($this->volumes->getVolumeByHandle('volumeA')->sortOrder);
});

it('returns the temporary volume', function (): void {
    $volume = $this->volumes->getTemporaryVolume();

    expect($volume)->toBeInstanceOf(VolumeData::class);
    expect($volume->name)->toBe('Temporary Uploads');
});

it('returns null for user photo volume when not configured', function (): void {
    expect($this->volumes->getUserPhotoVolume())->toBeNull();
});

it('stores volume in project config on save', function (): void {
    $this->volumes->saveVolume(new VolumeData([
        'name' => 'Config Volume',
        'handle' => 'configVolume',
        'disk' => 'test-disk',
    ]));

    app()->forgetInstance(Volumes::class);
    $this->volumes = app(Volumes::class);

    $volume = $this->volumes->getVolumeByHandle('configVolume');
    $configPath = CraftCms\Cms\ProjectConfig\ProjectConfig::PATH_VOLUMES.'.'.$volume->uid;

    $projectConfigData = ProjectConfig::get($configPath);

    expect($projectConfigData)->not()->toBeNull();
    expect($projectConfigData['name'])->toBe('Config Volume');
    expect($projectConfigData['handle'])->toBe('configVolume');
});

it('applies volume project config that still uses the fs key', function (): void {
    $uid = Str::uuid()->toString();

    ProjectConfig::set(CraftCms\Cms\ProjectConfig\ProjectConfig::PATH_VOLUMES.".$uid", [
        'name' => 'Legacy Volume',
        'handle' => 'legacyVolume',
        'fs' => 'test-disk',
        'sortOrder' => 1,
    ]);

    expect(Volume::query()->where('uid', $uid)->value('disk'))->toBe('test-disk')
        ->and(collect(Deprecator::getRequestLogs())->pluck('key'))->toContain("volumes.$uid.fs");
});
