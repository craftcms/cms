<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Assets;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementDeleting;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Http\Controllers\Assets\ActionController;
use CraftCms\Cms\Http\Controllers\Assets\ResolveUploadConflictController;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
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

it('requires authentication', function () {
    auth()->logout();

    postJson(action(ResolveUploadConflictController::class))->assertUnauthorized();
});

it('requires an existing source asset and a replacement target', function (array $parameters) {
    postJson(action(ResolveUploadConflictController::class), $parameters)->assertUnprocessable();

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original');
})->with([
    'missing source' => [['targetFilename' => 'document.txt']],
    'missing target' => [['sourceAssetId' => '1']],
]);

it('resolves a conflict using an already uploaded asset', function (string $target) {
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
        $parameters['targetFilename'] = $target === 'different case' ? 'Document.txt' : 'document.txt';
    }

    postJson(action(ResolveUploadConflictController::class), $parameters)
        ->assertOk()->assertJsonPath('assetId', $expectedId)->assertJsonPath('filename', 'document.txt');

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('replacement')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(1);
    Storage::disk('upload-conflicts')->assertMissing('document_1.txt');
})->with(['asset ID', 'asset filename', 'different case', 'unindexed file']);

it('keeps the indexed asset when replacing a Unicode filename', function (bool $archived, string $filename) {
    $target = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'Änderung.txt',
        'kind' => 'text',
    ]);
    DB::table(Table::ELEMENTS)->where('id', $target->id)->update(['archived' => $archived]);
    expect(Asset::find()->archived($archived)->id($target->id)->exists())->toBeTrue();
    $disk = Storage::disk('upload-conflicts');
    $disk->put('Änderung.txt', 'original');

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => $filename,
    ])->assertOk()->assertJsonPath('assetId', $target->id);

    expect($disk->get('Änderung.txt'))->toBe('replacement')
        ->and(Asset::findOne($this->source->id))->toBeNull()
        ->and(Asset::find()->archived($archived)->id($target->id)->one()?->getPath())->toBe('Änderung.txt');
})->with([
    'active' => [false, 'Änderung.txt'],
    'archived' => [true, 'Änderung.txt'],
    'different Unicode case' => [false, 'änderung.txt'],
]);

it('refuses to relocate a reserved source through either endpoint', function (bool $resolve) {
    $lock = app(Assets::class)->replacementLock($this->source->getFolder(), 'document_1.txt');
    $move = fn () => $resolve
        ? postJson(action(ResolveUploadConflictController::class), [
            'sourceAssetId' => $this->source->id,
            'targetFilename' => 'document.txt',
        ])
        : postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $this->source->id,
            'filename' => 'document.txt',
            'force' => true,
        ]);

    expect($lock->get())->toBeTrue();
    try {
        $move()->assertConflict();
    } finally {
        $lock->release();
    }

    $disk = Storage::disk('upload-conflicts');
    expect($disk->get('document_1.txt'))->toBe('replacement')
        ->and($disk->get('document.txt'))->toBe('original')
        ->and(Asset::findOne($this->source->id)?->getPath())->toBe('document_1.txt');
    $move()->assertOk();
    expect($disk->get('document.txt'))->toBe('replacement');
})->with(['resolve' => true, 'move' => false]);

it('protects a replacement until the enclosing transaction rolls back', function () {
    $other = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'other.txt',
        'kind' => 'text',
    ]);
    $disk = Storage::disk('upload-conflicts');
    $disk->put('other.txt', 'other');
    $move = fn () => postJson(action([ActionController::class, 'moveAsset']), [
        'assetId' => $other->id,
        'filename' => 'document',
        'force' => true,
    ]);

    DB::beginTransaction();
    try {
        postJson(action(ResolveUploadConflictController::class), [
            'sourceAssetId' => $this->source->id,
            'targetFilename' => 'document.txt',
        ])->assertOk();
        expect($disk->get('document.txt'))->toBe('replacement');
        $competing = $move();
    } finally {
        DB::rollBack();
    }

    expect($disk->get('document_1.txt'))->toBe('replacement')
        ->and($disk->get('document.txt'))->toBe('original')
        ->and($disk->get('other.txt'))->toBe('other')
        ->and(Asset::findOne($this->source->id)->getPath())->toBe('document_1.txt')
        ->and(Asset::findOne($other->id)->getPath())->toBe('other.txt');
    $competing->assertConflict();
    $move()->assertOk();
});

it('rejects a competing move until an upload rolls back', function (bool $existing) {
    $cache = Storage::fake('replacement-cache');
    config()->set('cache.stores.replacements', ['driver' => 'file', 'path' => $cache->path('')]);
    Cache::setDefaultDriver('replacements');

    $other = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'other.txt',
        'kind' => 'text',
    ]);
    $disk = Storage::disk('upload-conflicts');
    $disk->put('other.txt', 'other');
    if (! $existing) {
        $disk->delete('document.txt');
    }
    $move = fn () => postJson(action([ActionController::class, 'moveAsset']), [
        'assetId' => $other->id,
        'filename' => 'document',
        'force' => $existing,
    ]);
    $competing = null;
    Event::listen($existing ? ElementPersisted::class : ElementSaving::class, function (ElementPersisted|ElementSaving $event) use ($move, $disk, $existing, &$competing) {
        if ($event->element->id === $this->source->id) {
            expect($disk->get('document.txt'))->toBe($existing ? 'replacement' : null);
            // The competing request must see the lock through a separate cache client.
            Cache::forgetDriver('replacements');
            $competing = $move();
            throw new RuntimeException('Abort upload');
        }
    });

    postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => 'document.txt',
    ])->assertServerError();

    $competing->assertConflict();
    expect($disk->get('document.txt'))->toBe($existing ? 'original' : null)
        ->and($disk->get('document_1.txt'))->toBe('replacement')
        ->and($disk->get('other.txt'))->toBe('other');
    $move()->assertOk();
    expect($disk->get('document.txt'))->toBe('other')
        ->and(Asset::findOne($other->id)?->getPath())->toBe('document.txt');
})->with(['forced overwrite' => true, 'vacant destination' => false]);

it('preserves both files when the target filename cleans to the source name', function () {
    $source = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'In-Progress.png',
    ]);
    $disk = Storage::disk('upload-conflicts');
    $disk->put('In-Progress.png', 'indexed');
    $disk->put('In Progress.png', 'unindexed');

    $response = postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $source->id,
        'targetFilename' => 'In Progress.png',
    ]);

    expect($disk->get('In Progress.png'))->toBe('unindexed')
        ->and($disk->get('In-Progress.png'))->toBe('indexed')
        ->and(Asset::findOne($source->id)?->getPath())->toBe('In-Progress.png');
    $response->assertBadRequest();
});

it('restores indexed replacements when the save or source deletion fails', function (string $failure) {
    $target = AssetModel::factory()->createElement([
        'volumeId' => $this->source->volumeId,
        'folderId' => $this->folder->id,
        'filename' => 'document.txt',
        'kind' => 'text',
        'size' => 8,
    ]);
    $disk = Storage::disk('upload-conflicts');
    if ($failure === 'save') {
        Event::listen(ElementPersisted::class, function (ElementPersisted $event) use ($target, $disk) {
            if ($event->element->id === $target->id) {
                expect($disk->get('document.txt'))->toBe('replacement');
                throw new RuntimeException('Abort replacement');
            }
        });
    } elseif ($failure === 'delete') {
        Event::listen(ElementDeleting::class, function (ElementDeleting $event) {
            $event->isValid = false;
        });
    }

    $replace = fn () => postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'assetId' => $target->id,
    ]);
    if ($failure === 'rollback') {
        DB::beginTransaction();
        try {
            $replace()->assertOk();
            expect($disk->get('document.txt'))->toBe('replacement')
                ->and(Asset::findOne($this->source->id))->toBeNull();
            postJson(action([ActionController::class, 'moveAsset']), [
                'assetId' => $target->id,
                'filename' => 'document_1.txt',
                'force' => true,
            ])->assertConflict();
        } finally {
            DB::rollBack();
        }
    } elseif ($failure === 'save') {
        $replace()->assertServerError();
    } else {
        $replace()->assertBadRequest();
    }

    expect($disk->get('document.txt'))->toBe('original')
        ->and($disk->get('document_1.txt'))->toBe('replacement')
        ->and(Asset::findOne($target->id)?->size)->toBe(8)
        ->and(Asset::findOne($this->source->id)?->getPath())->toBe('document_1.txt');
})->with(['save', 'delete', 'rollback']);

it('keeps both files when a replacement is canceled', function (bool $indexed) {
    if ($indexed) {
        $target = AssetModel::factory()->createElement([
            'volumeId' => $this->source->volumeId,
            'folderId' => $this->folder->id,
            'filename' => 'document.txt',
            'kind' => 'text',
        ]);
    }
    Event::listen(ElementSaving::class, function (ElementSaving $event) {
        $event->isValid = false;
    });

    $response = postJson(action(ResolveUploadConflictController::class), [
        'sourceAssetId' => $this->source->id,
        'targetFilename' => 'document.txt',
    ]);

    expect(Storage::disk('upload-conflicts')->get('document.txt'))->toBe('original')
        ->and(Storage::disk('upload-conflicts')->get('document_1.txt'))->toBe('replacement')
        ->and(Asset::findOne($this->source->id)?->getPath())->toBe('document_1.txt');
    if ($indexed) {
        expect(Asset::findOne($target->id)?->getPath())->toBe('document.txt');
    }
    $response->assertBadRequest();
})->with(['indexed' => true, 'unindexed' => false]);

it('checks replacement permissions for both assets', function (string $deniedAsset) {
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
