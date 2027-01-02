<?php

declare(strict_types=1);

require_once __DIR__.'/GraphqlMutationTestHelpers.php';

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\AssetReplaced;
use CraftCms\Cms\Asset\Folders;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Elements\User;
use CraftCms\UrlValidator\UrlValidator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
    gqlDisablePublicToken();

    $root = storage_path('framework/testing/graphql-mutations/assets-'.bin2hex(random_bytes(4)));

    config()->set('filesystems.disks.graphql-mutation-disk', [
        'driver' => 'local',
        'root' => $root,
    ]);

    $this->volume = Volume::factory()->create([
        'name' => 'Uploads',
        'handle' => 'uploads',
        'disk' => 'graphql-mutation-disk',
    ]);
    $this->rootFolder = app(Folders::class)->getRootFolderByVolumeId($this->volume->id);

    gqlActivateFullAccessSchema();
});

it('creates an asset with the save asset mutation', function (): void {
    graphQL(<<<'GRAPHQL'
mutation {
  save_uploads_Asset(
    _file: {
      fileData: "data:text/plain;base64,SGVsbG8gZnJvbSBHcmFwaFFM"
      filename: "mutation.txt"
    }
    alt: "GraphQL upload"
  ) {
    filename
    alt
  }
}
GRAPHQL)
        ->assertOk()
        ->assertHeader('content-type', 'application/graphql-response+json')
        ->assertExactJson([
            'data' => [
                'save_uploads_Asset' => [
                    'filename' => 'mutation.txt',
                    'alt' => 'GraphQL upload',
                ],
            ],
        ]);
});

it('moves an asset to the root folder of the mutation’s volume', function (string $newFolderArgument): void {
    config()->set('filesystems.disks.graphql-mutation-other-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/graphql-mutations/other-'.bin2hex(random_bytes(4))),
    ]);
    $otherVolume = Volume::factory()->create([
        'name' => 'Documents',
        'handle' => 'documents',
        'disk' => 'graphql-mutation-other-disk',
    ]);
    Volumes::reset();
    $otherRoot = app(Folders::class)->getRootFolderByVolumeId($otherVolume->id);
    gqlActivateFullAccessSchema();

    $asset = new Asset;
    $asset->tempFilePath = tempnam(sys_get_temp_dir(), 'gql');
    file_put_contents($asset->tempFilePath, 'contents');
    $asset->setFilename('document.txt');
    $asset->newFolderId = $this->rootFolder->id;
    $asset->setVolumeId($this->volume->id);
    expect(Elements::saveElement($asset))->toBeTrue();

    graphQL(<<<GRAPHQL
mutation {
  save_documents_Asset(id: {$asset->id}, title: "Moved"{$newFolderArgument}) {
    title
  }
}
GRAPHQL)
        ->assertOk()
        ->assertExactJson(['data' => ['save_documents_Asset' => ['title' => 'Moved']]]);

    $saved = Asset::findOne($asset->id);
    expect($saved->getVolumeId())->toBe($otherVolume->id)
        ->and($saved->folderId)->toBe($otherRoot->id);
    Storage::disk('graphql-mutation-other-disk')->assertExists('document.txt');
    Storage::disk('graphql-mutation-disk')->assertMissing('document.txt');
})->with([
    'without newFolderId' => '',
    'with a null newFolderId' => ', newFolderId: null',
]);

it('clears the focal point when replacing an image with a text file', function (): void {
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $this->volume->id,
        'folderId' => $this->rootFolder->id,
        'filename' => 'original.png',
        'focalPoint' => '0.2500;0.7500',
    ]);
    $disk = Storage::disk('graphql-mutation-disk');
    $disk->put('original.png', file_get_contents(dirname(__DIR__, 5).'/_data/assets/files/google.png'));
    expect($asset->getHasFocalPoint())->toBeTrue();

    $hasFocalPointAtReplacement = null;
    Event::listen(AssetReplaced::class, function (AssetReplaced $event) use (&$hasFocalPointAtReplacement): void {
        $hasFocalPointAtReplacement = $event->asset->getHasFocalPoint();
    });

    graphQL(<<<GRAPHQL
mutation {
  save_uploads_Asset(id: {$asset->id}, _file: {
    fileData: "data:text/plain;base64,U29tZSB0ZXh0"
    filename: "replaced.txt"
  }) { id }
}
GRAPHQL)
        ->assertOk()
        ->assertExactJson(['data' => ['save_uploads_Asset' => ['id' => (string) $asset->id]]]);

    $updated = Asset::findOne($asset->id);
    expect($hasFocalPointAtReplacement)->toBeFalse()
        ->and($updated->getFilename())->toBe('replaced.txt')
        ->and($updated->getHasFocalPoint())->toBeFalse()
        ->and($disk->get($updated->getPath()))->toBe('Some text');
    $disk->assertMissing('original.png');
});

it('returns the disallowed extension message as a GraphQL error', function (string $file): void {
    config()->set('app.debug', false);

    graphQL(<<<GRAPHQL
mutation {
  save_uploads_Asset(_file: {$file}) {
    filename
  }
}
GRAPHQL)
        ->assertOk()
        ->assertJsonPath('errors.0.message', '“exe” is not an allowed file extension.');
})->with([
    'file data' => '{fileData: "data:text/plain;base64,SGVsbG8=", filename: "mutation.exe"}',
    'url' => '{url: "http://files.example.test/mutation.exe"}',
]);

it('creates an asset from a remote URL with the save asset mutation', function (): void {
    app()->instance(UrlValidator::class, new UrlValidator(resolver: static fn (string $host): array => ['93.184.216.34']));
    Http::fake(['http://files.example.test/mutation.txt' => Http::response('Remote GraphQL content')]);

    graphQL(<<<'GRAPHQL'
mutation {
  save_uploads_Asset(
    _file: {
      url: "http://files.example.test/mutation.txt"
      filename: "remote.txt"
    }
  ) {
    filename
  }
}
GRAPHQL)
        ->assertOk()
        ->assertExactJson(['data' => ['save_uploads_Asset' => ['filename' => 'remote.txt']]]);

    $asset = Asset::find()->filename('remote.txt')->one();
    expect(Storage::disk('graphql-mutation-disk')->get($asset->getPath()))->toBe('Remote GraphQL content');
});
