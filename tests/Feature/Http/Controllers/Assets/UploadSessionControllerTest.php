<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Assets as AssetsService;
use CraftCms\Cms\Asset\AssetUploads;
use CraftCms\Cms\Asset\Conditions\AssetCondition;
use CraftCms\Cms\Asset\Conditions\FileTypeConditionRule;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\AssetFileHandling;
use CraftCms\Cms\Asset\Exceptions\ImageException;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Filesystem\Contracts\SkipsSizeValidation;
use CraftCms\Cms\Filesystem\Contracts\Uploader;
use CraftCms\Cms\Filesystem\Data\UploadedFile as FileData;
use CraftCms\Cms\Filesystem\Data\UploadSetup;
use CraftCms\Cms\Filesystem\Events\UploadSessionStarting;
use CraftCms\Cms\Filesystem\Models\UploadSession;
use CraftCms\Cms\Filesystem\Uploaders;
use CraftCms\Cms\Filesystem\Uploaders\S3Uploader;
use CraftCms\Cms\Filesystem\Uploaders\TusUploader;
use CraftCms\Cms\Filesystem\Uploads;
use CraftCms\Cms\Http\Controllers\Assets\UploadSessionController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Images as ImagesFacade;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    actingAs(User::findOne());
    config()->set('filesystems.disks.upload-parts', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-parts')]);
    config()->set('filesystems.disks.temp-assets', ['driver' => 'local', 'root' => storage_path('framework/testing/temp-assets')]);
    config()->set('filesystems.disks.upload-destination', ['driver' => 'local', 'root' => storage_path('framework/testing/upload-destination')]);
    Storage::fake('upload-parts');
    Storage::fake('temp-assets');
    Storage::fake('upload-destination');
    Cms::config()->assets->tempUploadDisk = 'temp-assets';
    Cms::config()->assets->uploadSessionDisk = 'upload-parts';
    Cms::config()->assets->uploadChunkSize = 3;

    $this->volume = Volume::factory()->create(['disk' => 'upload-destination']);
    $this->folder = VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'path' => '']);
});

it('requires authentication before creating an upload', function () {
    auth()->logout();

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertUnauthorized();

    expect(UploadSession::count())->toBe(0);
    Storage::disk('upload-parts')->assertDirectoryEmpty('/');
});

it('authorizes the destination before accepting bytes', function () {
    Event::fake([UploadSessionStarting::class]);
    Gate::partialMock()->shouldReceive('authorize')->andThrow(new AuthorizationException);

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertForbidden();

    expect(UploadSession::count())->toBe(0);
    Event::assertNotDispatched(UploadSessionStarting::class);
});

it('allows per-upload storage and uploader selection without changing config', function (?string $uploader) {
    app(Uploaders::class)->extend('custom', fn () => app(TusUploader::class));
    Cms::config()->assets->uploader = $uploader === null ? null : 'invalid-configured-uploader';
    $calls = 0;

    Event::listen(UploadSessionStarting::class, function (UploadSessionStarting $event) use ($uploader, &$calls) {
        $calls++;
        expect($event->request->user())->not->toBeNull()
            ->and($event->handler)->toBe(AssetUploads::class)
            ->and($event->filename)->toBe('example.txt')
            ->and($event->size)->toBe(6)
            ->and($event->parameters['folderId'])->toBe($this->folder->id);

        $event->disk = 'upload-destination';
        $event->uploader = $uploader;
    });

    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->assertJsonPath('transport.type', 'tus')->json();

    $stored = UploadSession::findOrFail($session['id']);
    expect($stored->disk)->toBe('upload-destination')
        ->and($stored->uploader)->toBe($uploader ?? 'tus')
        ->and(Cms::config()->assets->uploadSessionDisk)->toBe('upload-parts')
        ->and(Cms::config()->assets->tempUploadDisk)->toBe('temp-assets');

    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream',
        'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0,
    ], content: 'abc')->assertNoContent();

    Storage::disk('upload-destination')->assertExists("upload-sessions/{$session['id']}/parts/0");
    Storage::disk('upload-parts')->assertDirectoryEmpty('/');
    expect($calls)->toBe(1);
})->with(['automatic uploader' => [null], 'custom uploader' => ['custom']]);

it('preserves configured upload defaults when the event does not override them', function () {
    Event::fake([UploadSessionStarting::class]);
    app(Uploaders::class)->extend('custom', fn () => app(TusUploader::class));
    Cms::config()->assets->uploader = 'custom';

    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    $stored = UploadSession::findOrFail($session['id']);
    expect($stored->disk)->toBe('upload-parts')
        ->and($stored->uploader)->toBe('custom');
    Event::assertDispatchedTimes(UploadSessionStarting::class, 1);
});

it('does not keep a session or the uploaders resources when starting fails', function () {
    $uploader = Mockery::mock(Uploader::class);
    $uploader->shouldReceive('start')->once()->andThrow(new RuntimeException('CreateMultipartUpload failed.'));
    $uploader->shouldReceive('start')->once()->andReturn(new UploadSetup(
        chunkSize: 0,
        state: ['uploadId' => 'multipart-id'],
        transportType: 'custom',
        transportOptions: [],
    ));
    $uploader->shouldReceive('abort')->once()->withArgs(fn (UploadSession $session) => $session->state === ['uploadId' => 'multipart-id']);
    app(Uploaders::class)->extend('custom', fn () => $uploader);
    Cms::config()->assets->uploader = 'custom';
    $this->withoutExceptionHandling();

    $request = ['filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id];
    expect(fn () => postJson(action([UploadSessionController::class, 'store']), $request))
        ->toThrow(RuntimeException::class, 'CreateMultipartUpload failed.')
        ->and(fn () => postJson(action([UploadSessionController::class, 'store']), $request))
        ->toThrow(HttpException::class, 'The uploader returned an invalid chunk size.')
        ->and(UploadSession::count())->toBe(0);
});

it('negotiates tus, resumes short requests, and completes idempotently', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->assertJsonPath('chunkSize', 3)->assertJsonPath('transport.type', 'tus')->json();

    $url = $session['transport']['options']['url'];

    $this->options($url)->assertNoContent()->assertHeader('Tus-Version', '1.0.0')
        ->assertHeader('Tus-Extension', 'termination,expiration');
    $this->head($url)->assertStatus(412)->assertHeader('Tus-Resumable', '1.0.0');
    $this->head($url, ['Tus-Resumable' => '1.0.0'])->assertOk()
        ->assertHeader('Upload-Offset', 0)->assertHeader('Upload-Length', 6);

    foreach ([[0, 'ab'], [2, 'cde'], [5, 'f']] as [$offset, $bytes]) {
        $this->call('PATCH', $session['transport']['options']['url'], server: [
            'CONTENT_TYPE' => 'application/offset+octet-stream',
            'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => $offset,
        ], content: $bytes)->assertNoContent()->assertHeader('Tus-Resumable', '1.0.0')
            ->assertHeader('Upload-Offset', $offset + strlen($bytes));
    }

    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream',
        'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0,
    ], content: 'abc')->assertConflict()->assertHeader('Upload-Offset', 6);

    $this->getJson($session['urls']['status'])->assertExactJson(['uploaded' => true])->assertHeader('Cache-Control', 'no-store, private');
    Storage::disk('upload-parts')->put("upload-sessions/{$session['id']}/file", 'partial');
    $completed = postJson($session['urls']['complete'])->assertOk()->assertJsonMissingPath('conflictingAssetId')->json();
    $asset = Asset::findOne($completed['assetId']);

    expect($asset->getFilename())->toBe('example.txt')
        ->and($asset->size)->toBe(6);
    expect(Storage::disk('upload-destination')->get($asset->getPath()))->toBe('abcdef');
    Storage::disk('upload-parts')->assertDirectoryEmpty('upload-sessions');

    postJson($session['urls']['complete'])
        ->assertOk()->assertJsonPath('assetId', $asset->id);
    expect(Asset::find()->folderId($this->folder->id)->count())->toBe(1);
});

it('rejects oversized tus requests and incomplete files', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0,
    ], content: 'toolong')->assertStatus(413);
    postJson($session['urls']['complete'])->assertUnprocessable();

    expect(Asset::find()->folderId($this->folder->id)->count())->toBe(0);
    Storage::disk('upload-parts')->assertMissing("upload-sessions/{$session['id']}/parts/0");
});

it('does not accept another users upload session', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    auth()->logout();

    $this->getJson($session['urls']['status'])->assertNotFound();
    $this->head($session['urls']['transfer'], ['Tus-Resumable' => '1.0.0'])->assertNotFound();
    $this->deleteJson($session['urls']['transfer'])->assertNotFound();
    postJson($session['urls']['complete'])->assertNotFound();
    $this->deleteJson($session['urls']['cancel'])->assertNotFound();
    expect(UploadSession::count())->toBe(1);
});

it('rechecks permissions before resuming an upload', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    Gate::before(fn ($user, string $ability) => $ability === 'uploadAsset' ? false : null);

    $this->getJson($session['urls']['status'])->assertForbidden();
    $this->head($session['urls']['transfer'], ['Tus-Resumable' => '1.0.0'])->assertForbidden();
    $this->deleteJson($session['urls']['cancel'])->assertNoContent();
});

it('allows a five gib asset when configured regardless of PHP request limits', function () {
    Cms::config()->assets->maxUploadFileSize = 5368709120;
    Cms::config()->assets->uploadChunkSize = 2097152;

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'archive.zip', 'size' => 5368709120, 'folderId' => $this->folder->id,
    ])->assertCreated()->assertJsonPath('partCount', 2560);

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'archive.zip', 'size' => 5368709121, 'folderId' => $this->folder->id,
    ])->assertUnprocessable();
});

it('expires abandoned sessions but preserves active uploads', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    $this->travel(23)->hours();
    $this->getJson($session['urls']['status'])->assertOk();
    $this->travel(2)->hours();
    expect(app(Uploads::class)->cleanupExpired())->toBe(['removed' => 0, 'failed' => 0]);

    $this->travel(23)->hours();
    $this->getJson($session['urls']['status'])->assertGone();
    $this->head($session['urls']['transfer'], ['Tus-Resumable' => '1.0.0'])->assertGone();
    expect(app(Uploads::class)->cleanupExpired())->toBe(['removed' => 1, 'failed' => 0]);
    expect(UploadSession::count())->toBe(0);
});

it('binds guest uploads to application-defined destinations and limits', function () {
    auth()->logout();
    $authorize = fn (Request $request, array $file): bool => $file['folderId'] === $this->folder->id
        && $file['size'] <= 3
        && $file['filename'] === 'proof of address.txt'
        && ($file['context']['form'] ?? null) === 'submission';
    app(AssetUploads::class)->allowGuestUploadsUsing($authorize);

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'proof of address.txt', 'size' => 4, 'folderId' => $this->folder->id, 'context' => ['form' => 'submission'],
    ])->assertForbidden();

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'proof of address.txt', 'size' => 3, 'folderId' => 99999, 'context' => ['form' => 'submission'],
    ])->assertForbidden();

    expect(UploadSession::count())->toBe(0);

    $response = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'proof of address.txt', 'size' => 3, 'folderId' => $this->folder->id, 'context' => ['form' => 'submission'],
    ])->assertCreated();
    $session = $response->json();
    $this->withCredentials();
    $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());

    $storedSession = UploadSession::findOrFail($session['id']);
    expect($storedSession->parameters['folderId'])->toBe($this->folder->id);
    $storedSession->update(['parameters' => array_reverse($storedSession->parameters, preserve_keys: true)]);
    app(AssetUploads::class)->allowGuestUploadsUsing(fn (): bool => false);
    $this->getJson($session['urls']['status'])->assertForbidden();
    postJson($session['urls']['complete'])->assertForbidden();
    Storage::disk('upload-destination')->assertDirectoryEmpty('/');

    app(AssetUploads::class)->allowGuestUploadsUsing($authorize);
    $this->call('PATCH', $session['transport']['options']['url'], cookies: $this->prepareCookiesForRequest(), server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: 'abc')->assertNoContent();
    $completed = postJson($session['urls']['complete'])->assertOk()->json();

    $asset = Asset::findOne($completed['assetId']);
    expect($asset->folderId)->toBe($this->folder->id)
        ->and($asset->filename)->toBe('proof-of-address.txt')
        ->and(Storage::disk('upload-destination')->get($asset->getPath()))->toBe('abc');
});

it('preserves image dimensions through chunk assembly and asset processing', function () {
    $image = UploadedFile::fake()->image('photo.png', 13, 17);
    $bytes = file_get_contents($image->getRealPath());
    Cms::config()->assets->uploadChunkSize = 1048576;
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'photo.png', 'size' => strlen($bytes), 'folderId' => $this->folder->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: $bytes)->assertNoContent();
    $completed = postJson($session['urls']['complete'])->assertOk()->json();

    $asset = Asset::findOne($completed['assetId']);
    expect($asset->getWidth())->toBe(13)->and($asset->getHeight())->toBe(17)
        ->and($asset->getMimeType())->toBe('image/png');
});

describe('what the uploader read from the file', function () {
    beforeEach(function () {
        Cms::config()->assets->uploadChunkSize = 1048576;

        $this->uploadImage = function (array $parameters, array $completion = []): array {
            $image = UploadedFile::fake()->image('photo.png', 13, 17);
            $bytes = file_get_contents($image->getRealPath());
            $session = postJson(action([UploadSessionController::class, 'store']), [
                'filename' => 'photo.png', 'size' => strlen($bytes), ...$parameters,
            ])->assertCreated()->json();
            $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: $bytes)->assertNoContent();

            return postJson($session['urls']['complete'], $completion)->assertOk()->json();
        };
    });

    it('stores the colors the uploader sampled instead of sampling the image', function () {
        $colors = ['dominant' => '#3a6ea5', 'grid' => [['#3a6ea5', '#123456', '#abcdef']], 'palette' => ['#3a6ea5', '#123456'], 'luminance' => [[[0.1, 0.2], null, [0.0, 1.0]]], 'weights' => [0.6, 0.4]];
        $images = Mockery::mock(ImagesFacade::getFacadeRoot())->makePartial();
        $images->shouldNotReceive('sample');
        ImagesFacade::swap($images);

        $original = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => ['colors' => $colors, 'hash' => 'fcfbf8e7ecdad4a3']]);
        $replacementColors = ['dominant' => null, 'grid' => [['#654321']], 'palette' => ['#654321'], 'luminance' => [[[0.2, 0.3]]], 'weights' => [1.0]];
        ($this->uploadImage)(['operation' => 'replace', 'assetId' => $original['assetId']], ['analysis' => ['colors' => $replacementColors, 'hash' => '0f0f0f0f0f0f0f0f']]);

        expect(AssetModel::findOrFail($original['assetId'])->analysis['colors'])->toEqual($replacementColors);
    });

    it('stores the hash the uploader found along with its colors', function () {
        $colors = ['dominant' => null, 'grid' => [['#654321']], 'palette' => ['#654321'], 'luminance' => [[[0.2, 0.3]]], 'weights' => [1.0]];
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => ['colors' => $colors, 'hash' => 'fcfbf8e7ecdad4a3']]);

        expect(Asset::findOne($completed['assetId'])->analysis->hash)->toBe('fcfbf8e7ecdad4a3');
    });

    it('finds the hash itself when the uploader sends one without colors', function () {
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => ['hash' => 'fcfbf8e7ecdad4a3']]);

        expect(Asset::findOne($completed['assetId'])->analysis->hash)->toMatch('/^[0-9a-f]{16}$/')->not->toBe('fcfbf8e7ecdad4a3');
    });

    it('finds the hash itself when the uploader sends one that isn’t a hash', function () {
        $colors = ['dominant' => null, 'grid' => [['#654321']], 'palette' => ['#654321'], 'luminance' => [[[0.2, 0.3]]], 'weights' => [1.0]];
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => ['colors' => $colors, 'hash' => 'x']]);
        $analysis = Asset::findOne($completed['assetId'])->analysis;

        // Its colors are kept, since only its hash was missing
        expect($analysis->hash)->toMatch('/^[0-9a-f]{16}$/')
            ->and($analysis->colors->grid)->toBe([['#654321']]);
    });

    it('ignores what the uploader read when the uploader returns a different file', function () {
        $image = UploadedFile::fake()->image('photo.png', 5, 5);
        $transcoded = file_get_contents($image->getRealPath());
        $uploader = Mockery::mock(SkipsSizeValidation::class);
        $uploader->shouldReceive('start')->andReturn(new UploadSetup(chunkSize: 1048576, state: [], transportType: 'custom', transportOptions: []));
        $uploader->shouldReceive('complete')->andReturnUsing(function (UploadSession $session) use ($transcoded) {
            Storage::disk('upload-parts')->put($session->path(), $transcoded);

            return new FileData(Storage::disk('upload-parts'), $session->path(), $session->filename);
        });
        $uploader->shouldReceive('abort');
        app(Uploaders::class)->extend('transcoding', fn () => $uploader);
        Cms::config()->assets->uploader = 'transcoding';

        $colors = ['dominant' => null, 'grid' => [['#654321']], 'palette' => ['#654321'], 'luminance' => [[[0.2, 0.3]]], 'weights' => [1.0]];
        $session = postJson(action([UploadSessionController::class, 'store']), [
            'filename' => 'photo.png', 'size' => strlen($transcoded) + 100, 'folderId' => $this->folder->id,
        ])->assertCreated()->json();
        $completed = postJson($session['urls']['complete'], ['analysis' => ['colors' => $colors, 'hash' => 'fcfbf8e7ecdad4a3']])->assertOk()->json();
        $analysis = Asset::findOne($completed['assetId'])->analysis;

        expect($analysis->hash)->toMatch('/^[0-9a-f]{16}$/')->not->toBe('fcfbf8e7ecdad4a3')
            ->and($analysis->colors->grid)->not->toBe([['#654321']]);
    });

    it('lists images the upload looks like a copy of', function () {
        $original = ($this->uploadImage)(['folderId' => $this->folder->id]);
        $copy = ($this->uploadImage)(['folderId' => $this->folder->id]);

        expect($original['duplicates'])->toBe([])
            ->and($copy['duplicates'])->toHaveCount(1)
            ->and($copy['duplicates'][0])->toMatchArray(['id' => $original['assetId']])
            ->and($copy['duplicates'][0]['url'])->toContain((string) $original['assetId'])
            // Shown as the image’s chip, linked to its edit page
            ->and($copy['duplicates'][0]['chipHtml'])->toContain('<craft-chip', 'data-id="'.$original['assetId'].'"', 'href="'.$copy['duplicates'][0]['url'].'"');
    });

    it('lists copies in the volume a temporary upload will be moved to', function () {
        $field = Entry::factory()
            ->withField('attachment', Assets::class, [
                'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
                'defaultUploadLocationSubpath' => '{id}',
            ])->createElementWithFields(save: false)->fields->get('attachment');
        $otherVolume = Volume::factory()->create(['disk' => 'upload-destination']);
        $otherFolder = VolumeFolder::factory()->create(['volumeId' => $otherVolume->id, 'path' => '']);

        $original = ($this->uploadImage)(['folderId' => $this->folder->id]);
        ($this->uploadImage)(['folderId' => $otherFolder->id]);
        $staged = ($this->uploadImage)(['fieldId' => $field->id]);
        $copy = ($this->uploadImage)(['fieldId' => $field->id]);

        expect(Asset::findOne($copy['assetId'])->volumeId)->toBeNull()
            ->and(array_column($staged['duplicates'], 'id'))->toBe([$original['assetId']])
            ->and(array_column($copy['duplicates'], 'id'))->toBe([$original['assetId']]);
    });

    it('gives the details to compare copies by', function () {
        $subfolder = VolumeFolder::factory()->create([
            'volumeId' => $this->volume->id,
            'parentId' => $this->folder->id,
            'name' => 'Harbor',
            'path' => 'Harbor/',
        ]);
        $original = ($this->uploadImage)(['folderId' => $subfolder->id]);
        AssetModel::findOrFail($original['assetId'])->sites()->updateExistingPivot(Sites::getPrimarySite()->id, ['alt' => 'Boats moored at dawn']);
        $copy = ($this->uploadImage)(['folderId' => $this->folder->id]);
        $duplicate = $copy['duplicates'][0];
        $luminance = fn (int $id): ?array => Asset::find()->id($id)->one()->analysis?->colors?->luminance;

        expect($duplicate)->toMatchArray([
            'id' => $original['assetId'],
            'filename' => 'photo.png',
            'width' => 13,
            'height' => 17,
            'size' => AssetModel::findOrFail($original['assetId'])->size,
            'extension' => 'png',
            'location' => "{$this->volume->name} / Harbor",
            'uploader' => User::findOne()->getName(),
            'alt' => 'Boats moored at dawn',
        ])
            ->and($duplicate['size'])->toBeGreaterThan(0)
            ->and($duplicate['dateCreated'])->toBeString()->not->toBeEmpty()
            // Thumbnails are served for volumes without public URLs too
            ->and($this->volume->hasUrls)->toBeFalse()
            ->and($duplicate['thumbUrl'])->toBeString()->not->toBeEmpty()
            // How light each image is, which the comparison's slider is drawn for
            ->and($duplicate['luminance'])->not->toBeEmpty()->toEqual($luminance($original['assetId']))
            ->and($copy['luminance'])->not->toBeEmpty()->toEqual($luminance($copy['assetId']));
    });

    it('only lists copies the uploader can view', function () {
        ($this->uploadImage)(['folderId' => $this->folder->id]);
        Gate::before(fn ($user, string $ability, array $arguments) => $ability === 'view' && ($arguments[0] ?? null) instanceof Asset ? false : null);

        expect(($this->uploadImage)(['folderId' => $this->folder->id])['duplicates'])->toBe([]);
    });

    it('stores the metadata the uploader read, dropping anything that isn’t valid', function () {
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => ['metadata' => [
            'title' => '  Harbor at dusk ',
            'description' => 'Boats at dusk',
            'keywords' => ['harbor', 5, ['nested']],
            'dateTaken' => 'yesterday',
            'latitude' => 'north',
            'longitude' => 16.37,
            'extra' => 'x',
        ]]]);
        $asset = Asset::findOne($completed['assetId']);

        expect($asset->analysis->metadata->toArray())->toMatchArray([
            'title' => 'Harbor at dusk',
            'description' => 'Boats at dusk',
            'keywords' => ['harbor', '5'],
            'dateTaken' => null,
            'latitude' => null,
            'longitude' => null,
        ])
            ->and($asset->title)->toBe('Harbor at dusk')
            ->and($asset->alt)->toBe('Boats at dusk');
    });

    it('ignores what AI tasks find, which can’t be set from a request', function () {
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], ['analysis' => [
            'metadata' => ['title' => 'Harbor'],
            'type' => 'logo',
            'keywords' => ['injected'],
            'text' => 'Injected',
        ]]);
        $analysis = Asset::findOne($completed['assetId'])->analysis;

        expect($analysis->metadata->title)->toBe('Harbor')
            ->and($analysis->type)->toBeNull()
            ->and($analysis->keywords)->toBeNull()
            ->and($analysis->text)->toBeNull();
    });

    it('samples the image itself without usable colors from the uploader', function (?array $colors) {
        $completed = ($this->uploadImage)(['folderId' => $this->folder->id], $colors === null ? [] : ['analysis' => ['colors' => $colors]]);

        expect(Asset::findOne($completed['assetId'])->analysis->colors->grid)->toHaveCount(4)->each->toHaveCount(3);
    })->with([
        'none sent' => [null],
        'empty grid' => [['dominant' => '#3a6ea5', 'grid' => []]],
        'too many rows' => [['dominant' => null, 'grid' => array_fill(0, 5, ['#3a6ea5'])]],
        'too many columns' => [['dominant' => null, 'grid' => [array_fill(0, 5, '#3a6ea5')]]],
        'ragged rows' => [['dominant' => null, 'grid' => [['#3a6ea5', '#3a6ea5'], ['#3a6ea5']]]],
        'not hex colors' => [['dominant' => null, 'grid' => [['red;x']]]],
        'unexpected keys' => [['dominant' => null, 'grid' => [['#3a6ea5']], 'extra' => 'x']],
        'luminance out of range' => [['dominant' => null, 'grid' => [['#3a6ea5']], 'luminance' => [[[0.5, 2]]]]],
        'luminance not in pairs' => [['dominant' => null, 'grid' => [['#3a6ea5']], 'luminance' => [[[0.5]]]]],
    ]);
});

it('resolves a fields dynamic upload folder from its element context', function () {
    $result = Entry::factory()
        ->withField('attachment', Assets::class, [
            'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
            'defaultUploadLocationSubpath' => '{uid}',
        ])->createElementWithFields(['title' => 'Upload target']);

    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3,
        'fieldId' => $result->fields->get('attachment')->id,
        'elementId' => $result->element->id, 'siteId' => $result->element->siteId,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: 'abc')->assertNoContent();
    $completed = postJson($session['urls']['complete'])->assertOk()->json();

    expect(Asset::findOne($completed['assetId'])->getPath())->toBe("{$result->element->uid}/example.txt");
});

it('stages an upload until an unsaved element dynamic folder can be resolved', function () {
    $result = Entry::factory()
        ->withField('attachment', Assets::class, [
            'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
            'defaultUploadLocationSubpath' => '{id}',
        ])->createElementWithFields(save: false);

    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3,
        'fieldId' => $result->fields->get('attachment')->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream',
        'HTTP_TUS_RESUMABLE' => '1.0.0',
        'HTTP_UPLOAD_OFFSET' => 0,
    ], content: 'abc')->assertNoContent();
    $completed = postJson($session['urls']['complete'])->assertOk()->json();

    $temporaryFolder = app(AssetsService::class)->getUserTemporaryUploadFolder();
    $asset = Asset::findOne($completed['assetId']);
    $temporaryPath = $asset->getPath();

    expect($asset->volumeId)->toBeNull()
        ->and($asset->folderId)->toBe($temporaryFolder->id)
        ->and(Storage::disk('temp-assets')->get($temporaryPath))->toBe('abc');
    Storage::disk('upload-parts')->assertDirectoryEmpty('upload-sessions');

    $result->element->setFieldValue('attachment', [$asset->id]);
    expect(Elements::saveElement($result->element))->toBeTrue();

    $asset = Asset::findOne($asset->id);
    expect($asset->volumeId)->toBe($this->volume->id)
        ->and($asset->getPath())->toBe("{$result->element->id}/example.txt")
        ->and(Storage::disk('upload-destination')->get($asset->getPath()))->toBe('abc');
    Storage::disk('temp-assets')->assertMissing($temporaryPath);
});

it('keeps the staged bytes when required processing fails and retries completion', function (RuntimeException $failure) {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: 'abc')->assertNoContent();
    Event::listen(AssetFileHandling::class, function () use ($failure) {
        throw $failure;
    });
    postJson($session['urls']['complete'])->assertServerError();
    Storage::disk('upload-parts')->assertExists("upload-sessions/{$session['id']}/file");

    Event::forget(AssetFileHandling::class);
    postJson($session['urls']['complete'])->assertOk();
    expect(Asset::find()->folderId($this->folder->id)->count())->toBe(1);
})->with([
    'processing error' => fn () => new RuntimeException('Required processing failed.'),
    'image processing error' => fn () => new ImageException('Not enough memory available to perform this image operation.'),
]);

it('replaces the existing asset without creating a second asset', function (string $subpath) {
    config()->set('filesystems.disks.upload-destination.root', Storage::disk('upload-destination')->path(''));
    $this->volume = Volume::factory()->create(['disk' => 'upload-destination', 'subpath' => $subpath]);
    $this->folder = VolumeFolder::factory()->create(['volumeId' => $this->volume->id, 'path' => '']);

    $upload = function (string $bytes, array $parameters): array {
        $session = postJson(action([UploadSessionController::class, 'store']), [
            'filename' => 'example.txt', 'size' => strlen($bytes), ...$parameters,
        ])->assertCreated()->json();
        foreach (str_split($bytes, 3) as $index => $chunk) {
            $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => $index * 3], content: $chunk)->assertNoContent();
        }

        return postJson($session['urls']['complete'])->assertOk()->json();
    };

    $original = $upload('abc', ['folderId' => $this->folder->id]);
    $replacement = $upload('defghi', ['operation' => 'replace', 'assetId' => $original['assetId']]);
    $asset = Asset::findOne($original['assetId']);

    expect($replacement['assetId'])->toBe($original['assetId'])
        ->and($asset->size)->toBe(6)
        ->and(Storage::disk('upload-destination')->get($subpath.$asset->getPath()))->toBe('defghi')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(1);
})->with([
    'volume root' => [''],
    'volume subpath' => ['uploads/'],
]);

it('rejects a malformed svg without changing the existing asset or keeping the upload', function (string $operation) {
    $upload = function (string $filename, string $bytes, array $parameters): array {
        $session = postJson(action([UploadSessionController::class, 'store']), [
            'filename' => $filename, 'size' => strlen($bytes), ...$parameters,
        ])->assertCreated()->json();
        foreach (str_split($bytes, 3) as $index => $chunk) {
            $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => $index * 3], content: $chunk)->assertNoContent();
        }

        return $session;
    };

    $original = postJson($upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', ['folderId' => $this->folder->id])['urls']['complete'])
        ->assertOk()->json();
    $originalBytes = Storage::disk('upload-destination')->get('logo.svg');

    $session = $upload('broken.svg', 'not an svg', $operation === 'replace'
        ? ['operation' => 'replace', 'assetId' => $original['assetId']]
        : ['folderId' => $this->folder->id]);

    // Retrying returns the same answer, since the file won't become valid
    foreach ([1, 2] as $attempt) {
        postJson($session['urls']['complete'])->assertBadRequest()
            ->assertJsonPath('errors.filename.0', 'There was a problem sanitizing the SVG file contents, likely due to malformed XML.');
    }

    $asset = Asset::findOne($original['assetId']);
    expect($asset->getFilename())->toBe('logo.svg')
        ->and(Asset::find()->folderId($this->folder->id)->count())->toBe(1)
        ->and(Storage::disk('upload-destination')->allFiles())->toBe(['logo.svg'])
        ->and(Storage::disk('upload-destination')->get('logo.svg'))->toBe($originalBytes);
    Storage::disk('upload-parts')->assertDirectoryEmpty('upload-sessions');
})->with(['upload', 'replace']);

it('keeps an asset’s filename when the replacement’s name cleans to it', function () {
    $upload = function (string $filename, string $bytes, array $parameters): array {
        $session = postJson(action([UploadSessionController::class, 'store']), [
            'filename' => $filename, 'size' => strlen($bytes), ...$parameters,
        ])->assertCreated()->json();
        $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: $bytes)->assertNoContent();

        return postJson($session['urls']['complete'])->assertOk()->json();
    };
    Cms::config()->assets->uploadChunkSize = 10;

    $original = $upload('public-pending.txt', 'abc', ['folderId' => $this->folder->id]);
    $replacement = $upload('public pending.txt', 'defg', ['operation' => 'replace', 'assetId' => $original['assetId']]);

    expect($replacement['filename'])->toBe('public-pending.txt')
        ->and(Asset::findOne($original['assetId'])->getFilename())->toBe('public-pending.txt')
        ->and(Storage::disk('upload-destination')->allFiles())->toBe(['public-pending.txt'])
        ->and(Storage::disk('upload-destination')->get('public-pending.txt'))->toBe('defg');
});

it('rejects an upload when the fields upload location cannot be resolved for the element', function () {
    $user = User::findOne();
    expect($user->enabled)->toBeTrue()->and($user->slug)->toBeNull();
    $fieldId = Entry::factory()
        ->withField('attachment', Assets::class, [
            'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
            'defaultUploadLocationSubpath' => 'Field Files/{slug}',
        ])->createElementWithFields()->fields->get('attachment')->id;

    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'fieldId' => $fieldId, 'elementId' => $user->id,
    ])->assertBadRequest()->assertJsonPath('message', 'The Attachment field’s Default Upload Location setting has an invalid subpath (“Field Files/{slug}”).');
    expect(UploadSession::count())->toBe(0);

    // Without an element, nothing can be resolved yet, so it's staged in the temporary folder
    postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'fieldId' => $fieldId,
    ])->assertCreated();
});

it('rejects uploaded files that do not match the fields selection condition', function () {
    $result = Entry::factory()
        ->withField('attachment', Assets::class, [
            'defaultUploadLocationSource' => "volume:{$this->volume->uid}",
            'selectionCondition' => [
                'class' => AssetCondition::class,
                'conditionRules' => [[
                    'class' => FileTypeConditionRule::class,
                    'values' => ['image'],
                ]],
            ],
        ])->createElementWithFields([]);

    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'attachment.txt', 'size' => 3,
        'fieldId' => $result->fields->get('attachment')->id,
        'elementId' => $result->element->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: ['CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0], content: 'abc')->assertNoContent();

    postJson($session['urls']['complete'])->assertBadRequest()
        ->assertJsonPath('message', 'attachment.txt isn’t selectable for this field.');
    expect(Asset::find()->count())->toBe(0);
});

it('rejects malformed tus patches without advancing the offset', function (array $headers, int $status) {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream', 'HTTP_TUS_RESUMABLE' => '1.0.0',
        ...$headers,
    ], content: 'abc')->assertStatus($status)->assertHeader('Tus-Resumable', '1.0.0');

    expect(UploadSession::findOrFail($session['id'])->state['offset'])->toBe(0);
    Storage::disk('upload-parts')->assertMissing("upload-sessions/{$session['id']}/parts/0");
})->with([
    'missing offset' => [[], 400],
    'negative offset' => [['HTTP_UPLOAD_OFFSET' => '-1'], 400],
    'fractional offset' => [['HTTP_UPLOAD_OFFSET' => '1.5'], 400],
    'offset mismatch' => [['HTTP_UPLOAD_OFFSET' => '3'], 409],
    'media type' => [['HTTP_UPLOAD_OFFSET' => '0', 'CONTENT_TYPE' => 'application/octet-stream'], 415],
]);

it('terminates tus uploads and tolerates repeated cleanup', function () {
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();
    $this->call('PATCH', $session['transport']['options']['url'], server: [
        'CONTENT_TYPE' => 'application/offset+octet-stream',
        'HTTP_TUS_RESUMABLE' => '1.0.0', 'HTTP_UPLOAD_OFFSET' => 0,
    ], content: 'abc')->assertNoContent();

    $this->delete($session['transport']['options']['url'], headers: ['Tus-Resumable' => '1.0.0'])->assertNoContent();
    $this->deleteJson($session['urls']['cancel'])->assertNoContent();
    $this->head($session['transport']['options']['url'], ['Tus-Resumable' => '1.0.0'])->assertNotFound();
    expect(UploadSession::count())->toBe(0);
    Storage::disk('upload-parts')->assertDirectoryEmpty('upload-sessions');
});

it('binds custom S3 signatures to the authorized sessions key and multipart id', function () {
    $uploader = Mockery::mock(S3Uploader::class)->makePartial();
    $uploader->shouldReceive('start')->andReturnUsing(fn (UploadSession $session) => new UploadSetup(
        chunkSize: 5242880,
        state: ['uploadId' => 'multipart-id'],
        transportType: 's3',
        transportOptions: ['key' => $session->path(), 'uploadId' => 'multipart-id'],
    ));
    $uploader->shouldReceive('sign')->once()->withArgs(fn (UploadSession $session, string $method, ?int $part) => $method === 'PUT' && $part === 1)
        ->andReturn(['url' => 'https://storage.example/signed']);
    app(Uploaders::class)->extend('s3-test', fn () => $uploader);
    Cms::config()->assets->uploader = 's3-test';
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 3, 'folderId' => $this->folder->id,
    ])->assertCreated()->assertJsonPath('transport.type', 's3')->json();
    $request = ['method' => 'PUT', 'partNumber' => 1, 'key' => $session['transport']['options']['key'], 'uploadId' => 'multipart-id'];

    postJson($session['urls']['transfer'], [...$request, 'key' => 'another/file'])->assertNotFound();
    postJson($session['urls']['transfer'], [...$request, 'uploadId' => 'another-upload'])->assertNotFound();
    postJson($session['urls']['transfer'], [...$request, 'method' => 'HEAD'])->assertUnprocessable();
    postJson($session['urls']['transfer'], $request)->assertOk()->assertJsonPath('url', 'https://storage.example/signed');

    Gate::partialMock()->shouldReceive('authorize')->andThrow(new AuthorizationException);
    postJson($session['urls']['transfer'], $request)->assertForbidden();
    $this->deleteJson($session['urls']['transfer'], $request)->assertUnprocessable();

    $uploader->shouldReceive('sign')->once()->withArgs(fn (UploadSession $session, string $method, ?int $part) => $method === 'DELETE')
        ->andReturn(['url' => 'https://storage.example/abort']);
    $this->travel(25)->hours();
    $this->deleteJson($session['urls']['transfer'], [...$request, 'method' => 'DELETE'])
        ->assertOk()->assertJsonPath('url', 'https://storage.example/abort');
});

it('rejects files whose size differs from the session unless the uploader skips size validation', function () {
    $uploader = fn (string ...$interfaces) => tap(Mockery::mock(...$interfaces), function (MockInterface $uploader) {
        $uploader->shouldReceive('start')->andReturn(new UploadSetup(chunkSize: 3, state: [], transportType: 'custom', transportOptions: []));
        $uploader->shouldReceive('complete')->andReturnUsing(function (UploadSession $session) {
            Storage::disk('upload-parts')->put($session->path(), 'transcoded');

            return new FileData(Storage::disk('upload-parts'), $session->path(), $session->filename);
        });
        $uploader->shouldReceive('abort');
    });
    app(Uploaders::class)->extend('strict', fn () => $uploader(Uploader::class));
    app(Uploaders::class)->extend('transcoding', fn () => $uploader(SkipsSizeValidation::class));
    $start = fn () => postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->json();

    Cms::config()->assets->uploader = 'strict';
    postJson($start()['urls']['complete'])->assertUnprocessable()->assertJsonPath('message', 'The uploaded file has an incorrect size.');

    Cms::config()->assets->uploader = 'transcoding';
    $asset = Asset::findOne(postJson($start()['urls']['complete'])->assertOk()->json('assetId'));
    expect(Storage::disk('upload-destination')->get($asset->getPath()))->toBe('transcoded');
});

it('delegates custom protocol requests to the uploader and persists its state', function () {
    $uploader = Mockery::mock(Uploader::class);
    $uploader->shouldReceive('start')->andReturn(new UploadSetup(
        chunkSize: 3,
        state: ['received' => 0],
        transportType: 'custom',
        transportOptions: [],
    ));
    $uploader->shouldReceive('handleRequest')->andReturnUsing(function (Request $request, UploadSession $session) {
        if ($request->isMethod('POST')) {
            $session->state = ['received' => strlen($request->input('bytes'))];
        }

        return new JsonResponse(['received' => $session->state['received']]);
    });
    app(Uploaders::class)->extend('custom', fn () => $uploader);
    Cms::config()->assets->uploader = 'custom';
    $session = postJson(action([UploadSessionController::class, 'store']), [
        'filename' => 'example.txt', 'size' => 6, 'folderId' => $this->folder->id,
    ])->assertCreated()->assertJsonPath('transport.type', 'custom')->json();

    postJson($session['urls']['transfer'], ['bytes' => 'abc'])->assertOk()->assertExactJson(['received' => 3]);
    $this->getJson($session['urls']['transfer'])->assertOk()->assertExactJson(['received' => 3]);
});
