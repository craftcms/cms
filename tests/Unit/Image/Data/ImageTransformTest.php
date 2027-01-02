<?php

declare(strict_types=1);

use CraftCms\Cms\Image\Data\ImageTransform;

describe('defaults', function (): void {
    test('has sensible defaults', function (): void {
        $transform = new ImageTransform;

        expect($transform->id)->toBeNull()
            ->and($transform->name)->toBeNull()
            ->and($transform->handle)->toBeNull()
            ->and($transform->width)->toBeNull()
            ->and($transform->height)->toBeNull()
            ->and($transform->format)->toBeNull()
            ->and($transform->quality)->toBeNull()
            ->and($transform->mode)->toBe('crop')
            ->and($transform->position)->toBe('center-center')
            ->and($transform->interlace)->toBe('none')
            ->and($transform->fill)->toBeNull()
            ->and($transform->upscale)->toBeTrue()
            ->and($transform->uid)->toBeNull()
            ->and($transform->parameterChangeTime)->toBeNull();
    });

    test('accepts config array', function (): void {
        $transform = new ImageTransform([
            'width' => 800,
            'height' => 600,
            'mode' => 'fit',
            'quality' => 85,
        ]);

        expect($transform->width)->toBe(800)
            ->and($transform->height)->toBe(600)
            ->and($transform->mode)->toBe('fit')
            ->and($transform->quality)->toBe(85);
    });
});

describe('getIsNamedTransform', function (): void {
    test('returns true when id is set', function (): void {
        $transform = new ImageTransform(['id' => 1]);

        expect($transform->getIsNamedTransform())->toBeTrue();
    });

    test('returns false when id is null', function (): void {
        $transform = new ImageTransform;

        expect($transform->getIsNamedTransform())->toBeFalse();
    });
});

test('constructs inline parameters without inferring their shape from the keys', function (): void {
    $parameter = '00000000-0000-4000-8000-000000000000';
    $transform = ImageTransform::fromParameters([
        'width' => 200,
        $parameter => ['amount' => 2],
    ]);

    expect($transform->width)->toBe(200)
        ->and($transform->getParameters()[$parameter])->toBe(['amount' => 2])
        ->and($transform->getCustomParameters())->toBe([]);
});

describe('getConfig', function (): void {
    test('returns project config representation', function (): void {
        $transform = new ImageTransform([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'width' => 200,
            'height' => 200,
            'mode' => 'crop',
            'position' => 'center-center',
            'quality' => 80,
            'interlace' => 'none',
            'format' => 'webp',
            'fill' => '#ff0000',
            'upscale' => true,
        ]);

        expect($transform->getConfig())->toBe([
            'name' => 'Thumbnail',
            'handle' => 'thumb',
            'fill' => '#ff0000',
            'format' => 'webp',
            'height' => 200,
            'interlace' => 'none',
            'mode' => 'crop',
            'position' => 'center-center',
            'quality' => 80,
            'upscale' => true,
            'width' => 200,
            'parameters' => [],
        ]);
    });

    test('returns null for zero width and height', function (): void {
        $transform = new ImageTransform([
            'name' => 'Test',
            'handle' => 'test',
            'width' => 0,
            'height' => 0,
        ]);

        $config = $transform->getConfig();

        expect($config['width'])->toBeNull()
            ->and($config['height'])->toBeNull();
    });

    test('excludes non-config fields', function (): void {
        $config = new ImageTransform([
            'id' => 1,
            'uid' => 'some-uid',
            'name' => 'Test',
            'handle' => 'test',
        ])->getConfig();

        expect($config)->not->toHaveKey('id')
            ->and($config)->not->toHaveKey('uid')
            ->and($config)->not->toHaveKey('parameterChangeTime');
    });
});
