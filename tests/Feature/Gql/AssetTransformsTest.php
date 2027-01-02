<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Contracts\PreloadsAssetTransforms;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->driver = new GqlAssetTransformDriver;
    $driver = $this->driver;
    app(AssetTransformers::class)->extend('gql', fn () => $driver);
    useAssetTransformer('gql');
});

it('leaves numeric fields unchanged when applying the money directive', function (): void {
    $asset = Asset::factory()->createElement(['width' => 800, 'height' => 400]);
    gqlActivateFullAccessSchema();

    graphQL("{ asset(id: {$asset->id}) { width @money } }")
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.asset.width', 800);
});

it('reports unknown transforms on the affected field', function (): void {
    $asset = Asset::factory()->createElement(['width' => 800, 'height' => 400]);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        { assets(id: [{$asset->id}]) { height width @transform(handle: "missing") } }
        GQL)
        ->assertJsonPath('errors.0.message', 'Invalid transform handle: missing')
        ->assertJsonPath('data.assets.0', ['height' => 400, 'width' => null]);
});

it('applies the transform directive after the field arguments', function (): void {
    $asset = Asset::factory()->createElement();
    gqlActivateFullAccessSchema();

    graphQL("{ assets(id: [{$asset->id}]) { width(width: 100) @transform(width: 200) } }")
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.assets.0.width', 200);
});

it('keeps directive transforms local to their resolved Assets', function (): void {
    $asset = Asset::factory()->createElement([
        'width' => 800,
        'height' => 400,
    ]);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            transformed: asset(id: {$asset->id}) @transform(width: 320) {
                width
                height
            }
            transformedList: assets(id: [{$asset->id}]) @transform(height: 180) {
                width
                height
            }
            source: asset(id: {$asset->id}) {
                width
                height
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonPath('data.transformed.width', 320)
        ->assertJsonPath('data.transformed.height', 360)
        ->assertJsonPath('data.transformedList.0.width', 640)
        ->assertJsonPath('data.transformedList.0.height', 180)
        ->assertJsonPath('data.source.width', 800)
        ->assertJsonPath('data.source.height', 400);
});

it('resolves transform result fields for a capable non-image driver', function (): void {
    $asset = Asset::factory()->createElement([
        'filename' => 'document.pdf',
        'kind' => 'pdf',
    ]);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            asset(id: {$asset->id}) {
                url(width: 320)
                width(width: 320)
                height(height: 180)
                format(format: "webp")
                mimeType @transform(width: 320)
            }
            transformed: asset(id: {$asset->id}) @transform(width: 200) {
                url
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonPath('data.asset.url', '/gql-transform.webp')
        ->assertJsonPath('data.asset.width', 320)
        ->assertJsonPath('data.asset.height', 180)
        ->assertJsonPath('data.asset.format', 'webp')
        ->assertJsonPath('data.asset.mimeType', 'image/webp')
        ->assertJsonPath('data.transformed.url', '/gql-transform.webp');
});

it('resolves source values for Assets the transformer can’t transform', function (): void {
    config()->set('filesystems.disks.uploads', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/gql-asset-transforms'),
        'url' => 'https://example.test/uploads',
    ]);
    $volume = Volume::factory()->create(['disk' => 'uploads', 'hasUrls' => true, 'assetTransformer' => 'craft']);
    $asset = Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolder::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'clip.mp4',
        'kind' => 'video',
        'width' => 1920,
        'height' => 1080,
    ]);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            asset(id: {$asset->id}) {
                url(width: 320)
                width @transform(width: 320)
                height(width: 320)
                format(format: "webp")
                mimeType @transform(width: 320)
            }
            transformed: asset(id: {$asset->id}) @transform(width: 200) {
                url
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.asset.url', 'https://example.test/uploads/clip.mp4')
        ->assertJsonPath('data.asset.width', 1920)
        ->assertJsonPath('data.asset.height', 1080)
        ->assertJsonPath('data.asset.format', 'mp4')
        ->assertJsonPath('data.asset.mimeType', $asset->getMimeType())
        ->assertJsonPath('data.transformed.url', 'https://example.test/uploads/clip.mp4');
});

it('generates craft transforms before returning their URLs when requested', function (): void {
    Queue::fake();
    config()->set('filesystems.disks.uploads', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/gql-asset-transforms'),
        'url' => 'https://example.test/uploads',
    ]);
    Storage::disk('uploads')->deleteDirectory('');
    $volume = Volume::factory()->create(['disk' => 'uploads', 'hasUrls' => true, 'assetTransformer' => 'craft']);
    $asset = Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolder::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'photo.jpg',
        'kind' => 'image',
        'width' => 1200,
        'height' => 800,
        'dateModified' => now()->subMinute(),
    ]);
    Storage::disk('uploads')->put($asset->getPath(), file_get_contents(dirname(__DIR__, 2).'/_data/assets/files/background.jpg'));
    gqlActivateFullAccessSchema();

    $response = graphQL(<<<GQL
        {
            asset(id: {$asset->id}) {
                lazy: url(width: 100)
                field: url(width: 200, immediately: true)
            }
            assets(id: [{$asset->id}]) @transform(width: 300, immediately: true) {
                url
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonMissingPath('errors');

    expect($response->json('data.asset.lazy'))->toContain('generate-transform');

    foreach ([$response->json('data.asset.field'), $response->json('data.assets.0.url')] as $url) {
        expect($url)->toStartWith('https://example.test/uploads/')
            ->and(Storage::disk('uploads')->exists(Str::between($url, 'https://example.test/uploads/', '?')))->toBeTrue();
    }
});

it('applies parameter overrides to named transforms', function (): void {
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Thumbnail',
        'handle' => 'thumbnail',
        'width' => 200,
    ]));
    $asset = Asset::factory()->createElement();
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            asset(id: {$asset->id}) {
                url(handle: "thumbnail", width: 480)
                width(handle: "thumbnail", width: 480)
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonPath('data.asset.url', '/gql-transform.webp')
        ->assertJsonPath('data.asset.width', 480);

    expect($this->driver->request->parameters['width'])->toBe(480);
});

it('keeps Asset field resolution order-independent', function (): void {
    $asset = Asset::factory()->createElement([
        'width' => 800,
        'height' => 400,
    ]);
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            asset(id: {$asset->id}) {
                sourceBefore: width
                transformed: width(width: 320)
                sourceAfter: width
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonPath('data.asset.sourceBefore', 800)
        ->assertJsonPath('data.asset.transformed', 320)
        ->assertJsonPath('data.asset.sourceAfter', 800);
});

it('preloads GraphQL list transforms through the selected driver', function (): void {
    $asset = Asset::factory()->createElement();
    gqlActivateFullAccessSchema();

    graphQL(<<<GQL
        {
            assets(id: [{$asset->id}]) {
                url(width: 320)
            }
        }
        GQL)
        ->assertOk()
        ->assertJsonPath('data.assets.0.url', '/gql-transform.webp');

    expect($this->driver->preloaded)->toHaveCount(1)
        ->and($this->driver->preloaded[0]->parameters)->toBe(['width' => 320]);
});

class GqlAssetTransformDriver implements AssetTransformDriver, PreloadsAssetTransforms
{
    public array $preloaded = [];

    public ?AssetTransformRequest $request = null;

    public function __construct(private readonly string $url = '/gql-transform.webp') {}

    public function definition(): AssetTransformDriverDefinition
    {
        return new AssetTransformDriverDefinition([
            'ratio' => ['numeric'],
        ]);
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        $this->request = $request;

        return new AssetTransformResult(
            url: $this->url,
            mimeType: 'image/webp',
            width: $request->parameters['width'] ?? 640,
            height: $request->parameters['height'] ?? 360,
        );
    }

    public function preloadAssetTransforms(array $requests): void
    {
        $this->preloaded = $requests;
    }
}
