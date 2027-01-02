<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\AssetReplaced;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Http\Controllers\Assets\ResolveUploadConflictController;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Validation\Events\ValidationRulesResolving;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    actingAs(User::findOne());
    config()->set('filesystems.disks.upload-conflicts', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/upload-conflicts'),
    ]);
    Storage::fake('upload-conflicts');
    $volume = Volume::factory()->create(['disk' => 'upload-conflicts']);
    $this->folder = VolumeFolder::factory()->create(['volumeId' => $volume->id, 'path' => '']);
    $this->source = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $this->folder->id,
        'filename' => 'document_1.txt',
        'kind' => 'text',
        'size' => 11,
    ]);
    Storage::disk('upload-conflicts')->put('document_1.txt', 'replacement');
    Storage::disk('upload-conflicts')->put('document.txt', 'original');
});

it('requires authentication', function (): void {
    auth()->logout();

    postJson(action(ResolveUploadConflictController::class))->assertUnauthorized();
});

it('requires an existing source asset and a replacement target', function (array $parameters): void {
    postJson(action(ResolveUploadConflictController::class), $parameters)->assertUnprocessable();

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original');
})->with([
    'missing source' => [['targetFilename' => 'document.txt']],
    'missing target' => [['sourceAssetId' => '1']],
]);

it('resolves a conflict using an already uploaded asset', function (string $target): void {
    $parameters = ['sourceAssetId' => (string) $this->source->id];
    $expectedId = $this->source->id;

    if ($target !== 'unindexed file') {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->source->volumeId,
            'folderId' => $this->folder->id,
            'filename' => 'document.txt',
            'kind' => 'text',
        ]);
        $expectedId = $asset->id;
    }

    if ($target === 'asset ID') {
        $parameters['assetId'] = (string) $expectedId;
    } else {
        $parameters['targetFilename'] = 'document.txt';
    }

    postJson(action(ResolveUploadConflictController::class), $parameters)
        ->assertOk()->assertJsonPath('assetId', $expectedId)->assertJsonPath('filename', 'document.txt');

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('replacement')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(1);
    Storage::disk('upload-conflicts')->assertMissing('document_1.txt');
})->with(['asset ID', 'asset filename', 'unindexed file']);

it('keeps the source asset when the replacement fails', function (Closure $reject, array $error): void {
    $target = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'document.txt',
        'kind' => 'text',
        'size' => 8,
    ]);
    Event::listen($reject);
    $replaced = false;
    Event::listen(function (AssetReplaced $event) use (&$replaced): void {
        $replaced = true;
    });

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'assetId' => $target->id,
    ])->assertBadRequest()->assertJsonPath('errors', $error);

    expect($replaced)->toBeFalse()
        ->and(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original')
        ->and(Storage::disk('upload-conflicts')->get('document_1.txt'))->toBe('replacement')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(2);
})->with([
    'validation error' => [function (ValidationRulesResolving $event): void {
        if ($event->subject instanceof Asset) {
            $event->addRule('tempFilePath', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value && file_get_contents($value) === 'replacement') {
                    $fail('Rejected.');
                }
            });
        }
    }, ['tempFilePath' => ['Rejected.']]],
    'cancelled save' => [function (ElementSaving $event): void {
        if ($event->element instanceof Asset && $event->element->tempFilePath) {
            $event->isValid = false;
        }
    }, ['filename' => ['Couldn’t save asset.']]],
]);

it('keeps an unindexed target file when renaming the source asset fails', function (): void {
    Event::listen(function (ElementSaving $event): void {
        $event->isValid = false;
    });

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => 'document.txt',
    ])->assertBadRequest();

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original')
        ->and(Storage::disk('upload-conflicts')->get('document_1.txt'))->toBe('replacement')
        ->and(Storage::disk('upload-conflicts')->files())->toEqualCanonicalizing(['document.txt', 'document_1.txt'])
        ->and(Asset::findOne($this->source->id)->getFilename())->toBe('document_1.txt');
});

it('keeps an unindexed file whose name differs from the cleaned target filename', function (string $sourceFilename, int $status): void {
    Storage::disk('upload-conflicts')->move('document_1.txt', $sourceFilename);
    AssetModel::whereKey($this->source->id)->update(['filename' => $sourceFilename]);
    Storage::disk('upload-conflicts')->put('In Progress.txt', 'unindexed');

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => 'In Progress.txt',
    ])->assertStatus($status);

    expect(Asset::findOne($this->source->id)->getFilename())->toBe('In-Progress.txt')
        ->and(Storage::disk('upload-conflicts')->get('In-Progress.txt'))->toBe('replacement')
        ->and(Storage::disk('upload-conflicts')->get('In Progress.txt'))->toBe('unindexed');
})->with([
    'source has the cleaned name' => ['In-Progress.txt', 422],
    'source has another name' => ['document_1.txt', 200],
]);

it('rejects a folder as the target', function (): void {
    Storage::disk('upload-conflicts')->delete('document.txt');
    Storage::disk('upload-conflicts')->put('document.txt/child.txt', 'child');

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => 'document.txt',
    ])->assertUnprocessable();

    expect(Storage::disk('upload-conflicts')->get('document.txt/child.txt'))->toBe('child')
        ->and(Asset::findOne($this->source->id)->getFilename())->toBe('document_1.txt');
});

it('checks replacement permissions for both assets', function (string $deniedAsset): void {
    $target = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'document.txt',
        'kind' => 'text',
    ]);
    $deniedId = $deniedAsset === 'source' ? $this->source->id : $target->id;
    Gate::partialMock()->shouldReceive('authorize')->andReturnUsing(function (string $ability, mixed $asset = null) use ($deniedId): Response {
        if ($ability === 'replaceFile' && $asset->id === $deniedId) {
            throw new AuthorizationException;
        }

        return Response::allow();
    });

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'assetId' => $target->id,
    ])->assertForbidden();

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original')
        ->and(Storage::disk('upload-conflicts')->get('document_1.txt'))->toBe('replacement')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(2);
})->with(['source', 'target']);
