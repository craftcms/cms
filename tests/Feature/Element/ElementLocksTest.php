<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementLocks;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('doesn’t reuse a lock whose release was skipped after its transaction ended', function () {
    $locks = app(ElementLocks::class);

    expect(fn () => DB::transaction(function () use ($locks) {
        DB::afterCommit(fn () => throw new RuntimeException('after-commit failure'));
        $locks->withLock(123, fn () => null);
    }))->toThrow(RuntimeException::class, 'after-commit failure');

    Cache::lock('element:123')->forceRelease();
    expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeTrue();

    $ran = false;

    expect(fn () => $locks->withLock(123, function () use (&$ran) {
        $ran = true;
    }))->toThrow(LockTimeoutException::class)
        ->and($ran)->toBeFalse();
});
