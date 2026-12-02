<?php

declare(strict_types=1);

use CraftCms\Cms\GarbageCollection\GarbageCollection;
use CraftCms\Cms\GarbageCollection\Jobs\RunGarbageCollection;
use Illuminate\Contracts\Queue\ShouldBeUnique;

it('is unique while queued or running', function () {
    expect(new RunGarbageCollection)->toBeInstanceOf(ShouldBeUnique::class);
});

it('runs garbage collection when handled', function () {
    $garbageCollection = Mockery::mock(GarbageCollection::class);
    $garbageCollection->shouldReceive('run')->once();

    new RunGarbageCollection()->handle($garbageCollection);
});
