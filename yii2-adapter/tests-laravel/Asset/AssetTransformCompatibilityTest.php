<?php

declare(strict_types=1);

use craft\base\Event;
use craft\base\imagetransforms\EagerImageTransformerInterface as LegacyEagerImageTransformerInterface;
use craft\base\imagetransforms\ImageTransformerInterface as LegacyImageTransformerInterface;
use craft\elements\Asset as LegacyAsset;
use craft\events\DefineAssetUrlEvent;
use craft\events\GenerateTransformEvent;
use craft\events\ImageTransformerOperationEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\imagetransforms\ImageTransformer as LegacyCraftImageTransformer;
use craft\models\ImageTransform as LegacyImageTransform;
use craft\services\ImageTransforms as LegacyImageTransforms;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Data\Volume as VolumeData;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Events\AssetUrlResolving;
use CraftCms\Cms\Asset\Events\TransformGenerating;
use CraftCms\Cms\Asset\Exceptions\AssetTransformFailedException;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Asset\Models\VolumeFolder;
use CraftCms\Cms\Asset\Volumes;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Data\ImageTransformIndex;
use CraftCms\Cms\Image\Events\AssetTransformsInvalidating;
use CraftCms\Cms\Image\Events\DeletingTransformedImage;
use CraftCms\Cms\Image\Events\ImageTransforming;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Yii2Adapter\Asset\ImageTransformers;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    $this->driver = $driver = new CompatibilityAssetTransformDriver();
    app(AssetTransformers::class)->extend('compatibility-test', fn(): CompatibilityAssetTransformDriver => $driver);
    // The default transformer stands in for `craft` without the volume choosing a transformer, which would take
    // precedence over legacy transformers.
    app(AssetTransformers::class)->extend('compatibility-default', fn(): CompatibilityAssetTransformDriver => $driver);
    Cms::config()->assets
        ->addTransformer('compatibility-test', ['driver' => 'compatibility-test'])
        ->addTransformer('compatibility-default', ['driver' => 'compatibility-default'])
        ->defaultTransformer('compatibility-default');
    $this->asset = function(array $attributes = []): LegacyAsset {
        $model = AssetModel::factory()->create([
            ...$attributes,
            'id' => Element::factory()->set('type', LegacyAsset::class),
        ]);

        return LegacyAsset::find()->id($model->id)->one();
    };
});

it('provides mutable transform state and transformed copies', function(): void {
    $asset = ($this->asset)([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);

    expect($asset->setTransform(['width' => 320]))->toBe($asset)
        ->and($asset->getUrl())->toBe('/transforms/320x160.webp')
        ->and($asset->getWidth())->toBe(320)
        ->and($asset->getHeight())->toBe(160)
        ->and($asset->getMimeType())->toBe('image/webp')
        ->and((string) $asset->getImg())->toContain('src="/transforms/320x160.webp"')
        ->and($asset->getSrcset(['1x']))->toBe('/transforms/320x160.webp')
        ->and((string) $asset)->toBe('/transforms/320x160.webp');

    $copy = $asset->copyWithTransform(['width' => 640]);

    expect($copy)->not->toBe($asset)
        ->and($copy->getUrl())->toBe('/transforms/640x320.webp')
        ->and($asset->getUrl())->toBe('/transforms/320x160.webp');
});

it('applies setTransform() to the URL of native assets', function(): void {
    $model = AssetModel::factory()->create([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
        'id' => Element::factory()->set('type', Asset::class),
    ]);
    $asset = Asset::find()->id($model->id)->one();
    $other = Asset::find()->id($model->id)->one();

    expect($asset)->not->toBeInstanceOf(LegacyAsset::class);

    $html = app(TemplateManager::class)->renderString(
        '{% do asset.setTransform({ width: 320 }) %}{{ asset.url }}',
        ['asset' => $asset],
    );

    expect($html)->toBe('/transforms/320x160.webp')
        ->and($other->getUrl())->toBeNull()
        ->and($asset->setTransform(null))->toBe($asset)
        ->and($asset->getUrl())->toBeNull();
});

it('sizes srcset URLs from the transform set with setTransform() on native assets', function(): void {
    $model = AssetModel::factory()->create([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
        'id' => Element::factory()->set('type', Asset::class),
    ]);
    $asset = Asset::find()->id($model->id)->one();

    $html = app(TemplateManager::class)->renderString(
        '{% do asset.setTransform({ width: 320, height: 100 }) %}{{ asset.getSrcset(["1x", "2x", "480w"]) }}',
        ['asset' => $asset],
    );

    expect($html)->toBe('/transforms/320x100.webp, /transforms/640x200.webp 2x, /transforms/480x150.webp 480w')
        ->and($asset->getSrcset(['2x'], ['width' => 100]))->toBe('/transforms/200x100.webp 2x');
});

it('provides named transform magic properties', function(): void {
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Card',
        'handle' => 'card',
        'width' => 400,
        'height' => 200,
    ]));
    $asset = ($this->asset)();

    expect(isset($asset->card))->toBeTrue()
        ->and($asset->card)->toBeInstanceOf($asset::class)
        ->and($asset->card->getUrl())->toBe('/transforms/400x200.webp')
        ->and($asset->{'transform:card'}->getUrl())->toBe('/transforms/400x200.webp');
});

it('reports Craft’s transformer class on transform index rows', function(): void {
    $index = new ImageTransformIndex();

    expect($index->transformer)->toBe(LegacyCraftImageTransformer::class);
});

it('eager-loads built-in transform indexes for Craft 5 asset rows', function(): void {
    $asset = ($this->asset)(['filename' => 'rows.jpg']);
    $transformer = new LegacyCraftImageTransformer();
    $index = $transformer->getTransformIndex($asset, ['width' => 320]);
    DB::table(Table::ASSETS)->where('id', $asset->id)->update(['dateModified' => now()->utc()->addMinute()->toDateTimeString()]);

    $transformer->eagerLoadTransforms([$index->getTransform()], [['id' => $asset->id]]);

    expect(DB::table(Table::IMAGETRANSFORMINDEX)->where('id', $index->id)->exists())->toBeFalse();
});

it('returns legacy models from named transform getters', function(): void {
    app(ImageTransforms::class)->saveTransform(new ImageTransform([
        'name' => 'Legacy Card',
        'handle' => 'legacyCard',
        'width' => 400,
    ]));
    $service = Craft::$app->getImageTransforms();
    $transform = $service->getTransformByHandle('legacyCard');

    expect($transform)->toBeInstanceOf(LegacyImageTransform::class)
        ->and($service->getTransformById($transform->id))->toBeInstanceOf(LegacyImageTransform::class)
        ->and($service->getTransformByUid($transform->uid))->toBeInstanceOf(LegacyImageTransform::class)
        ->and($service->getAllTransforms())->each->toBeInstanceOf(LegacyImageTransform::class);
});

it('preloads registered legacy eager transformers through adapter drivers', function(): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = RegisteredLegacyEagerImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(RegisteredLegacyEagerImageTransformer::class);

    try {
        Craft::$app->getImageTransforms()->eagerLoadTransforms([$asset], [$transform]);
        $transformer = Craft::$app->getImageTransforms()->getImageTransformer(RegisteredLegacyEagerImageTransformer::class);

        expect($transformer->assets)->toBe([$asset])
            ->and($transformer->transforms)->toHaveCount(1)
            ->and($transformer->transforms[0])->toBeInstanceOf(LegacyImageTransform::class)
            ->and($transformer->transforms[0]->width)->toBe(320);
    } finally {
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
});

it('preserves legacy URL event order and handled null semantics', function(): void {
    $asset = ($this->asset)();
    $events = [];
    $payload = null;
    $definedPayload = null;
    $before = function(DefineAssetUrlEvent $event) use (&$events, &$payload): void {
        $events[] = 'before';
        $payload = [$event->asset, $event->sender, $event->transform];
        $event->url = null;
    };
    $after = function(DefineAssetUrlEvent $event) use (&$events, &$definedPayload): void {
        $events[] = 'after';
        $definedPayload = [$event->asset, $event->sender, $event->transform, $event->url];
        $event->url = null;
        $event->handled = true;
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_DEFINE_URL, $before);
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_DEFINE_URL, $after);

    try {
        expect($asset->getUrl(['width' => 320]))->toBeNull()
            ->and($events)->toBe(['before', 'after'])
            ->and($payload)->toBe([$asset, $asset, ['width' => 320]])
            ->and($definedPayload)->toBe([$asset, $asset, ['width' => 320], '/transforms/320x160.webp']);
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_DEFINE_URL, $before);
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_DEFINE_URL, $after);
    }
});

it('accepts the legacy immediate URL argument', function(): void {
    Craft::$app->getConfig()->getGeneral()->generateTransformsBeforePageLoad = true;
    $asset = ($this->asset)();

    expect($asset->getUrl(['width' => 320], false))->toBe('/transforms/320x160.webp')
        ->and($asset->getUrl(['width' => 320], true))->toBe('/transforms/320x160.webp');
});

it('reports legacy URL failures and returns null', function(): void {
    Exceptions::fake();
    app(AssetTransformers::class)->forgetTransformers()->extend('compatibility-default', fn(): FailingCompatibilityAssetTransformDriver => new FailingCompatibilityAssetTransformDriver());
    $asset = ($this->asset)();

    expect($asset->getUrl(['width' => 320]))->toBeNull();
    Exceptions::assertReported(AssetTransformFailedException::class);
});

it('returns the source URL for assets the transformer can’t transform', function(): void {
    Exceptions::fake();
    app(AssetTransformers::class)->forgetTransformers()->extend('compatibility-default', fn(): UnsupportedCompatibilityAssetTransformDriver => new UnsupportedCompatibilityAssetTransformDriver());
    config()->set('filesystems.disks.uploads', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-transform-compatibility'),
        'url' => 'https://example.test/uploads',
    ]);
    $volume = Volume::factory()->create(['disk' => 'uploads', 'hasUrls' => true]);
    $attributes = [
        'volumeId' => $volume->id,
        'folderId' => VolumeFolder::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'clip.mp4',
        'kind' => 'video',
    ];
    $native = Asset::find()->id(AssetModel::factory()->create([
        ...$attributes,
        'id' => Element::factory()->set('type', Asset::class),
    ])->id)->one();
    $legacy = ($this->asset)($attributes);

    $html = app(TemplateManager::class)->renderString(
        '{% do native.setTransform({ width: 320 }) %}{% do legacy.setTransform({ width: 320 }) %}{{ native.url }} {{ legacy.url }}',
        ['native' => $native, 'legacy' => $legacy],
    );

    expect($html)->toBe('https://example.test/uploads/clip.mp4 https://example.test/uploads/clip.mp4');
    Exceptions::assertNothingReported();
});

it('transforms legacy assets with an applied transform through the craft driver', function(): void {
    Cms::config()->assets->defaultTransformer(null);
    app(AssetTransformers::class)->forgetTransformers();
    config()->set('filesystems.disks.uploads', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/asset-transform-compatibility'),
    ]);
    $volume = Volume::factory()->create(['disk' => 'uploads']);
    $asset = ($this->asset)([
        'volumeId' => $volume->id,
        'folderId' => VolumeFolder::factory()->create(['volumeId' => $volume->id])->id,
        'filename' => 'source.jpg',
        'kind' => 'image',
        'width' => 960,
        'height' => 640,
    ]);
    $asset->getVolume()->sourceDisk()->put(
        $asset->getPath(),
        file_get_contents(dirname(__DIR__, 3) . '/tests/_data/assets/files/background.jpg'),
    );

    $asset->setTransform(['width' => 100]);

    expect($asset->getUrl())->toBeString()
        ->and($asset->getWidth())->toBe(100)
        ->and($asset->getHeight())->toBe(67);

    $asset->setTransform(['width' => 200]);

    expect($asset->getWidth())->toBe(200);

    Storage::disk('uploads')->deleteDirectory('');
});

it('routes registered legacy image transformers through adapter drivers', function(): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = RegisteredLegacyImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    $asset = ($this->asset)([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $transform = [
        'width' => 320,
        'transformer' => RegisteredLegacyImageTransformer::class,
    ];
    $generatedUrl = null;
    $after = function(GenerateTransformEvent $event) use (&$generatedUrl): void {
        $generatedUrl = $event->url;
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_AFTER_GENERATE_TRANSFORM, $after);

    try {
        expect($asset->getUrl($transform, false))->toBe('/legacy/320%20image.jpg');

        $transformer = Craft::$app->getImageTransforms()->getImageTransformer(RegisteredLegacyImageTransformer::class);

        expect($transformer->asset)->toBe($asset)
            ->and($transformer->transform)->toBeInstanceOf(ImageTransform::class)
            ->and($transformer->transform->width)->toBe(320)
            ->and($transformer->immediately)->toBeFalse()
            ->and($generatedUrl)->toBe('/legacy/320%20image.jpg');

        app(AssetTransformers::class)->withImmediateTransforms(fn() => $asset->getUrl($transform));

        expect($transformer->immediately)->toBeTrue();
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_AFTER_GENERATE_TRANSFORM, $after);
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
});

it('selects the volume’s or disk’s transformer before the legacy transformer candidate', function(?string $volumeTransformer, ?string $diskTransformer = null): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = RegisteredLegacyImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    config()->set('filesystems.disks.legacy-precedence-source', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/legacy-precedence-source'),
        ...($diskTransformer !== null ? ['asset_transformer' => $diskTransformer] : []),
    ]);
    $volume = Volume::factory()->create([
        'disk' => 'legacy-precedence-source',
        'assetTransformer' => $volumeTransformer,
    ]);
    $folder = VolumeFolder::factory()->create(['volumeId' => $volume->id]);
    $asset = ($this->asset)([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
    ]);
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(RegisteredLegacyImageTransformer::class);

    try {
        expect($asset->getUrl($transform))->toBe('/transforms/320x160.webp')
            ->and($this->driver->request)->not->toBeNull()
            ->and(Craft::$app->getImageTransforms()->getImageTransformer(RegisteredLegacyImageTransformer::class)->asset)->toBeNull();
    } finally {
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
})->with([
    'another driver' => 'compatibility-test',
    'the default driver, named explicitly' => 'compatibility-default',
    'a disk’s deprecated asset_transformer key' => [null, 'compatibility-test'],
]);

it('does not use the legacy selector for typed transform calls', function(): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = RegisteredLegacyImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(RegisteredLegacyImageTransformer::class);

    try {
        expect($asset->transform($transform)->url)->toBe('/transforms/320x160.webp')
            ->and(app(AssetTransformers::class)->transform($asset, $transform)->url)->toBe('/transforms/320x160.webp')
            ->and(Craft::$app->getImageTransforms()->getImageTransformer(RegisteredLegacyImageTransformer::class)->asset)->toBeNull();
    } finally {
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
});

it('does not use the legacy selector for typed calls from URL listeners', function(): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = RegisteredLegacyImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(RegisteredLegacyImageTransformer::class);
    $typedUrl = null;
    EventFacade::listen(AssetUrlResolving::class, function(AssetUrlResolving $event) use ($transform, &$typedUrl): void {
        $typedUrl = $event->asset->transform($transform)->url;
        $event->url = '/resolved.jpg';
        $event->handled = true;
    });

    try {
        expect($asset->getUrl($transform))->toBe('/resolved.jpg')
            ->and($typedUrl)->toBe('/transforms/320x160.webp')
            ->and(Craft::$app->getImageTransforms()->getImageTransformer(RegisteredLegacyImageTransformer::class)->asset)->toBeNull();
    } finally {
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
});

it('lazily bridges a selected legacy transformer that was not registered', function(bool $cancel): void {
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(UnregisteredLegacyImageTransformer::class);

    expect($asset->getUrl($transform))->toBe('/legacy/320%20image.jpg');
    if ($cancel) {
        EventFacade::listen(AssetTransformsInvalidating::class, function(AssetTransformsInvalidating $event): void {
            $event->isValid = false;
        });
    }
    app(AssetTransformers::class)->invalidate($asset);

    expect(app(ImageTransformers::class)->types())->toContain(UnregisteredLegacyImageTransformer::class)
        ->and($this->driver->request)->toBeNull()
        ->and(Craft::$app->getImageTransforms()->getImageTransformer(UnregisteredLegacyImageTransformer::class)->asset)->toBe($asset)
        ->and(Craft::$app->getImageTransforms()->getImageTransformer(UnregisteredLegacyImageTransformer::class)->invalidatedAsset)->toBe($cancel ? null : $asset);
})->with(['invalidation allowed' => [false], 'invalidation canceled' => [true]]);

it('triggers legacy generate transform events for asset transform drivers', function(): void {
    $asset = ($this->asset)([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $generated = [];
    $before = function(GenerateTransformEvent $event): void {
        if ($event->transform->width === 100) {
            $event->url = '/legacy/event.jpg';
        }
    };
    $after = function(GenerateTransformEvent $event) use (&$generated): void {
        $generated[] = [$event->transform->width, $event->url];
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_AFTER_GENERATE_TRANSFORM, $after);

    try {
        expect($asset->transform(['width' => 320])->url)->toBe('/transforms/320x160.webp')
            ->and($asset->transform(['width' => 100])->url)->toBe('/legacy/event.jpg')
            ->and($generated)->toBe([[320, '/transforms/320x160.webp']]);
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_AFTER_GENERATE_TRANSFORM, $after);
    }
});

it('passes inline transform parameters to legacy generate transform handlers', function(): void {
    $asset = ($this->asset)([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $zones = [];
    $before = function(GenerateTransformEvent $event) use (&$zones): void {
        $zones[] = $event->transform->getParameters()['zone'] ?? null;
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);

    try {
        $asset->transform(['width' => 320, 'zone' => 'eu']);

        expect($zones)->toBe(['eu']);
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
    }
});

it('only triggers legacy generate transform events for image files', function(): void {
    $asset = ($this->asset)([
        'filename' => 'document.pdf',
        'kind' => 'pdf',
    ]);
    $legacy = 0;
    $core = 0;
    $before = function() use (&$legacy): void {
        $legacy++;
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
    EventFacade::listen(TransformGenerating::class, function() use (&$core): void {
        $core++;
    });

    try {
        $asset->transform(['width' => 320]);

        expect($core)->toBe(1)
            ->and($legacy)->toBe(0);
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
    }
});

it('only triggers legacy generate transform events for GIFs on site requests when transformGifs allows it', function(): void {
    Cms::config()->images->transformGifs = false;
    $asset = ($this->asset)([
        'filename' => 'animation.gif',
        'width' => 800,
        'height' => 400,
    ]);
    $legacy = 0;
    $before = function() use (&$legacy): void {
        $legacy++;
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);

    try {
        request()->attributes->set('isCpRequest', false);
        $asset->transform(['width' => 320]);
        $siteRequestCount = $legacy;

        request()->attributes->set('isCpRequest', true);
        $asset->transform(['width' => 320]);

        expect($siteRequestCount)->toBe(0)
            ->and($legacy)->toBe(1);
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
        Cms::config()->images->transformGifs = true;
        request()->attributes->remove('isCpRequest');
    }
});

it('honors before-generate URLs before invoking a legacy transformer', function(): void {
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(UnregisteredLegacyImageTransformer::class);
    $before = function(GenerateTransformEvent $event): void {
        $event->url = '/legacy/event.jpg';
    };
    Event::on(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);

    try {
        expect($asset->getUrl($transform))->toBe('/legacy/event.jpg')
            ->and($this->driver->request)->toBeNull();
    } finally {
        Event::off(LegacyAsset::class, LegacyAsset::EVENT_BEFORE_GENERATE_TRANSFORM, $before);
    }
});

it('resolves listener URLs for assets with an applied transform', function(): void {
    $asset = ($this->asset)([
        'filename' => 'source.jpg',
        'width' => 800,
        'height' => 400,
    ]);
    $calls = 0;
    EventFacade::listen(TransformGenerating::class, function(TransformGenerating $event) use (&$calls): void {
        if (++$calls > 10) {
            throw new RuntimeException('The listener was called recursively.');
        }

        $event->url = 'https://cdn.test/source.jpg?w=100';
    });

    $asset->setTransform(['width' => 100]);

    expect($asset->getUrl())->toBe('https://cdn.test/source.jpg?w=100')
        ->and($asset->getWidth())->toBe(100)
        ->and($asset->getHeight())->toBe(50);
});

it('keeps unexpected legacy transformer exceptions observable', function(): void {
    Event::on(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS, function(RegisterComponentTypesEvent $event): void {
        $event->types[] = ThrowingLegacyImageTransformer::class;
    });
    LegacyImageTransforms::finalizeRegistrationEvents();
    $asset = ($this->asset)();
    $transform = new LegacyImageTransform(['width' => 320]);
    $transform->setTransformer(ThrowingLegacyImageTransformer::class);

    try {
        expect(fn() => $asset->getUrl($transform))->toThrow(RuntimeException::class, 'Unexpected legacy failure');
    } finally {
        Event::off(LegacyImageTransforms::class, LegacyImageTransforms::EVENT_REGISTER_IMAGE_TRANSFORMERS);
    }
});

it('bridges mutable built-in transform event payloads', function(): void {
    $asset = ($this->asset)(['filename' => 'event.jpg']);
    $index = new ImageTransformIndex([
        'assetId' => $asset->id,
        'filename' => 'event.jpg',
        'transformString' => '_320x_auto',
    ]);
    $transform = new ImageTransform(['width' => 320]);
    $legacyTransformer = Craft::$app->getImageTransforms()->getImageTransformer(LegacyCraftImageTransformer::class);
    $payload = null;
    $listener = function(ImageTransformerOperationEvent $event) use (&$payload): void {
        $payload = $event;
        $event->tempPath = '/tmp/replaced.jpg';
    };
    Event::on(LegacyCraftImageTransformer::class, LegacyCraftImageTransformer::EVENT_TRANSFORM_IMAGE, $listener);

    try {
        $event = new ImageTransforming(
            asset: $asset,
            imageTransformIndex: $index,
            transform: $transform,
            path: 'transforms/event.jpg',
            tempPath: '/tmp/original.jpg',
        );

        event($event);

        expect($payload->asset)->toBe($asset)
            ->and($payload->imageTransformIndex)->toBe($index)
            ->and($payload->path)->toBe('transforms/event.jpg')
            ->and($payload->tempPath)->toBe('/tmp/replaced.jpg')
            ->and($event->tempPath)->toBe('/tmp/replaced.jpg');
    } finally {
        Event::off(LegacyCraftImageTransformer::class, LegacyCraftImageTransformer::EVENT_TRANSFORM_IMAGE, $listener);
    }
});

it('bridges built-in transformed-image deletion events', function(): void {
    $asset = ($this->asset)(['filename' => 'deleted-transform.jpg']);
    $index = new ImageTransformIndex([
        'assetId' => $asset->id,
        'filename' => 'deleted-transform.jpg',
        'transformString' => '_320x_auto',
    ]);
    Craft::$app->getImageTransforms()->getImageTransformer(LegacyCraftImageTransformer::class);
    $payload = null;
    $listener = function(ImageTransformerOperationEvent $event) use (&$payload): void {
        $payload = $event;
    };
    Event::on(LegacyCraftImageTransformer::class, LegacyCraftImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, $listener);

    try {
        event(new DeletingTransformedImage(
            asset: $asset,
            imageTransformIndex: $index,
            path: 'transforms/deleted-transform.jpg',
        ));

        expect($payload->asset)->toBe($asset)
            ->and($payload->imageTransformIndex)->toBe($index)
            ->and($payload->path)->toBe('transforms/deleted-transform.jpg');
    } finally {
        Event::off(LegacyCraftImageTransformer::class, LegacyCraftImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, $listener);
    }
});

it('keeps deprecated transform destinations distinct per Volume', function(): void {
    $first = Volume::factory()->create();
    $second = Volume::factory()->create([
        'disk' => $first->disk,
    ]);
    $volumes = app(Volumes::class);
    $firstVolume = $volumes->getVolumeById($first->id);
    $secondVolume = $volumes->getVolumeById($second->id);
    $firstVolume->setTransformFsHandle('legacy-first');
    $firstVolume->setTransformSubpath('first-transforms');
    $secondVolume->setTransformFsHandle('legacy-second');
    $secondVolume->setTransformSubpath('second-transforms');
    $volumes->saveVolume($firstVolume, false);
    $volumes->saveVolume($secondVolume, false);
    $volumes->reset();

    $firstVolume = $volumes->getVolumeById($first->id);
    $secondVolume = $volumes->getVolumeById($second->id);

    expect($firstVolume->getTransformFsHandle(false))->toBe('legacy-first')
        ->and($firstVolume->getTransformSubpath(false, false))->toBe('first-transforms')
        ->and($secondVolume->getTransformFsHandle(false))->toBe('legacy-second')
        ->and($secondVolume->getTransformSubpath(false, false))->toBe('second-transforms')
        ->and($firstVolume->getConfig())->toMatchArray([
            'transformFs' => 'legacy-first',
            'transformSubpath' => 'first-transforms',
        ]);

    $firstVolume->name = 'Updated Volume';
    $volumes->saveVolume($firstVolume);

    expect(app(ProjectConfig::class)->get(ProjectConfig::PATH_VOLUMES . '.' . $first->uid))
        ->toMatchArray([
            'transformFs' => 'legacy-first',
            'transformSubpath' => 'first-transforms',
        ]);
});

it('provides deprecated Volume transform filesystem methods through the adapter', function(): void {
    config()->set('filesystems.disks.legacy-volume-source', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/legacy-volume-source'),
    ]);
    config()->set('filesystems.disks.legacy-volume-target', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/legacy-volume-target'),
        'url' => 'https://legacy-volume.example.test',
    ]);
    Storage::disk('legacy-volume-target')->deleteDirectory('');

    $volume = new VolumeData([
        'name' => 'Legacy Volume',
        'handle' => 'legacyVolume',
        'disk' => 'legacy-volume-source',
        'transformFs' => 'legacy-volume-target',
        'transformSubpath' => 'transforms',
    ]);

    expect($volume->getTransformFsHandle(false))->toBe('legacy-volume-target')
        ->and($volume->getTransformSubpath())->toBe('transforms/')
        ->and($volume->transformHasUrls())->toBeTrue()
        ->and($volume->transformDisk()->put('image.jpg', 'image'))->toBeTrue()
        ->and(Storage::disk('legacy-volume-target')->exists('transforms/image.jpg'))->toBeTrue();
});

it('creates legacy editor thumbnails from remote originals and cleans temporary copies', function(): void {
    Storage::extend('legacy-thumbnail-remote', function($app, array $config): FilesystemAdapter {
        $adapter = new LocalFilesystemAdapter($config['root']);

        return new FilesystemAdapter(new Flysystem($adapter), $adapter, $config);
    });
    config()->set('filesystems.disks.legacy-thumbnail', [
        'driver' => 'legacy-thumbnail-remote',
        'root' => storage_path('framework/testing/legacy-thumbnail'),
    ]);
    $volume = Volume::factory()->create(['disk' => 'legacy-thumbnail']);
    $folder = VolumeFolder::factory()->create(['volumeId' => $volume->id]);
    $asset = AssetModel::factory()->createElement([
        'volumeId' => $volume->id,
        'folderId' => $folder->id,
        'filename' => 'original.jpg',
        'kind' => 'image',
    ]);
    $original = file_get_contents(dirname(__DIR__, 3) . '/tests/_data/assets/files/background.jpg');
    $asset->getVolume()->sourceDisk()->put($asset->getPath(), $original);
    File::deleteDirectory(Path::imageEditorSources());
    $before = glob(Path::temp('original*.jpg'));

    $thumbnail = \craft\helpers\Assets::getImageEditorSource($asset->id, 80);

    expect(max(array_slice(getimagesize($thumbnail), 0, 2)))->toBe(80)
        ->and($asset->getVolume()->sourceDisk()->get($asset->getPath()))->toBe($original)
        ->and(glob(Path::temp('original*.jpg')))->toBe($before);
});

class CompatibilityAssetTransformDriver implements AssetTransformDriver
{
    public ?AssetTransformRequest $request = null;

    public function definition(): AssetTransformDriverDefinition
    {
        return new AssetTransformDriverDefinition();
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        $this->request = $request;
        $width = $request->parameters['width'] ?? 800;
        $height = $request->parameters['height'] ?? (int) ($width / 2);

        return new AssetTransformResult(
            url: "/transforms/{$width}x{$height}.webp",
            mimeType: 'image/webp',
            width: $width,
            height: $height,
        );
    }
}

class FailingCompatibilityAssetTransformDriver extends CompatibilityAssetTransformDriver
{
    #[Override]
    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        throw new AssetTransformFailedException('Failed');
    }
}

class UnsupportedCompatibilityAssetTransformDriver extends CompatibilityAssetTransformDriver
{
    #[Override]
    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        throw new NotSupportedException('Unsupported');
    }
}

class RegisteredLegacyImageTransformer implements LegacyImageTransformerInterface
{
    public ?Asset $asset = null;

    public ?Asset $invalidatedAsset = null;

    public ?ImageTransform $transform = null;

    public ?bool $immediately = null;

    public function getTransformUrl(Asset $asset, ImageTransform $imageTransform, bool $immediately): string
    {
        $this->asset = $asset;
        $this->transform = $imageTransform;
        $this->immediately = $immediately;

        return "/legacy/{$imageTransform->width} image.jpg";
    }

    public function invalidateAssetTransforms(Asset $asset): void
    {
        $this->invalidatedAsset = $asset;
    }
}

class UnregisteredLegacyImageTransformer extends RegisteredLegacyImageTransformer
{
}

class RegisteredLegacyEagerImageTransformer extends RegisteredLegacyImageTransformer implements LegacyEagerImageTransformerInterface
{
    /** @var LegacyImageTransform[] */
    public array $transforms = [];

    /** @var Asset[] */
    public array $assets = [];

    public function eagerLoadTransforms(array $transforms, array $assets): void
    {
        $this->transforms = $transforms;
        $this->assets = $assets;
    }
}

class ThrowingLegacyImageTransformer extends RegisteredLegacyImageTransformer
{
    #[Override]
    public function getTransformUrl(Asset $asset, ImageTransform $imageTransform, bool $immediately): string
    {
        throw new RuntimeException('Unexpected legacy failure');
    }
}
