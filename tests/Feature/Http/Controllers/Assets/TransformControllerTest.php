<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder as VolumeFolderModel;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Http\Controllers\Assets\TransformController;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Events\ImageTransforming;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Image\PreloadedTransformIndexes;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\Cms\View\TemplateCaches;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function (): void {
    config()->set('filesystems.disks.test-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/transform-controller-test/test-disk'),
    ]);

    $this->volume = Volume::factory()->create(['disk' => 'test-disk']);
    $this->folder = VolumeFolderModel::factory()->create(['volumeId' => $this->volume->id]);
});

describe('generate', function (): void {
    it('allows shared caching of private transforms only with a transform token', function (): void {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => test()->volume->id,
            'folderId' => test()->folder->id,
            'filename' => 'private-transform.jpg',
            'kind' => 'image',
            'width' => 1200,
            'height' => 800,
            'dateModified' => now()->subMinute(),
        ]);
        $asset->getVolume()->sourceDisk()->put(
            $asset->getPath(),
            file_get_contents(dirname(__DIR__, 4).'/_data/assets/files/background.jpg'),
        );

        $result = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
        $tags = [];
        Event::listen(RequestHandled::class, function () use (&$tags): void {
            $tags[] = app(ResponseCacheability::class)->getTags();
        });

        get($result->url)
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie')
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'max-age=86400, public');

        // Generating the transform for the response mustn't expire it, as a temporary URL in a page would.
        get('/'.Cms::config()->routing->cpTrigger.parse_url($result->url, PHP_URL_PATH).'?'.parse_url($result->url, PHP_URL_QUERY))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=86400, public');

        $indexId = app(ImageTransformer::class)->getTransformIndex($asset, ['width' => 100])->id;
        expect($tags)->toHaveCount(2)
            ->each->toContain(ImageTransformer::INDEX_CACHE_TAG, "transform-index::$indexId", "element::$asset->id");

        $this->withCookie(config('session.cookie'), session()->getId())->head($result->url)
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie');

        parse_str((string) parse_url($result->url, PHP_URL_QUERY), $params);
        $this->json('GET', Url::actionUrl('assets/generate-transform'), ['transformToken' => $params['transformToken']])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $index = app(ImageTransformer::class)->getTransformIndex($asset, ['width' => 100]);
        $url = Url::actionUrl('assets/generate-transform', ['transformId' => $index->id]);
        get($url)->assertForbidden();

        actingAs(User::findOne());
        ResponseHeaders::setCache(3600);
        get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    });

    it('tags a streamed transform with the index that replaced a stale one and its generation dependencies', function (bool $futureAsset): void {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => test()->volume->id,
            'folderId' => test()->folder->id,
            'filename' => 'stale-transform.jpg',
            'kind' => 'image',
            'width' => 1200,
            'height' => 800,
            'dateModified' => now()->subMinute(),
        ]);
        $asset->getVolume()->sourceDisk()->put(
            $asset->getPath(),
            file_get_contents(dirname(__DIR__, 4).'/_data/assets/files/background.jpg'),
        );

        $result = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
        $stale = app(ImageTransformer::class)->getTransformIndex($asset, ['width' => 100]);
        // SQLite reuses the highest deleted ID, which would hide a stale tag.
        app(ImageTransformer::class)->getTransformIndex($asset, ['width' => 200]);
        if ($futureAsset) {
            // Every index is stale then, so resolving it again during the request would replace it again.
            AssetModel::whereKey($asset->id)->update(['dateModified' => now()->addDay()]);
        } else {
            DB::table(Table::IMAGETRANSFORMINDEX)->where('id', $stale->id)->update(['dateIndexed' => '2000-01-01 00:00:00']);
        }
        app(PreloadedTransformIndexes::class)->forget($stale);
        // Dependencies added while generating the image apply to the response.
        Event::listen(ImageTransforming::class, fn () => CacheDependencyCollector::addTags(['listener-tag']));
        $tags = [];
        Event::listen(RequestHandled::class, function () use (&$tags): void {
            $tags = app(ResponseCacheability::class)->getTags();
        });

        get($result->url)->assertOk()->assertHeader('Cache-Control', 'max-age=86400, public');

        expect($tags)->toContain('listener-tag');
        $current = DB::table(Table::IMAGETRANSFORMINDEX)->where('transformString', $stale->transformString)->pluck('id')->all();
        expect($current)->toHaveCount(1)->not->toContain($stale->id)
            ->and($tags)->toContain("transform-index::$current[0]")
            ->not->toContain("transform-index::$stale->id");
    })->with([
        'indexed before the asset changed' => false,
        'asset modified in the future' => true,
    ]);

    it('prevents caching the broken image when a transform fails', function (): void {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => test()->volume->id,
            'folderId' => test()->folder->id,
            'filename' => 'missing-source.jpg',
            'kind' => 'image',
            'width' => 1200,
            'height' => 800,
        ]);

        // Without a source file, generating the transform fails.
        Queue::fake();
        $result = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
        // CI installs cms-assets without its icons.
        $icon = Icons::resolveIconPath('image-slash');
        $createdIcon = ! File::exists($icon);
        if ($createdIcon) {
            File::ensureDirectoryExists(dirname($icon));
            File::put($icon, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        }

        try {
            get($result->url)
                ->assertServerError()
                ->assertHeader('Content-Type', 'image/svg+xml')
                ->assertHeader('Cache-Control', 'no-store, private');
        } finally {
            if ($createdIcon) {
                File::delete($icon);
            }
        }
    });

    it('checks the session CSRF token on transform POSTs', function (): void {
        $this->app->instance('env', 'local');
        $this->withSession(['_token' => 'session-token']);
        session()->save();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

        $url = action([TransformController::class, 'generate'], ['transformToken' => 'invalid']);
        postJson($url, ['_token' => 'wrong-token'])->assertStatus(419);
        postJson($url, ['_token' => 'session-token'])->assertBadRequest();
    });

    it('serves Craft driver transform results from a configured private output filesystem', function (): void {
        config()->set('filesystems.disks.configured-private-source', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/transform-controller-test/configured-private-source'),
        ]);
        configureCraftTransformer(['outputDisk' => 'configured-private-target']);
        config()->set('filesystems.disks.configured-private-target', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/transform-controller-test/configured-private-target'),
        ]);
        $volume = Volume::factory()->create([
            'disk' => 'configured-private-source',
        ]);
        $folder = VolumeFolderModel::factory()->create(['volumeId' => $volume->id]);
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $volume->id,
            'folderId' => $folder->id,
            'filename' => 'configured-private.jpg',
            'kind' => 'image',
            'width' => 1200,
            'height' => 800,
        ]);
        $asset->getVolume()->sourceDisk()->put(
            $asset->getPath(),
            file_get_contents(dirname(__DIR__, 4).'/_data/assets/files/background.jpg'),
        );
        Queue::fake();

        $result = app(AssetTransformers::class)->transform($asset, ['width' => 100]);

        get($result->url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    });

    it('rejects invalid private transform tokens', function (): void {
        get(action([TransformController::class, 'generate'], ['transformToken' => 'invalid']))->assertBadRequest();
    });

    it('invalidates cached private URLs without reassigning them when clearing transforms', function (bool $all): void {
        $asset = AssetModel::factory()->createElement([
            'volumeId' => test()->volume->id,
            'folderId' => test()->folder->id,
            'filename' => 'private-source.jpg',
            'kind' => 'image',
            'width' => 1200,
            'height' => 800,
            'dateModified' => now()->subMinute(),
        ]);
        $asset->getVolume()->sourceDisk()->put(
            $asset->getPath(),
            file_get_contents(dirname(__DIR__, 4).'/_data/assets/files/background.jpg'),
        );
        $templates = app(TemplateCaches::class);
        $templates->startTemplateCache(global: true);
        $result = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
        $templates->endTemplateCache('private-image', true, null, null, $result->url);

        expect($templates->getTemplateCache('private-image', true))->toBe($result->url);
        get($result->url)->assertOk();
        app(AssetTransformers::class)->preload([$asset], [['width' => 100]]);

        if ($all) {
            // The utility hides its built-in options during tests.
            $this->app->instance('env', 'local');
            expect(ClearCaches::clear(['transform-indexes']))->toBe(['transform-indexes']);
            $this->app->instance('env', 'testing');
        } else {
            app(AssetTransformers::class)->invalidate($asset);
        }

        $replacement = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
        get($replacement->url)->assertOk();
        get($result->url)->assertBadRequest();
        expect($templates->getTemplateCache('private-image', true))->toBeNull();
    })->with(['whole index' => true, 'one asset' => false]);

    it('forbids anonymous access', function (): void {
        $asset = AssetModel::factory()->create([
            'volumeId' => test()->volume->id,
            'folderId' => test()->folder->id,
            'filename' => 'transform-test.jpg',
            'kind' => 'image',
        ]);

        postJson(action([TransformController::class, 'generate']), [
            'assetId' => $asset->id,
            'handle' => '_100x100_crop_center-center_none',
        ])->assertForbidden();
    });

    it('generates named transforms with the selected transformer', function (): void {
        $driver = new class implements AssetTransformDriver
        {
            public ?AssetTransformRequest $request = null;

            public function definition(): AssetTransformDriverDefinition
            {
                return new AssetTransformDriverDefinition;
            }

            public function transform(AssetTransformRequest $request): AssetTransformResult
            {
                $this->request = $request;

                return new AssetTransformResult('/plugin/card.jpg', 'image/jpeg');
            }
        };
        app(AssetTransformers::class)->extend('controller-test', fn () => $driver);
        useAssetTransformer('controller-test');
        app(ImageTransforms::class)->saveTransform(new ImageTransform([
            'name' => 'Card',
            'handle' => 'controllerCard',
            'width' => 320,
        ]));
        $asset = AssetModel::factory()->createElement([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
            'filename' => 'named-transform.jpg',
            'kind' => 'image',
        ]);
        actingAs(User::findOne());

        postJson(action([TransformController::class, 'generate']), [
            'assetId' => $asset->id,
            'handle' => 'controllerCard',
        ])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson(['url' => '/plugin/card.jpg']);

        expect($driver->request?->transformer->name)->toBe('controller-test');
    });

    it('returns error for missing asset id', function (): void {
        actingAs(User::findOne());

        postJson(action([TransformController::class, 'generate']), [
            'handle' => '_100x100_crop_center-center_none',
        ])->assertBadRequest();
    });

    it('returns error for missing handle', function (): void {
        actingAs(User::findOne());

        $asset = AssetModel::factory()->create([
            'volumeId' => $this->volume->id,
            'folderId' => $this->folder->id,
        ]);

        postJson(action([TransformController::class, 'generate']), [
            'assetId' => $asset->id,
        ])->assertBadRequest();
    });
});
