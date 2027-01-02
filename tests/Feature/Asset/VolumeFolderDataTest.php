<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Data\VolumeFolder;

it('validates folder IDs', function (): void {
    $invalidParentId = new VolumeFolder([
        'parentId' => 'not-an-int',
    ]);

    expect($invalidParentId->validate(['parentId']))->toBeFalse()
        ->and($invalidParentId->errors()->has('parentId'))->toBeTrue()
        ->and($invalidParentId->errors()->isNotEmpty())->toBeTrue();

    $folder = new VolumeFolder([
        'id' => 1,
        'parentId' => 2,
        'volumeId' => 3,
    ]);

    expect($folder->validate(['id', 'parentId', 'volumeId']))->toBeTrue()
        ->and($folder->errors()->isEmpty())->toBeTrue();
});

it('resolves the temporary volume when no volume ID is set', function (): void {
    $folder = new VolumeFolder;

    expect($folder->getVolume())->toBeInstanceOf(Volume::class)
        ->and($folder->getSourcePathInfo())->toBeNull();
});

it('throws for invalid volume IDs', function (): void {
    $folder = new VolumeFolder([
        'volumeId' => 999999,
    ]);

    expect(fn () => $folder->getVolume())
        ->toThrow(RuntimeException::class, 'Invalid volume ID: 999999');
});

it('treats manually assigned children as folder descendants', function (): void {
    $parent = new VolumeFolder(['name' => 'Parent']);
    $child = new VolumeFolder(['name' => 'Child']);

    $parent->setChildren([$child]);

    expect($parent->getHasChildren())->toBeTrue()
        ->and($parent->getChildren())->toHaveCount(1)
        ->and((string) $parent)->toBe('Parent');
});
