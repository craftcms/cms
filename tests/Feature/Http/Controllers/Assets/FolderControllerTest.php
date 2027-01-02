<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Events\FolderCreating;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Http\Controllers\Assets\FolderController;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());

    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/folder-controller-test/test-disk'),
    ]);

    $this->volume = Volume::factory()->create(['disk' => 'test-disk']);
    $this->folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id]);
});

it('requires authentication', function (): void {
    auth()->logout();

    postJson(action([FolderController::class, 'create']), [
        'parentId' => $this->folder->id,
        'folderName' => 'New Folder',
    ])->assertUnauthorized();
});

it('can create a folder', function (): void {
    postJson(action([FolderController::class, 'create']), [
        'parentId' => $this->folder->id,
        'folderName' => 'New Folder',
    ])
        ->assertOk()
        ->assertJsonPath('folderName', 'New-Folder');
});

it('validates create folder input', function (): void {
    postJson(action([FolderController::class, 'create']))
        ->assertJsonValidationErrors(['parentId', 'folderName']);
});

it('returns bad request when creating under a missing parent folder', function (): void {
    postJson(action([FolderController::class, 'create']), [
        'parentId' => 999999,
        'folderName' => 'New Folder',
    ])->assertBadRequest();
});

it('can delete a folder', function (): void {
    $subfolder = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => $this->folder->path.'subfolder/',
    ]);

    postJson(action([FolderController::class, 'delete']), [
        'folderId' => $subfolder->id,
    ])->assertOk();
});

it('validates delete folder input', function (): void {
    postJson(action([FolderController::class, 'delete']))
        ->assertJsonValidationErrors(['folderId']);
});

it('returns bad request when deleting a missing folder', function (): void {
    postJson(action([FolderController::class, 'delete']), [
        'folderId' => 999999,
    ])->assertBadRequest();
});

it('validates rename folder input', function (): void {
    postJson(action([FolderController::class, 'rename']))
        ->assertJsonValidationErrors(['folderId', 'newName']);
});

it('returns bad request when renaming a missing folder', function (): void {
    postJson(action([FolderController::class, 'rename']), [
        'folderId' => 999999,
        'newName' => 'Renamed Folder',
    ])->assertBadRequest();
});

it('can rename a folder', function (): void {
    // Create the actual directory on disk so the rename operation succeeds
    $diskRoot = storage_path('framework/testing/folder-controller-test/test-disk');
    $subfolderPath = $diskRoot.'/subfolder';
    if (! is_dir($subfolderPath)) {
        mkdir($subfolderPath, 0755, true);
    }

    $subfolder = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => 'subfolder/',
        'name' => 'subfolder',
    ]);

    postJson(action([FolderController::class, 'rename']), [
        'folderId' => $subfolder->id,
        'newName' => 'Renamed Folder',
    ])
        ->assertOk()
        ->assertJsonPath('newName', 'Renamed-Folder')
        ->assertJsonPath('folderUrl', fn (string $url): bool => str_ends_with($url, '/Renamed-Folder'));
});

it('returns a failure response when a folder can’t be renamed', function (string $folder, string $newName, string $error): void {
    $folders = [
        'root' => $this->folder,
        'subfolder' => VolumeFolderModel::factory()->create([
            'volumeId' => $this->volume->id,
            'parentId' => $this->folder->id,
            'path' => 'subfolder/',
            'name' => 'subfolder',
        ]),
    ];

    VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => 'sibling/',
        'name' => 'sibling',
    ]);

    postJson(action([FolderController::class, 'rename']), [
        'folderId' => $folders[$folder]->id,
        'newName' => $newName,
    ])
        ->assertBadRequest()
        ->assertJsonPath('message', $error);

    expect(VolumeFolderModel::find($folders[$folder]->id)->name)->toBe($folders[$folder]->name);
})->with([
    'sibling name' => ['subfolder', 'sibling', 'A folder with the name “sibling” already exists in the folder.'],
    'volume root' => ['root', 'Renamed Root', 'It’s not possible to rename the top folder of a Volume.'],
]);

it('validates move folder input', function (): void {
    postJson(action([FolderController::class, 'move']))
        ->assertJsonValidationErrors(['folderId', 'parentId']);
});

it('returns bad request when moving a missing folder', function (bool $missingSource): void {
    $payload = $missingSource
        ? ['folderId' => 999999, 'parentId' => $this->folder->id]
        : ['folderId' => $this->folder->id, 'parentId' => 999999];

    postJson(action([FolderController::class, 'move']), $payload)->assertBadRequest();
})->with([
    'missing source' => true,
    'missing destination' => false,
]);

it('rejects moving a folder to an invalid relative location without deleting it', function (string $destination, array $resolution): void {
    $source = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => 'source/',
        'name' => 'source',
    ]);
    $child = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $source->id,
        'path' => 'source/child/',
        'name' => 'child',
    ]);
    $destinationId = match ($destination) {
        'current parent' => $this->folder->id,
        'itself' => $source->id,
        'descendant' => $child->id,
    };

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $destinationId,
        ...$resolution,
    ])->assertBadRequest();

    expect(VolumeFolderModel::query()->find($source->id))->not->toBeNull()
        ->and(VolumeFolderModel::query()->find($child->id))->not->toBeNull();
})->with([
    'current parent with replacement' => ['current parent', ['force' => true]],
    'current parent with merge' => ['current parent', ['merge' => true]],
    'itself' => ['itself', []],
    'descendant' => ['descendant', []],
]);

it('rejects replacing an ancestor folder without deleting its contents', function (): void {
    $ancestor = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => 'photos/',
        'name' => 'photos',
    ]);
    $parent = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $ancestor->id,
        'path' => 'photos/archive/',
        'name' => 'archive',
    ]);
    $source = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $parent->id,
        'path' => 'photos/archive/photos/',
        'name' => 'photos',
    ]);
    $sourcePath = 'photos/archive/photos/source.txt';
    Storage::disk('test-disk')->put($sourcePath, 'source contents');

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $this->folder->id,
        'force' => true,
    ])->assertBadRequest();

    expect(VolumeFolderModel::query()->find($ancestor->id))->not->toBeNull()
        ->and(VolumeFolderModel::query()->find($source->id))->not->toBeNull()
        ->and(Storage::disk('test-disk')->get($sourcePath))->toBe('source contents');
});

it('moves only the nested assets of a folder containing an underscore', function (): void {
    Storage::fake('test-disk');
    $volume = app(Volumes::class)->getVolumeById($this->volume->id);
    $source = Folders::ensureFolderByFullPathAndVolume('a_b', $volume);
    $destination = Folders::ensureFolderByFullPathAndVolume('archive', $volume);
    $assets = [];
    foreach (['a_b', 'axb'] as $name) {
        $child = Folders::ensureFolderByFullPathAndVolume("$name/sub", $volume);
        $assets[$name] = Asset::factory()->create(['volumeId' => $volume->id, 'folderId' => $child->id]);
    }

    $response = postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $destination->id,
    ])->assertOk()->assertJsonCount(1, 'transferList')->assertJsonPath('transferList.0.assetId', $assets['a_b']->id);

    expect(Folders::getFolderById($response->json('transferList.0.folderId'))->path)->toBe('archive/a_b/sub/');
});

it('merges into existing children whose stored paths differ in case', function (): void {
    Storage::fake('test-disk');
    $folder = fn (int $parentId, string $path) => VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $parentId,
        'name' => basename($path),
        'path' => $path,
    ]);
    $source = $folder($this->folder->id, 'photos/');
    $trip = $folder($source->id, 'photos/trip/');
    $folder($trip->id, 'photos/trip/day/');
    $destination = $folder($this->folder->id, 'archive/');
    $target = $folder($destination->id, 'archive/photos/');
    $existing = $folder($target->id, 'archive/Photos/trip/');

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $destination->id,
        'merge' => true,
    ])->assertOk()->assertJsonPath('newFolderId', $target->id);

    expect(VolumeFolderModel::where('parentId', $existing->id)->sole()->path)->toBe('archive/Photos/trip/day/');
});

it('can move a folder whose parent has a null path', function (): void {
    $sourceName = fake()->uuid();
    $destinationName = fake()->uuid();

    $source = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => "$sourceName/",
        'name' => $sourceName,
    ]);

    $destination = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => "$destinationName/",
        'name' => $destinationName,
    ]);

    expect($this->folder->path)->toBeNull();

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $destination->id,
    ])
        ->assertOk()
        ->assertJsonPath('newFolderUrl', fn (string $url): bool => str_ends_with($url, "/$destinationName/$sourceName"));

    expect(VolumeFolderModel::query()
        ->where('parentId', $destination->id)
        ->where('path', "$destinationName/$sourceName/")
        ->exists())->toBeTrue();
});

it('moves folders even when FolderCreating listeners block new folders', function (): void {
    $sourceName = fake()->uuid();
    $destinationName = fake()->uuid();
    $source = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => "$sourceName/",
        'name' => $sourceName,
    ]);
    VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $source->id,
        'path' => "$sourceName/child/",
        'name' => 'child',
    ]);
    $destination = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => "$destinationName/",
        'name' => $destinationName,
    ]);
    Event::listen(FolderCreating::class, fn (FolderCreating $event) => $event->isValid = false);

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $source->id,
        'parentId' => $destination->id,
    ])->assertOk();

    expect(VolumeFolderModel::query()
        ->where('path', "$destinationName/$sourceName/child/")
        ->exists())->toBeTrue();
});

it('handles folder move conflicts', function (): void {
    $subfolder = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => $this->folder->path.'same-name/',
        'name' => 'same-name',
    ]);

    $destination = VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $this->folder->id,
        'path' => $this->folder->path.'destination/',
        'name' => 'destination',
    ]);

    // Create a conflicting folder at the destination
    VolumeFolderModel::factory()->create([
        'volumeId' => $this->volume->id,
        'parentId' => $destination->id,
        'path' => $destination->path.'same-name/',
        'name' => 'same-name',
    ]);

    postJson(action([FolderController::class, 'move']), [
        'folderId' => $subfolder->id,
        'parentId' => $destination->id,
    ])
        ->assertOk()
        ->assertJsonStructure(['conflict']);
});
