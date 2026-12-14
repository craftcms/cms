<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3Client;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Events\ElementPersisted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Filesystem\Exceptions\FilesystemException;
use CraftCms\Cms\Http\Controllers\Assets\ActionController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\UserPermissions;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToMoveFile;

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
    });

    it('keeps the moved asset and file when retrying a forced move', function () {
        $disk = Storage::fake('test-disk');
        $folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'In-Progress.png',
        ]);
        $disk->put('In-Progress.png', 'source');
        $params = ['assetId' => $asset->id, 'folderId' => $folder->id, 'force' => true];

        for ($i = 0; $i < 2; $i++) {
            postJson(action([ActionController::class, 'moveAsset']), $params)->assertOk()->assertJsonMissingPath('conflict');
            expect([$disk->get('Banners/In-Progress.png'), Asset::findOne($asset->id)?->folderId])->toBe(['source', $folder->id]);
        }
    });

    it('treats a rename to the current basename as a no-op', function () {
        $disk = Storage::fake('test-disk');
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'In-Progress.png',
        ]);
        $disk->put('In-Progress.png', 'source');

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $asset->id,
            'filename' => 'In-Progress',
        ])->assertOk()->assertJsonMissingPath('conflict');

        expect($disk->get('In-Progress.png'))->toBe('source')
            ->and(Asset::findOne($asset->id)?->getPath())->toBe('In-Progress.png');
    });

    it('only replaces the cleaned destination of a forced move', function (string $destination) {
        $disk = Storage::fake('test-disk');
        $trash = Storage::fake('move-trash');
        Cms::config()->assets->trashDisk('move-trash');
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'folderId' => $this->folder->id]);
        $source = $factory->createElement(['folderId' => $banners->id, 'filename' => 'photo.png']);
        $other = $factory->createElement(['filename' => 'photo.png']);
        $target = $destination === 'indexed' ? $factory->createElement(['filename' => 'My-Photo.png']) : null;
        $disk->put('Banners/photo.png', 'source');
        $disk->put('photo.png', 'unrelated');
        if ($destination !== 'vacant') {
            $disk->put('My-Photo.png', 'original');
        }

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'filename' => 'My Photo.png',
            'force' => true,
        ])->assertOk()->assertJsonMissingPath('conflict');

        $disk->assertMissing('Banners/photo.png');
        expect($disk->get('photo.png'))->toBe('unrelated')
            ->and(Asset::findOne($other->id)?->getPath())->toBe('photo.png')
            ->and($disk->get('My-Photo.png'))->toBe('source')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('My-Photo.png');
        if ($target) {
            expect(Asset::findOne($target->id))->toBeNull()
                ->and($trash->get("$target->id.png"))->toBe('original');
        }
    })->with(['indexed', 'unindexed', 'vacant']);

    it('restores both originals when the moved asset is deleted before rollback', function () {
        $disk = Storage::fake('test-disk');
        Cms::config()->assets->trashDisk(null);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'folderId' => $this->folder->id, 'kind' => 'text']);
        $source = $factory->createElement(['filename' => 'a.txt']);
        $target = $factory->createElement(['filename' => 'b.txt']);
        $disk->put('a.txt', 'source');
        $disk->put('b.txt', 'target');

        DB::beginTransaction();
        try {
            postJson(action([ActionController::class, 'moveAsset']), [
                'assetId' => $source->id,
                'filename' => 'b.txt',
                'force' => true,
            ])->assertOk();
            expect($disk->get('b.txt'))->toBe('source');
            postJson(action([ActionController::class, 'deleteAsset']), ['assetId' => $source->id])->assertOk();
            $disk->assertMissing(['a.txt', 'b.txt']);
        } finally {
            DB::rollBack();
        }

        expect($disk->get('a.txt'))->toBe('source')
            ->and($disk->get('b.txt'))->toBe('target')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('a.txt')
            ->and(Asset::findOne($target->id)?->getPath())->toBe('b.txt');
    });

    it('restores all files and records when chained forced moves roll back', function (?string $vacant) {
        $disk = Storage::fake('test-disk');
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'folderId' => $this->folder->id]);
        $assets = [];
        foreach (array_diff(['a.txt', 'b.txt', 'c.txt'], [$vacant]) as $name) {
            $assets[$name] = $factory->createElement(['filename' => $name, 'kind' => 'text']);
            $disk->put($name, "original $name");
        }

        DB::beginTransaction();
        try {
            foreach (['b.txt', 'c.txt'] as $name) {
                postJson(action([ActionController::class, 'moveAsset']), [
                    'assetId' => $assets['a.txt']->id,
                    'filename' => $name,
                    'force' => true,
                ])->assertOk();
                expect($disk->get($name))->toBe('original a.txt');
            }
            $disk->assertMissing(['a.txt', 'b.txt']);
        } finally {
            DB::rollBack();
        }

        foreach ($assets as $name => $asset) {
            expect($disk->get($name))->toBe("original $name")
                ->and(Asset::findOne($asset->id)?->getPath())->toBe($name);
        }
        if ($vacant !== null) {
            $disk->assertMissing($vacant);
        }
    })->with(['first vacant' => 'b.txt', 'second vacant' => 'c.txt', 'both indexed' => [null]]);

    it('overwrites the indexed path when the requested name differs only in case', function (string $stored, string $requested) {
        $disk = Storage::fake('test-disk');
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'filename' => $stored]);
        $source = $factory->createElement(['folderId' => $banners->id]);
        $target = $factory->createElement(['folderId' => $this->folder->id]);
        $disk->put("Banners/$stored", 'replacement');
        $disk->put($stored, 'original');

        $params = [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'filename' => $requested,
            'force' => true,
        ];
        postJson(action([ActionController::class, 'moveAsset']), $params)->assertOk()->assertJsonMissingPath('conflict');
        postJson(action([ActionController::class, 'moveAsset']), $params)->assertOk()->assertJsonMissingPath('conflict');

        expect($disk->get($stored))->toBe('replacement')
            ->and($disk->allFiles())->toBe([$stored])
            ->and(Asset::findOne($source->id)?->getPath())->toBe($stored)
            ->and(Asset::findOne($target->id))->toBeNull();
    })->with([['photo.png', 'Photo.png'], ['Änderung.png', 'änderung.png']]);

    it('merges an indexed extensionless destination even when its file is missing', function () {
        $disk = Storage::fake('test-disk');
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'filename' => 'LICENSE']);
        $source = $factory->createElement(['folderId' => $banners->id]);
        $target = $factory->createElement(['folderId' => $this->folder->id]);
        $disk->put('Banners/LICENSE', 'replacement');

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'force' => true,
        ])->assertOk()->assertJsonMissingPath('conflict');

        expect($disk->get('LICENSE'))->toBe('replacement')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('LICENSE')
            ->and(Asset::findOne($target->id))->toBeNull();
    });

    it('reverses a standalone rename to a vacant path when persistence fails', function (bool $delete) {
        $disk = Storage::fake('test-disk');
        $source = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'a.txt',
            'kind' => 'text',
        ]);
        $disk->put('a.txt', 'source');
        Event::listen(ElementPersisted::class, function (ElementPersisted $event) use ($disk, $delete) {
            expect($disk->get('b.txt'))->toBe('source');
            if ($delete) {
                expect(Elements::deleteElement($event->element, hardDelete: true))->toBeTrue();
                $disk->assertMissing('b.txt');
            }
            throw new RuntimeException('Abort rename');
        });

        $this->withoutExceptionHandling();
        expect(fn () => postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'filename' => 'b.txt',
            'force' => true,
        ]))->toThrow(RuntimeException::class, 'Abort rename');

        expect($disk->get('a.txt'))->toBe('source')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('a.txt');
        $disk->assertMissing('b.txt');
    })->with(['after hard deletion' => true, 'after rename' => false]);

    it('restores both paths when a listener aborts an overwrite', function (string $event, bool $withTrash, bool $crossVolume) {
        $disk = Storage::fake('test-disk', ['visibility' => 'private']);
        $sourceDisk = $disk;
        $sourceVolume = $this->volume;
        if ($crossVolume) {
            config()->set('filesystems.disks.move-source', ['driver' => 'local', 'root' => storage_path('framework/testing/move-source')]);
            $sourceDisk = Storage::fake('move-source', ['visibility' => 'private']);
            $sourceVolume = Volume::factory()->create(['disk' => 'move-source']);
        }
        if ($withTrash) {
            Storage::fake('move-trash');
            Cms::config()->assets->trashDisk('move-trash');
        }
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $sourceVolume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['filename' => 'photo.png']);
        $source = $factory->createElement(['volumeId' => $sourceVolume->id, 'folderId' => $banners->id]);
        $target = $factory->createElement(['volumeId' => $this->volume->id, 'folderId' => $this->folder->id]);
        $sourceDisk->put('Banners/photo.png', 'replacement', $withTrash ? 'public' : 'private');
        $disk->put('photo.png', 'original', $withTrash ? 'private' : 'public');
        // Windows local disks can report public visibility for both files.
        $sourceVisibility = $sourceDisk->getVisibility('Banners/photo.png');
        $targetVisibility = $disk->getVisibility('photo.png');

        Event::listen($event, function (ElementPersisted|ElementSaved $event) use ($source, $sourceDisk, $disk) {
            if ($event->element->id === $source->id) {
                $sourceDisk->assertMissing('Banners/photo.png');
                expect($disk->get('photo.png'))->toBe('replacement');
                throw new RuntimeException('Abort overwrite');
            }
        });

        $this->withoutExceptionHandling();
        expect(fn () => postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'force' => true,
        ]))->toThrow(RuntimeException::class, 'Abort overwrite');

        expect(Asset::findOne($source->id)?->getPath())->toBe('Banners/photo.png')
            ->and(Asset::findOne($source->id)?->volumeId)->toBe($sourceVolume->id)
            ->and(Asset::findOne($target->id)?->getPath())->toBe('photo.png')
            ->and($sourceDisk->get('Banners/photo.png'))->toBe('replacement')
            ->and($disk->get('photo.png'))->toBe('original')
            ->and($sourceDisk->getVisibility('Banners/photo.png'))->toBe($sourceVisibility)
            ->and($disk->getVisibility('photo.png'))->toBe($targetVisibility);
    })->with([
        'with trash' => [ElementPersisted::class, true, false],
        'without trash' => [ElementSaved::class, false, false],
        'across volumes' => [ElementPersisted::class, true, true],
    ]);

    it('restores the destination when S3 rejects deletion after the copy', function () {
        if (! class_exists(S3Client::class)) {
            $this->markTestSkipped('The optional S3 adapter and AWS SDK are not installed.');
        }

        $disk = Storage::fake('test-disk');
        $disk->put('photo.png', 'original');
        $copied = null;
        config()->set('filesystems.disks.move-s3', [
            'driver' => 's3',
            'region' => 'us-east-1',
            'bucket' => 'source',
            'key' => 'test',
            'secret' => 'test',
            'handler' => function (CommandInterface $command) use ($disk, &$copied) {
                if ($command->getName() === 'DeleteObject') {
                    $copied = $disk->get('photo.png');

                    return Create::rejectionFor(new RuntimeException('Delete failed'));
                }

                return Create::promiseFor(new Result(match ($command->getName()) {
                    'HeadObject' => ['ContentLength' => 11],
                    'GetObjectAcl' => ['Grants' => []],
                    'GetObject' => ['Body' => Utils::streamFor('replacement')],
                }));
            },
        ]);
        $volume = Volume::factory()->create(['disk' => 'move-s3']);
        $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id, 'path' => '']);
        $source = AssetModel::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => 'photo.png',
        ]);

        $this->withoutExceptionHandling();
        expect(fn () => postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'force' => true,
        ]))->toThrow(UnableToMoveFile::class);

        expect($copied)->toBe('replacement')
            ->and($disk->get('photo.png'))->toBe('original')
            ->and(Asset::findOne($source->id)?->folderId)->toBe($folder->id);
    });

    it('preserves both assets when a forced rename fails validation', function () {
        $disk = Storage::fake('test-disk');
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'filename' => 'photo.png']);
        $source = $factory->createElement(['folderId' => $banners->id]);
        $other = $factory->createElement(['folderId' => $this->folder->id]);
        $disk->put('Banners/photo.png', 'source');
        $disk->put('photo.png', 'unrelated');

        postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'filename' => 'invalid.exe',
            'force' => true,
        ])->assertOk()->assertJsonPath('assetId', $source->id)->assertJsonStructure(['conflict']);

        expect($disk->get('photo.png'))->toBe('unrelated')
            ->and(Asset::findOne($other->id)?->getPath())->toBe('photo.png')
            ->and($disk->get('Banners/photo.png'))->toBe('source')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('Banners/photo.png');
    });

    it('keeps the destination and both records if the source file is missing', function () {
        $disk = Storage::fake('test-disk');
        $banners = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id, 'path' => 'Banners/']);
        $factory = AssetModel::factory()->state(['volumeId' => $this->volume->id, 'filename' => 'photo.png']);
        $source = $factory->createElement(['folderId' => $banners->id]);
        $target = $factory->createElement(['folderId' => $this->folder->id]);
        $disk->put('photo.png', 'original');

        $this->withoutExceptionHandling();
        expect(fn () => postJson(action([ActionController::class, 'moveAsset']), [
            'assetId' => $source->id,
            'folderId' => $this->folder->id,
            'force' => true,
        ]))->toThrow(FilesystemException::class);

        expect($disk->get('photo.png'))->toBe('original')
            ->and(Asset::findOne($target->id)?->getPath())->toBe('photo.png')
            ->and(Asset::findOne($source->id)?->getPath())->toBe('Banners/photo.png');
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
