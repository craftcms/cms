<?php

declare(strict_types=1);

use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\Data\ImageTransformIndex;
use CraftCms\Cms\Image\ImageTransforms;

use function Pest\Laravel\mock;

describe('defaults', function (): void {
    test('has sensible defaults', function (): void {
        $index = new ImageTransformIndex;

        expect($index->id)->toBeNull()
            ->and($index->assetId)->toBeNull()
            ->and($index->filename)->toBeNull()
            ->and($index->format)->toBeNull()
            ->and($index->transformString)->toBeNull()
            ->and($index->fileExists)->toBeFalse()
            ->and($index->inProgress)->toBeFalse()
            ->and($index->error)->toBeFalse()
            ->and($index->dateIndexed)->toBeNull()
            ->and($index->dateUpdated)->toBeNull()
            ->and($index->dateCreated)->toBeNull()
            ->and($index->detectedFormat)->toBeNull();
    });

    test('accepts config array', function (): void {
        $index = new ImageTransformIndex([
            'assetId' => 42,
            'filename' => 'photo.jpg',
            'format' => 'webp',
            'transformString' => '_800x600_crop_center-center_none',
            'fileExists' => true,
        ]);

        expect($index->assetId)->toBe(42)
            ->and($index->filename)->toBe('photo.jpg')
            ->and($index->format)->toBe('webp')
            ->and($index->transformString)->toBe('_800x600_crop_center-center_none')
            ->and($index->fileExists)->toBeTrue();
    });
});

describe('stale inProgress reset', function (): void {
    test('resets inProgress when dateUpdated is more than 30 seconds ago', function (): void {
        $staleDate = now()->subSeconds(31);

        $index = new ImageTransformIndex([
            'inProgress' => true,
            'dateUpdated' => $staleDate,
        ]);

        expect($index->inProgress)->toBeFalse();
    });

    test('keeps inProgress when dateUpdated is within 30 seconds', function (): void {
        $recentDate = now()->subSeconds(29);

        $index = new ImageTransformIndex([
            'inProgress' => true,
            'dateUpdated' => $recentDate,
        ]);

        expect($index->inProgress)->toBeTrue();
    });

    test('keeps inProgress false when already false', function (): void {
        $staleDate = now()->subSeconds(60);

        $index = new ImageTransformIndex([
            'inProgress' => false,
            'dateUpdated' => $staleDate,
        ]);

        expect($index->inProgress)->toBeFalse();
    });

    test('keeps inProgress when dateUpdated is null', function (): void {
        $index = new ImageTransformIndex([
            'inProgress' => true,
            'dateUpdated' => null,
        ]);

        expect($index->inProgress)->toBeTrue();
    });
});

describe('getTransform and setTransform', function (): void {
    test('setTransform stores and getTransform retrieves', function (): void {
        $transform = new ImageTransform([
            'width' => 800,
            'height' => 600,
            'mode' => 'crop',
        ]);

        $index = new ImageTransformIndex;
        $index->setTransform($transform);

        expect($index->getTransform())->toBe($transform);
    });

    test('getTransform normalizes from transformString and format', function (?string $format): void {
        $index = new ImageTransformIndex([
            'transformString' => '_800x600_crop_center-center_none',
            'format' => $format,
        ]);

        $transform = $index->getTransform();

        expect($transform)->toBeInstanceOf(ImageTransform::class)
            ->and($transform->width)->toBe(800)
            ->and($transform->height)->toBe(600)
            ->and($transform->mode)->toBe('crop')
            ->and($transform->format)->toBe($format);
    })->with([null, 'webp']);

    test('hydrating indexes does not change the shared named transform', function (): void {
        $namedTransform = new ImageTransform(['handle' => 'thumb', 'width' => 100, 'format' => 'jpg']);
        mock(ImageTransforms::class)->shouldReceive('getTransformByHandle')->with('thumb')->andReturn($namedTransform);

        $webpIndex = new ImageTransformIndex(['transformString' => '_thumb', 'format' => 'webp']);
        $autoIndex = new ImageTransformIndex(['transformString' => '_thumb', 'format' => null]);

        expect($webpIndex->transform->format)->toBe('webp');
        expect($autoIndex->transform->format)->toBeNull();
        expect($webpIndex->transform->format)->toBe('webp');
        expect($namedTransform->format)->toBe('jpg');
        expect($webpIndex->transform)->not->toBe($namedTransform);
        expect($autoIndex->transform)->not->toBe($namedTransform);
    });

    test('getTransform memoizes result', function (): void {
        $index = new ImageTransformIndex([
            'transformString' => '_800x600_crop_center-center_none',
        ]);

        $first = $index->getTransform();
        $second = $index->getTransform();

        expect($first)->toBe($second);
    });

    test('setTransform overrides memoized value', function (): void {
        $index = new ImageTransformIndex([
            'transformString' => '_800x600_crop_center-center_none',
        ]);

        $index->getTransform();

        $newTransform = new ImageTransform(['width' => 400]);
        $index->setTransform($newTransform);

        expect($index->getTransform())->toBe($newTransform);
    });
});
