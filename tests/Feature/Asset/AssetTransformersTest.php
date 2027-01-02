<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Contracts\PreloadsAssetTransforms;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformer;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Elements\Asset as AssetElement;
use CraftCms\Cms\Asset\Events\AfterGenerateTransform;
use CraftCms\Cms\Asset\Events\TransformGenerated;
use CraftCms\Cms\Asset\Events\TransformGenerating;
use CraftCms\Cms\Asset\Exceptions\AssetTransformDriverNotFoundException;
use CraftCms\Cms\Asset\Exceptions\InvalidAssetTransformException;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\CraftAssetTransformDriver;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\ImageTransformer;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

it('uses the volume’s transformer, then the configured default, then craft', function (): void {
    $volumeDriver = registerDriver('volume-driver');
    $defaultDriver = registerDriver('default-driver');
    putenv('CRAFT_TEST_ASSET_TRANSFORMER=volume-driver');
    $_SERVER['CRAFT_TEST_ASSET_TRANSFORMER'] = 'volume-driver';
    $transformers = app(AssetTransformers::class);

    try {
        $named = assetOnVolume('named-source', ['assetTransformer' => 'volume-driver']);
        $envSet = assetOnVolume('env-set-source', ['assetTransformer' => '$CRAFT_TEST_ASSET_TRANSFORMER']);
        $envUnset = assetOnVolume('env-unset-source', ['assetTransformer' => '$CRAFT_TEST_UNSET_ASSET_TRANSFORMER']);
        $unset = assetOnVolume('unset-source');

        expect($transformers->forVolume($unset->getVolume())->name)->toBe('craft');

        useAssetTransformer('default-driver');
        $transformers->transform($named, ['width' => 100]);

        expect($volumeDriver->request->asset)->toBe($named)
            ->and($volumeDriver->request->parameters['width'])->toBe(100)
            ->and($transformers->forVolume($envSet->getVolume())->name)->toBe('volume-driver')
            ->and($transformers->forVolume($envUnset->getVolume())->name)->toBe('default-driver')
            ->and($transformers->forVolume($unset->getVolume())->name)->toBe('default-driver')
            ->and($defaultDriver->request)->toBeNull();
    } finally {
        putenv('CRAFT_TEST_ASSET_TRANSFORMER');
        unset($_SERVER['CRAFT_TEST_ASSET_TRANSFORMER']);
    }
});

it('builds each transformer from its own entry, so two can share a driver', function (): void {
    $received = [];
    app(AssetTransformers::class)->extend('remote', function ($app, array $config) use (&$received): TestAssetTransformDriver {
        $received[] = $config;

        return new TestAssetTransformDriver;
    });
    defineAssetTransformer('remote', ['domain' => 'first.example.test']);
    defineAssetTransformer('remote-v2', ['driver' => 'remote', 'domain' => 'second.example.test']);
    $first = assetOnVolume('first-source', ['assetTransformer' => 'remote']);
    $second = assetOnVolume('second-source', ['assetTransformer' => 'remote-v2']);
    $transformers = app(AssetTransformers::class);

    expect($transformers->transformer('remote'))->not->toBe($transformers->transformer('remote-v2'))
        ->and($received)->toBe([
            ['driver' => 'remote', 'domain' => 'first.example.test'],
            ['driver' => 'remote', 'domain' => 'second.example.test'],
        ])
        ->and($transformers->forVolume($first->getVolume())->name)->toBe('remote')
        ->and($transformers->forVolume($second->getVolume())->name)->toBe('remote-v2');
});

it('reports and skips a transformer that can’t be built when listing definitions', function (): void {
    Exceptions::fake();
    app(AssetTransformers::class)->extend('imgix', fn ($app, array $config) => isset($config['domain'])
        ? new TestAssetTransformDriver
        : throw new InvalidAssetTransformException('The imgix driver needs a domain.'));
    defineAssetTransformer('imgix');
    defineAssetTransformer('remote');
    app(AssetTransformers::class)->extend('remote', fn () => new TestAssetTransformDriver);

    expect(array_keys(app(AssetTransformers::class)->definitions()))->toEqualCanonicalizing(['craft', 'remote']);
    Exceptions::assertReported(fn (InvalidAssetTransformException $e) => $e->getMessage() === 'The imgix driver needs a domain.');
});

it('builds the craft driver from its settings', function (): void {
    // has_urls only applies through a disk's deprecated asset_transformer key
    configureCraftTransformer(['outputDisk' => 'transforms', 'generateTransformsBeforePageLoad' => true, 'has_urls' => false]);
    $driver = app(AssetTransformers::class)->transformer('craft');

    expect($driver)->toBeInstanceOf(CraftAssetTransformDriver::class)
        ->and($driver->outputDisk)->toBe('transforms')
        ->and($driver->generateBeforePageLoad)->toBeTrue()
        ->and($driver->hasUrls)->toBeNull();
});

it('reserves the craft driver name', function (): void {
    expect(fn () => app(AssetTransformers::class)->extend('craft', fn () => new TestAssetTransformDriver))
        ->toThrow(InvalidArgumentException::class);
});

it('dispatches transform events around any driver', function (): void {
    $diskDriver = registerDriver('disk-driver');
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver']);
    $generated = [];
    Event::listen(TransformGenerating::class, function (TransformGenerating $event): void {
        if ($event->transform->width === 50) {
            $event->url = '/cdn/my image.png';
        }
    });
    Event::listen(TransformGenerated::class, function (TransformGenerated $event) use (&$generated): void {
        $generated[] = [$event->transform->width, $event->url];
    });

    $transformed = app(AssetTransformers::class)->transform($asset, ['width' => 100]);
    $overridden = app(AssetTransformers::class)->transform($asset, ['width' => 50]);

    expect($transformed->url)->toBe('/transforms/hero.webp')
        ->and($overridden->url)->toBe('/cdn/my%20image.png')
        ->and($overridden->mimeType)->toBe('image/jpeg')
        ->and($diskDriver->request->parameters['width'])->toBe(100)
        ->and($generated)->toBe([[100, '/transforms/hero.webp']]);
});

it('gives listener-provided transform URLs the transform’s dimensions and format', function (): void {
    registerDriver('disk-driver');
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver'], [
        'filename' => 'photo.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    Event::listen(TransformGenerating::class, function (TransformGenerating $event): void {
        $event->url = 'https://cdn.example.com/photo.jpg?w=100&fm=webp';
    });

    $result = app(AssetTransformers::class)->transform($asset, ['width' => 100, 'format' => 'webp']);

    expect($result->width)->toBe(100)
        ->and($result->height)->toBe(50)
        ->and($result->mimeType)->toBe('image/webp');
});

it('gives transform event listeners the driver’s named transform parameters without letting them change the result', function (): void {
    registerDriver('disk-driver', parameterRules: ['width' => ['integer']]);
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Card',
        'handle' => 'card',
        'width' => 400,
        'parameters' => ['disk-driver' => ['width' => 100]],
    ]));
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver'], [
        'filename' => 'photo.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $seen = [];
    Event::listen(TransformGenerating::class, function (TransformGenerating $event) use (&$seen): void {
        $seen = [$event->transform->handle, $event->transform->width];
        $event->transform->width = 50;
        $event->transform->format = 'png';
        $event->url = 'https://cdn.example.com/photo.jpg?w=100';
    });

    $result = app(AssetTransformers::class)->transform($asset, ['transform' => 'card']);

    expect($seen)->toBe(['card', 100])
        ->and($result->width)->toBe(100)
        ->and($result->height)->toBe(50)
        ->and($result->mimeType)->toBe('image/jpeg');
});

it('gives listener-provided transform URLs without a format the source file’s MIME type', function (): void {
    registerDriver('disk-driver');
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver'], ['filename' => 'brochure.pdf']);
    Event::listen(TransformGenerating::class, function (TransformGenerating $event): void {
        $event->url = 'https://cdn.example.com/brochure.png?page=1';
    });

    expect(app(AssetTransformers::class)->transform($asset, ['width' => 100])->mimeType)->toBe('application/pdf');
});

it('doesn’t let transform event listeners change named transforms', function (): void {
    registerDriver('disk-driver');
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Card',
        'handle' => 'card',
        'width' => 400,
    ]));
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver']);
    Event::listen(TransformGenerating::class, function (TransformGenerating $event): void {
        $event->transform->width = 50;
    });

    app(AssetTransformers::class)->transform($asset, ['transform' => 'card']);

    expect(app(ImageTransforms::class)->getTransformByHandle('card')->width)->toBe(400);
});

it('resolves asset reference tags with a transform to the transform’s URL', function (): void {
    registerDriver('disk-driver');
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Card',
        'handle' => 'card',
        'width' => 400,
    ]));
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver']);

    expect(Elements::parseRefs("<img src=\"{asset:$asset->id:transform:card||/original.jpg}\">"))
        ->toBe('<img src="/transforms/hero.webp">')
        ->and(Elements::parseRefs("{asset:$asset->id:transform:missing||/original.jpg}"))
        ->toBe('/original.jpg');
});

it('still dispatches the deprecated AfterGenerateTransform event to its listeners', function (): void {
    registerDriver('disk-driver');
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver']);
    $urls = [];
    Event::listen(function (AfterGenerateTransform $event) use (&$urls): void {
        $urls[] = $event->url;
    });
    Deprecator::shouldReceive('log')->once();

    app(AssetTransformers::class)->transform($asset, ['width' => 100]);

    expect($urls)->toBe(['/transforms/hero.webp']);
});

it('doesn’t dispatch the deprecated AfterGenerateTransform event for wildcard listeners', function (): void {
    registerDriver('disk-driver');
    $asset = assetOnVolume('transformer-source', ['assetTransformer' => 'disk-driver']);
    $dispatched = [];
    Event::listen('*', function (string $name) use (&$dispatched): void {
        $dispatched[] = $name;
    });
    Deprecator::shouldReceive('log')->never();

    app(AssetTransformers::class)->transform($asset, ['width' => 100]);

    expect($dispatched)->toContain(TransformGenerated::class)
        ->not->toContain(AfterGenerateTransform::class);
});

it('throws for invalid transformer config with debug mode on', function (string $value): void {
    config()->set('app.debug', true);
    defineAssetTransformer('unregistered', ['driver' => 'missing']);
    defineAssetTransformer('case-variant', ['driver' => 'CRAFT']);
    $volume = assetOnVolume('broken-source', ['handle' => 'broken', 'assetTransformer' => $value])->getVolume();
    Cms::config()->assets->defaultTransformer = $value;
    $default = assetOnVolume('default-source')->getVolume();

    expect(fn () => app(AssetTransformers::class)->forVolume($volume))
        ->toThrow(AssetTransformDriverNotFoundException::class, '[broken] volume')
        ->and(fn () => app(AssetTransformers::class)->forVolume($default))
        ->toThrow(AssetTransformDriverNotFoundException::class, 'assets defaultTransformer');
})->with([
    'an undefined transformer' => 'missing',
    'a transformer with an unregistered driver' => 'unregistered',
    'a transformer whose driver is a case variant of craft' => 'case-variant',
    'a name with no letters' => '-',
]);

it('logs invalid transformer config once and falls back to craft with debug mode off', function (): void {
    config()->set('app.debug', false);
    $volume = assetOnVolume('broken-source', ['handle' => 'broken', 'assetTransformer' => 'missing'])->getVolume();
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message): bool => str_contains($message, '[missing]') && str_contains($message, '[broken] volume'));
    $transformers = app(AssetTransformers::class);

    expect($transformers->forVolume($volume))->toEqual(new AssetTransformer('craft'))
        ->and($transformers->forVolume($volume))->toEqual(new AssetTransformer('craft'));
});

it('falls back to craft with debug mode off when a transformer can’t be built', function (): void {
    config()->set('app.debug', false);
    app(AssetTransformers::class)->extend('imgix', fn () => throw new InvalidAssetTransformException('The imgix driver needs a domain.'));
    defineAssetTransformer('imgix');
    $volume = assetOnVolume('imgix-source', ['handle' => 'imgix', 'assetTransformer' => 'imgix'])->getVolume();
    Log::shouldReceive('warning')
        ->once()
        ->withArgs(fn (string $message): bool => str_contains($message, 'needs a domain') && str_contains($message, '[imgix] volume'));

    expect(app(AssetTransformers::class)->forVolume($volume))->toEqual(new AssetTransformer('craft'));
});

it('still reads a disk’s deprecated asset_transformer key, with a deprecation warning', function (): void {
    // Only the driver is registered, as in beta.1, so there's no transformer with its name
    $imgix = new TestAssetTransformDriver;
    app(AssetTransformers::class)->extend('imgix', fn () => $imgix);
    config()->set('filesystems.disks.legacy', ['driver' => 'local', 'root' => storage_path('framework/testing/legacy'), 'asset_transformer' => 'imgix']);
    config()->set('filesystems.disks.legacy-child', ['driver' => 'scoped', 'disk' => 'legacy', 'prefix' => 'child']);
    config()->set('filesystems.disks.legacy-craft', ['driver' => 'local', 'root' => storage_path('framework/testing/legacy-craft'), 'asset_transformer' => [
        'driver' => 'craft',
        'output_disk' => 'transforms',
        'generate_transforms_before_page_load' => true,
        'has_urls' => true,
    ]]);
    $transformers = app(AssetTransformers::class);
    $scoped = Volume::factory()->create(['disk' => 'legacy-child']);
    $craft = Volume::factory()->create(['disk' => 'legacy-craft']);
    $chosen = Volume::factory()->create(['disk' => 'legacy', 'assetTransformer' => 'craft']);

    $scopedAsset = Asset::factory()->createElement(['volumeId' => $scoped->id]);
    $scopedTransformer = $transformers->forVolume($scopedAsset->getVolume());
    // Named transforms keep beta's driver-keyed parameters
    $transformers->transform($scopedAsset, new ImageTransform(['handle' => 'hero', 'width' => 100, 'parameters' => ['imgix' => ['q' => 50]]]));
    $craftTransformer = $transformers->forVolume(Asset::factory()->createElement(['volumeId' => $craft->id])->getVolume());
    $craftDriver = $transformers->transformer($craftTransformer->name);

    expect($transformers->transformer($scopedTransformer->name))->toBe($imgix)
        ->and($imgix->request?->parameters['q'] ?? null)->toBe(50)
        ->and($craftDriver)->toBeInstanceOf(CraftAssetTransformDriver::class)
        ->and($craftDriver->outputDisk)->toBe('transforms')
        ->and($craftDriver->generateBeforePageLoad)->toBeTrue()
        ->and($craftDriver->hasUrls)->toBeTrue()
        ->and($transformers->forVolume(Asset::factory()->createElement(['volumeId' => $chosen->id])->getVolume())->name)->toBe('craft')
        // beta's driver-name APIs still work
        ->and($scopedTransformer->driver)->toBe('imgix')
        ->and($scopedTransformer->settings)->toBe([])
        ->and($transformers->driver('imgix'))->toBe($imgix)
        ->and($transformers->driver())->toBeInstanceOf(CraftAssetTransformDriver::class)
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->toContain(
            'filesystems.disks.legacy-child.asset_transformer',
            'filesystems.disks.legacy-craft.asset_transformer',
            AssetTransformer::class.'::$driver',
            AssetTransformer::class.'::$settings',
            AssetTransformers::class.'::driver',
        );
});

it('keeps getUrl transform arguments with a deprecation warning', function (): void {
    $driver = registerDriver('remote');
    useAssetTransformer('remote');
    $asset = Asset::factory()->createElement();

    $url = $asset->getUrl(['width' => 320]);
    $deprecation = collect(Deprecator::getRequestLogs())->firstWhere('key', 'Asset::getUrl($transform)');

    expect($url)->toBe('/transforms/hero.webp')
        ->and($driver->request->transformer->name)->toBe('remote')
        ->and($driver->request->parameters)->toBe(['width' => 320])
        ->and($deprecation?->message)->toBe('Passing transform arguments to `Asset::getUrl()` is deprecated. Use `Asset::transform()->url` instead.');
});

it('returns the source values for assets the transformer can’t transform', function (): void {
    Exceptions::fake();
    config()->set('filesystems.disks.uploads', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-transformers'),
        'url' => 'https://example.test/uploads',
    ]);
    $volume = Volume::factory()->create(['disk' => 'uploads', 'hasUrls' => true]);
    $asset = Asset::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolder::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'clip.mp4',
        'kind' => 'video',
        'width' => 1920,
        'height' => 1080,
    ]);
    $transform = ['width' => 320, 'format' => 'webp'];

    expect($asset->getUrl($transform))->toBe('https://example.test/uploads/clip.mp4')
        ->and($asset->getWidth($transform))->toBe(1920)
        ->and($asset->getHeight($transform))->toBe(1080)
        ->and($asset->getFormat($transform))->toBe('mp4')
        ->and($asset->getMimeType($transform))->toBe($asset->getMimeType())
        ->and(fn () => $asset->transform($transform))->toThrow(NotSupportedException::class);

    Exceptions::assertNothingReported();
});

it('lets the Craft driver control immediate generation', function (): void {
    $immediateValues = [];
    $imageTransformer = Mockery::mock(ImageTransformer::class);
    $imageTransformer->shouldReceive('getTransformUrl')
        ->times(5)
        ->andReturnUsing(function (mixed $asset, mixed $transform, bool $immediately) use (&$immediateValues): string {
            $immediateValues[] = $immediately;

            return '/transforms/hero.webp';
        });
    $asset = Asset::factory()->createElement([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $deferred = new CraftAssetTransformDriver($imageTransformer);
    $immediate = new CraftAssetTransformDriver($imageTransformer, generateBeforePageLoad: true);
    $request = fn (?bool $immediately = null) => new AssetTransformRequest(
        $asset,
        new AssetTransformer('craft'),
        ['width' => 320],
        immediately: $immediately,
    );

    $deferred->transform($request());
    $immediate->transform($request());
    $immediate->transform($request(false));
    $deferred->transform($request(true));
    $deferred->transform($request());

    expect($immediateValues)->toBe([false, true, false, true, false]);
});

it('passes immediate generation requests to drivers', function (): void {
    $driver = registerDriver('remote');
    useAssetTransformer('remote');
    $asset = Asset::factory()->createElement();
    $immediately = function (callable $transform) use ($driver): ?bool {
        $transform();

        return $driver->request->immediately;
    };

    expect($immediately(fn () => $asset->transform(['width' => 320])))->toBeNull()
        ->and($immediately(fn () => app(AssetTransformers::class)->withImmediateTransforms(
            fn () => $asset->transform(['width' => 320]),
        )))->toBeTrue()
        ->and($immediately(fn () => Context::scope(
            fn () => $asset->transform(['width' => 320]),
            hidden: [AssetTransformers::IMMEDIATE_TRANSFORMS_CONTEXT => false],
        )))->toBeFalse();
});

it('uses driver-specific named parameters', function (): void {
    $first = registerDriver('first', parameterRules: ['blur' => ['integer']]);
    $second = registerDriver('second', parameterRules: ['sharpen' => ['integer']]);
    $transform = new ImageTransform([
        'name' => 'Hero',
        'handle' => 'hero',
        'width' => 1200,
        'parameters' => [
            'first' => ['blur' => 8],
            'second' => ['sharpen' => 4],
        ],
    ]);
    app(ImageTransforms::class)->saveTransform($transform);
    $firstAsset = assetOnVolume('first-source', ['assetTransformer' => 'first']);
    $secondAsset = assetOnVolume('second-source', ['assetTransformer' => 'second']);

    app(AssetTransformers::class)->transform($firstAsset, ['transform' => 'hero']);
    app(AssetTransformers::class)->transform($secondAsset, ['transform' => 'hero']);

    expect($first->request->parameters)->toMatchArray(['width' => 1200, 'blur' => 8])
        ->and($first->request->parameters)->not->toHaveKey('sharpen')
        ->and($second->request->parameters)->toMatchArray(['width' => 1200, 'sharpen' => 4])
        ->and($second->request->parameters)->not->toHaveKey('blur');
});

it('passes undeclared parameters without validating them', function (): void {
    $driver = registerDriver('remote', parameterRules: ['blur' => ['integer']]);
    useAssetTransformer('remote');

    app(AssetTransformers::class)->transform(Asset::factory()->createElement(), [
        'unknown' => 'passed-through',
        'blur' => 5,
    ]);

    expect($driver->request->parameters)->toBe([
        'blur' => 5,
        'unknown' => 'passed-through',
    ]);
});

it('uses driver rules in place of conflicting core rules', function (): void {
    $driver = registerDriver('remote', parameterRules: [
        'quality' => [Rule::in([...range(1, 100), 'high', 'medium-high', 'medium-low', 'low'])],
    ]);
    useAssetTransformer('remote');
    $asset = Asset::factory()->createElement();

    app(AssetTransformers::class)->transform($asset, ['quality' => 'high']);

    expect($driver->request->parameters['quality'])->toBe('high')
        ->and(fn () => app(AssetTransformers::class)->transform(
            $asset,
            ['quality' => 'maximum'],
        ))->toThrow(InvalidAssetTransformException::class);
});

it('passes complex custom parameters through without serializing or reusing them', function (): void {
    $driver = registerDriver('remote');
    useAssetTransformer('remote');
    $asset = Asset::factory()->createElement();
    $transformers = app(AssetTransformers::class);
    $first = fn () => 'first';
    $second = fn () => 'second';

    $transformers->transform($asset, ['callback' => $first]);
    expect($driver->request->parameters['callback'])->toBe($first);

    $transformers->transform($asset, ['callback' => $second]);
    expect($driver->request->parameters['callback'])->toBe($second);
});

it('reuses validated Craft transform definitions across assets', function (): void {
    $transformers = app(AssetTransformers::class);
    $assets = [Asset::factory()->createElement(), Asset::factory()->createElement()];
    $driver = Mockery::mock(CraftAssetTransformDriver::class);
    $driver->shouldReceive('definition')->once()->andReturn(new AssetTransformDriverDefinition);
    $driver->shouldReceive('transform')->twice()->andReturn(new AssetTransformResult('/thumbnail.jpg', 'image/jpeg'));
    $transformers->extend('mock-craft', fn () => $driver);
    useAssetTransformer('mock-craft');

    $transformers->transform($assets[0], ['width' => 24, 'height' => 24, 'mode' => 'crop']);
    $transformers->transform($assets[1], ['mode' => 'crop', 'height' => 24, 'width' => 24]);
});

it('validates each normalized definition once across preloading and rendering', function (): void {
    $driver = new TestPreloadingAssetTransformDriver;
    registerDriver('remote', driver: $driver);
    useAssetTransformer('remote');
    $assets = [Asset::factory()->createElement(), Asset::factory()->createElement()];
    $transformers = app(AssetTransformers::class);
    $validator = Validator::getFacadeRoot();
    Validator::shouldReceive('make')->twice()->andReturnUsing($validator->make(...));

    $transformers->preload($assets, [['width' => 100], '2x']);

    foreach ($assets as $asset) {
        $transformers->transform($asset, ['width' => 100]);
        $transformers->transform($asset, ['width' => 200]);
    }

    expect($driver->requests)->toHaveCount(4)
        ->and($driver->request->parameters)->toBe(['width' => 200]);
});

it('revalidates definitions after replacing a driver', function (): void {
    registerDriver('remote');
    useAssetTransformer('remote');
    $asset = Asset::factory()->createElement();
    $transformers = app(AssetTransformers::class);
    $validator = Validator::getFacadeRoot();
    Validator::shouldReceive('make')->times(2)->andReturnUsing($validator->make(...));

    $transformers->transform($asset, ['width' => 100]);
    $transformers->transform($asset, ['width' => 100]);

    $transformers->forgetTransformers()->extend('remote', fn () => new TestAssetTransformDriver(
        new AssetTransformDriverDefinition(parameterRules: ['width' => ['integer', 'max:50']]),
    ));

    expect(fn () => $transformers->transform($asset, ['width' => 100]))
        ->toThrow(InvalidAssetTransformException::class);
});

it('preserves parameter rules declared by a custom Craft driver definition', function (): void {
    $driver = new class(new ImageTransformer) extends CraftAssetTransformDriver
    {
        public function definition(): AssetTransformDriverDefinition
        {
            return new AssetTransformDriverDefinition(parameterRules: [
                'width' => [Rule::in(['auto'])],
            ]);
        }
    };
    $transformers = app(AssetTransformers::class);
    $transformers->extend('custom-craft', fn () => $driver);
    defineAssetTransformer('custom-craft');

    expect($transformers->validateParameters('custom-craft', ['width' => 'auto']))
        ->toBe(['width' => 'auto'])
        ->and(fn () => $transformers->validateParameters('custom-craft', ['width' => 24]))
        ->toThrow(InvalidAssetTransformException::class);
});

it('rejects invalid parameters', function (): void {
    registerDriver('remote');
    useAssetTransformer('remote');

    expect(fn () => app(AssetTransformers::class)->transform(
        Asset::factory()->createElement(),
        ['width' => 0],
    ))->toThrow(InvalidAssetTransformException::class);
});

it('preloads requests grouped by driver', function (bool $perAsset): void {
    $firstDriver = new TestPreloadingAssetTransformDriver;
    $secondDriver = new TestPreloadingAssetTransformDriver;
    registerDriver('first', driver: $firstDriver);
    registerDriver('second', driver: $secondDriver);
    $assets = collect(['first', 'second'])->map(fn (string $driver) => assetOnVolume("{$driver}-transformer-source", [
        'assetTransformer' => $driver,
    ], [
        'filename' => 'source.jpg',
        'kind' => 'image',
        'width' => $driver === 'first' ? 320 : 640,
        'height' => 200,
    ]))->all();

    app(AssetTransformers::class)->preload($assets, $perAsset
        ? fn (AssetElement $asset): array => [['width' => $asset->getWidth()]]
        : [['width' => 320]]);

    expect($firstDriver->requests)->toHaveCount(1)
        ->and($firstDriver->requests[0]->asset)->toBe($assets[0])
        ->and($firstDriver->requests[0]->transformer->name)->toBe('first')
        ->and($firstDriver->requests[0]->parameters)->toBe(['width' => 320])
        ->and($secondDriver->requests)->toHaveCount(1)
        ->and($secondDriver->requests[0]->asset)->toBe($assets[1])
        ->and($secondDriver->requests[0]->transformer->name)->toBe('second')
        ->and($secondDriver->requests[0]->parameters)->toBe(['width' => $perAsset ? 640 : 320]);
})->with(['shared definitions' => false, 'asset-specific definitions' => true]);

it('preloads withTransforms criteria for eager-loaded assets', function (): void {
    $driver = new TestPreloadingAssetTransformDriver;
    registerDriver('remote', driver: $driver);
    useAssetTransformer('remote');
    $photos = collect(range(1, 2))->map(fn () => Asset::factory()->createElement([
        'kind' => 'image',
        'width' => 320,
        'height' => 200,
    ]));
    $userIds = $photos->map(fn (AssetElement $photo) => User::factory()->create(['photoId' => $photo->id])->id);

    UserElement::find()
        ->id($userIds->all())
        ->with([['photo', ['withTransforms' => [['width' => 100]]]]])
        ->all();

    expect(collect($driver->requests)->map(fn (AssetTransformRequest $request) => $request->asset->id)->all())
        ->toEqualCanonicalizing($photos->pluck('id')->all())
        ->and($driver->requests[0]->parameters)->toBe(['width' => 100]);
});

/**
 * @param  array<string, mixed>  $volumeAttributes
 * @param  array<string, mixed>  $assetAttributes
 */
function assetOnVolume(string $disk, array $volumeAttributes = [], array $assetAttributes = []): AssetElement
{
    config()->set("filesystems.disks.{$disk}", [
        'driver' => 'local',
        'root' => storage_path("framework/testing/{$disk}"),
    ]);
    $volume = Volume::factory()->create(['disk' => $disk, ...$volumeAttributes]);
    app(Volumes::class)->reset();

    return Asset::factory()->createElement(['volumeId' => $volume->id, ...$assetAttributes]);
}

/** @param array<string, non-empty-list<string|Stringable>> $parameterRules */
function registerDriver(
    string $name,
    array $parameterRules = [],
    ?TestAssetTransformDriver $driver = null,
): TestAssetTransformDriver {
    $driver ??= new TestAssetTransformDriver(new AssetTransformDriverDefinition($parameterRules));
    app(AssetTransformers::class)->extend($name, fn () => $driver);
    defineAssetTransformer($name);

    return $driver;
}

class TestAssetTransformDriver implements AssetTransformDriver
{
    public ?AssetTransformRequest $request = null;

    public function __construct(
        private readonly ?AssetTransformDriverDefinition $driverDefinition = null,
    ) {}

    public function definition(): AssetTransformDriverDefinition
    {
        return $this->driverDefinition ?? new AssetTransformDriverDefinition;
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        $this->request = $request;

        return new AssetTransformResult('/transforms/hero.webp', 'image/webp');
    }
}

class TestPreloadingAssetTransformDriver extends TestAssetTransformDriver implements PreloadsAssetTransforms
{
    /** @var list<AssetTransformRequest> */
    public array $requests = [];

    public function preloadAssetTransforms(array $requests): void
    {
        $this->requests = $requests;
    }
}
