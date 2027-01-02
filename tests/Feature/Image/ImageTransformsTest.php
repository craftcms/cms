<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Events\TransformDeleted;
use CraftCms\Cms\Image\Events\TransformDeleting;
use CraftCms\Cms\Image\Events\TransformDeletionApplying;
use CraftCms\Cms\Image\Events\TransformSaved;
use CraftCms\Cms\Image\Events\TransformSaving;
use CraftCms\Cms\Image\ImageTransforms;
use CraftCms\Cms\Image\Models\ImageTransform as ImageTransformModel;
use CraftCms\Cms\Support\Facades\ImageTransforms as ImageTransformsFacade;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function registerNamedTransformTestDriver(string $driver = 'namedTransformTest'): string
{
    app(AssetTransformers::class)->extend($driver, fn () => new NamedTransformTestDriver);
    defineAssetTransformer($driver);

    return $driver;
}

beforeEach(function (): void {
    $this->service = app(ImageTransforms::class);
});

it('is a singleton', function (): void {
    expect(ImageTransformsFacade::getFacadeRoot())->toBe(app(ImageTransforms::class));
    expect($this->service)->toBe(app(ImageTransforms::class));
});

describe('getAllTransforms', function (): void {
    it('returns empty collection when no transforms exist', function (): void {
        expect($this->service->getAllTransforms())->toBeEmpty();
    });

    it('returns all saved transforms', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'width' => 200,
            'height' => 200,
        ]));

        $this->service->saveTransform(new ImageTransform([
            'name' => 'Hero',
            'handle' => 'hero',
            'width' => 1200,
            'height' => 600,
        ]));

        $this->service->reset();

        $transforms = $this->service->getAllTransforms();

        expect($transforms)->toHaveCount(2);
    });

    it('orders transforms by name', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Zebra',
            'handle' => 'zebra',
            'width' => 100,
        ]));

        $this->service->saveTransform(new ImageTransform([
            'name' => 'Alpha',
            'handle' => 'alpha',
            'width' => 100,
        ]));

        $this->service->reset();

        $names = $this->service->getAllTransforms()->pluck('name')->all();

        expect($names)->toBe(['Alpha', 'Zebra']);
    });
});

describe('getTransformByHandle', function (): void {
    it('returns null for non-existent handle', function (): void {
        expect($this->service->getTransformByHandle('nonExistent'))->toBeNull();
    });

    it('finds a transform by handle', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'width' => 200,
        ]));

        $this->service->reset();

        $result = $this->service->getTransformByHandle('thumb');

        expect($result)->toBeInstanceOf(ImageTransform::class)
            ->and($result->handle)->toBe('thumb')
            ->and($result->name)->toBe('Thumbnail');
    });
});

describe('getTransformById', function (): void {
    it('returns null for non-existent id', function (): void {
        expect($this->service->getTransformById(999))->toBeNull();
    });

    it('finds a transform by id', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'width' => 200,
        ]));

        $this->service->reset();

        $transform = $this->service->getTransformByHandle('thumb');

        expect($this->service->getTransformById($transform->id))
            ->toBeInstanceOf(ImageTransform::class)
            ->handle->toBe('thumb');
    });
});

describe('getTransformByUid', function (): void {
    it('returns null for non-existent uid', function (): void {
        expect($this->service->getTransformByUid('non-existent-uid'))->toBeNull();
    });

    it('finds a transform by uid', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'width' => 200,
        ]));

        $this->service->reset();

        $transform = $this->service->getTransformByHandle('thumb');

        expect($this->service->getTransformByUid($transform->uid))
            ->toBeInstanceOf(ImageTransform::class)
            ->handle->toBe('thumb');
    });
});

describe('saveTransform', function (): void {
    it('canonicalizes letterbox fill without changing non-letterbox fill', function (string $mode, ?string $fill, ?string $expected): void {
        $transform = new ImageTransform([
            'name' => 'Fill '.$mode,
            'handle' => 'fill'.ucfirst($mode),
            'width' => 500,
            'mode' => $mode,
            'fill' => $fill,
        ]);

        expect($this->service->saveTransform($transform))->toBeTrue();

        $this->service->reset();

        expect($this->service->getTransformByHandle($transform->handle)?->fill)->toBe($expected);
    })->with([
        'letterbox color' => ['letterbox', 'abc', '#aabbcc'],
        'letterbox default' => ['letterbox', null, 'transparent'],
        'non-letterbox' => ['fit', 'abc', 'abc'],
    ]);

    it('rejects invalid driver parameters', function (): void {
        $transformer = registerNamedTransformTestDriver();
        $transform = new ImageTransform([
            'name' => 'Invalid Parameters',
            'handle' => 'invalidParameters',
            'width' => 500,
            'parameters' => [$transformer => ['blur' => 0]],
        ]);

        expect($this->service->saveTransform($transform))->toBeFalse()
            ->and($transform->errors()->has("parameters.{$transformer}"))->toBeTrue()
            ->and(ImageTransformModel::count())->toBe(0);
    });

    it('preserves stored parameters for a driver that isn’t registered', function (): void {
        $transformer = 'missing';
        $transform = new ImageTransform([
            'name' => 'Unavailable Parameters',
            'handle' => 'unavailableParameters',
            'width' => 500,
            'parameters' => [$transformer => ['blur' => 5]],
        ]);
        $this->service->saveTransform($transform, runValidation: false);
        $transform->setParameters([]);

        expect($this->service->saveTransform($transform))->toBeTrue();

        $this->service->reset();

        expect($this->service->getTransformByHandle('unavailableParameters')
            ?->getParametersForDriver($transformer))->toBe(['blur' => 5]);
    });

    it('filters and round trips driver-specific parameters through project config', function (): void {
        $driver = registerNamedTransformTestDriver('roundTripDriver');
        $transform = new ImageTransform([
            'name' => 'Custom',
            'handle' => 'custom',
            'width' => 500,
            'parameters' => [$driver => [
                'blur' => 12,
                'unknown' => 'discarded',
            ]],
        ]);

        $this->service->saveTransform($transform);
        $this->service->reset();

        $saved = $this->service->getTransformByHandle('custom');

        expect($saved->id)->toBe($transform->id)
            ->and($saved->uid)->toBe($transform->uid)
            ->and($saved->getParametersForDriver($driver))->toBe(['blur' => 12])
            ->and(ProjectConfig::get("imageTransforms.{$transform->uid}"))->toMatchArray([
                'width' => 500,
                'parameters' => [$driver => ['blur' => 12]],
            ]);
    });

    it('canonicalizes legacy top-level parameters without changing their values', function (): void {
        $uid = (string) Str::uuid();

        ProjectConfig::set("imageTransforms.{$uid}", [
            'name' => 'Legacy',
            'handle' => 'legacy',
            'width' => 640,
            'height' => null,
            'mode' => 'fit',
            'position' => 'top-left',
            'quality' => 82,
            'format' => 'webp',
            'interlace' => 'line',
            'fill' => '#abcdef',
            'upscale' => false,
        ]);
        ProjectConfig::rebuild();

        expect(ProjectConfig::get("imageTransforms.{$uid}"))->toMatchArray([
            'name' => 'Legacy',
            'handle' => 'legacy',
            'fill' => '#abcdef',
            'format' => 'webp',
            'height' => null,
            'interlace' => 'line',
            'mode' => 'fit',
            'position' => 'top-left',
            'quality' => 82,
            'upscale' => false,
            'width' => 640,
        ])->and(ProjectConfig::get("imageTransforms.{$uid}"))->not->toHaveKey('parameters');
    });

    it('preserves custom parameters through metadata changes and saves parameter updates', function (): void {
        $driver = registerNamedTransformTestDriver('parameterUpdateDriver');
        $transform = new ImageTransform([
            'name' => 'Original',
            'handle' => 'stableHandle',
            'width' => 500,
            'parameters' => [$driver => ['blur' => 1]],
        ]);
        $this->service->saveTransform($transform);
        $saved = $this->service->getTransformById($transform->id);

        $saved->name = 'Renamed';
        $this->service->saveTransform($saved);
        $this->service->reset();

        $saved = $this->service->getTransformById($transform->id);
        expect($saved->name)->toBe('Renamed')
            ->and($saved->getParametersForDriver($driver))->toBe(['blur' => 1]);

        $saved->setParameters([$driver => ['blur' => 2]]);
        $this->service->saveTransform($saved);
        $this->service->reset();

        expect($this->service->getTransformById($transform->id)
            ->getParametersForDriver($driver))->toBe(['blur' => 2]);
    });

    it('updates the parameter change time only when the project config changes custom parameters', function (): void {
        $parameters = [
            'cloudflare' => ['fit' => 'cover', 'dpr' => 2],
            'imgix' => ['auto' => 'format', 'fm' => 'webp'],
        ];
        $transform = new ImageTransform([
            'name' => 'Custom',
            'handle' => 'custom',
            'width' => 500,
            'parameters' => $parameters,
        ]);
        $this->service->saveTransform($transform, runValidation: false);

        // MySQL and PostgreSQL return JSON object keys ordered by length, then alphabetically.
        DB::table(Table::IMAGETRANSFORMS)->where('uid', $transform->uid)->update([
            'parameters' => Json::encode([
                'imgix' => ['fm' => 'webp', 'auto' => 'format'],
                'cloudflare' => ['dpr' => 2, 'fit' => 'cover'],
            ]),
            'parameterChangeTime' => '2020-01-01 00:00:00',
        ]);
        ProjectConfig::regenerateExternalConfig();

        expect(Artisan::call('craft:project-config:apply', ['--force' => true]))->toBe(0)
            ->and(DB::table(Table::IMAGETRANSFORMS)->where('uid', $transform->uid)->value('parameterChangeTime'))
            ->toStartWith('2020-01-01');

        $transform = $this->service->getTransformById($transform->id);
        $transform->setParameters([...$parameters, 'imgix' => ['auto' => 'compress', 'fm' => 'webp']]);
        $this->service->saveTransform($transform, runValidation: false);

        expect(DB::table(Table::IMAGETRANSFORMS)->where('uid', $transform->uid)->value('parameterChangeTime'))
            ->not->toStartWith('2020-01-01');
    });

    it('saves a new transform', function (): void {
        Event::fake([TransformSaving::class, TransformSaved::class]);
        Event::listen(TransformSaving::class, fn () => null);
        Event::listen(TransformSaved::class, fn () => null);

        expect(ImageTransformModel::count())->toBe(0);

        $transform = new ImageTransform([
            'name' => 'Test Transform',
            'handle' => 'testTransform',
            'width' => 500,
            'height' => 400,
            'mode' => 'crop',
        ]);

        $result = $this->service->saveTransform($transform);

        expect($result)->toBeTrue()
            ->and(ImageTransformModel::count())->toBe(1);

        tap(ImageTransformModel::firstOrFail(), function ($model): void {
            expect($model->name)->toBe('Test Transform')
                ->and($model->handle)->toBe('testTransform')
                ->and($model->width)->toBe(500)
                ->and($model->height)->toBe(400)
                ->and($model->mode)->toBe('crop');
        });

        Event::assertDispatchedOnce(TransformSaving::class);
        Event::assertDispatchedOnce(TransformSaved::class);
    });

    it('assigns id to the transform after saving', function (): void {
        $transform = new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]);

        expect($transform->id)->toBeNull();

        $this->service->saveTransform($transform);

        expect($transform->id)->not->toBeNull()
            ->and($transform->id)->toBeInt();
    });

    it('assigns uid to the transform after saving', function (): void {
        $transform = new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]);

        expect($transform->uid)->toBeNull();

        $this->service->saveTransform($transform);

        expect($transform->uid)->not->toBeNull()
            ->and($transform->uid)->toBeString();
    });

    it('can update an existing transform', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Original',
            'handle' => 'original',
            'width' => 100,
        ]));

        $this->service->reset();
        $transform = $this->service->getTransformByHandle('original');
        $transform->name = 'Updated';
        $transform->width = 200;

        $this->service->saveTransform($transform);
        $this->service->reset();

        $updated = $this->service->getTransformByHandle('original');

        expect($updated->name)->toBe('Updated')
            ->and($updated->width)->toBe(200);
    });

    it('returns false when validation fails', function (): void {
        $result = $this->service->saveTransform(new ImageTransform([
            'name' => '',
            'handle' => '',
        ]));

        expect($result)->toBeFalse()
            ->and(ImageTransformModel::count())->toBe(0);
    });

    it('skips validation when runValidation is false', function (): void {
        $result = $this->service->saveTransform(new ImageTransform([
            'name' => 'No Validation',
            'handle' => 'noValidation',
            'width' => 0,
        ]), runValidation: false);

        expect($result)->toBeTrue()
            ->and(ImageTransformModel::count())->toBe(1);
    });

    it('fires TransformSaving with isNew true for new transforms', function (): void {
        Event::fake([TransformSaving::class, TransformSaved::class]);
        Event::listen(TransformSaving::class, fn () => null);
        Event::listen(TransformSaved::class, fn () => null);

        $this->service->saveTransform(new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]));

        Event::assertDispatchedOnce(TransformSaving::class);
    });

    it('fires TransformSaved with isNew true for new transforms', function (): void {
        Event::fake([TransformSaving::class, TransformSaved::class]);
        Event::listen(TransformSaving::class, fn () => null);
        Event::listen(TransformSaved::class, fn () => null);

        $this->service->saveTransform(new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]));

        Event::assertDispatchedOnce(TransformSaved::class);
    });

    it('fires TransformSaved with isNew false for existing transforms', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]));

        $this->service->reset();

        Event::fake([TransformSaving::class, TransformSaved::class]);
        Event::listen(TransformSaving::class, fn () => null);
        Event::listen(TransformSaved::class, fn () => null);

        $transform = $this->service->getTransformByHandle('test');
        $transform->name = 'Updated';

        $this->service->saveTransform($transform);

        Event::assertDispatchedOnce(TransformSaved::class);
    });
});

class NamedTransformTestDriver implements AssetTransformDriver
{
    public function definition(): AssetTransformDriverDefinition
    {
        return new AssetTransformDriverDefinition(
            parameterRules: ['blur' => ['integer', 'min:1']],
        );
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        return new AssetTransformResult('/test.webp', 'image/webp');
    }
}

describe('deleteTransform', function (): void {
    it('deletes a transform', function (): void {
        Event::fake([TransformDeleting::class, TransformDeletionApplying::class, TransformDeleted::class]);
        Event::listen(TransformDeleting::class, fn () => null);
        Event::listen(TransformDeletionApplying::class, fn () => null);
        Event::listen(TransformDeleted::class, fn () => null);

        $this->service->saveTransform(new ImageTransform([
            'name' => 'Delete Me',
            'handle' => 'deleteMe',
            'width' => 100,
        ]));

        $this->service->reset();

        expect(ImageTransformModel::count())->toBe(1);

        $transform = $this->service->getTransformByHandle('deleteMe');
        ProjectConfig::rebuild();

        $result = $this->service->deleteTransform($transform);

        expect($result)->toBeTrue()
            ->and(ImageTransformModel::count())->toBe(0);

        Event::assertDispatchedOnce(TransformDeleting::class);
        Event::assertDispatchedOnce(TransformDeletionApplying::class);
        Event::assertDispatchedOnce(TransformDeleted::class);
    });

    it('deletes a transform by id', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Delete Me',
            'handle' => 'deleteMe',
            'width' => 100,
        ]));

        $this->service->reset();

        $transform = $this->service->getTransformByHandle('deleteMe');
        ProjectConfig::rebuild();

        expect($this->service->deleteTransformById($transform->id))->toBeTrue()
            ->and(ImageTransformModel::count())->toBe(0);
    });

    it('returns false when deleting non-existent id', function (): void {
        expect($this->service->deleteTransformById(999))->toBeFalse();
    });
});

describe('reset', function (): void {
    it('clears the memoized transforms', function (): void {
        $this->service->saveTransform(new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 100,
        ]));

        expect($this->service->getAllTransforms())->toHaveCount(1);

        ImageTransformModel::query()->delete();
        $this->service->reset();

        expect($this->service->getAllTransforms())->toBeEmpty();
    });
});
