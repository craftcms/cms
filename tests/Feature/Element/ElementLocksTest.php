<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementLocks;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('doesn’t reuse a lock that expired and another process took while its transaction was open', function (): void {
    $locks = app(ElementLocks::class);
    $ran = false;

    DB::transaction(function () use ($locks, &$ran): void {
        $locks->withLock(123, fn () => null);
        test()->travel(61)->seconds();
        expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeTrue();

        expect(fn () => $locks->withLock(123, function () use (&$ran): void {
            $ran = true;
        }))->toThrow(LockTimeoutException::class);
    });

    expect($ran)->toBeFalse();
});

it('doesn’t reuse a lock whose release was skipped after its transaction ended', function (): void {
    $locks = app(ElementLocks::class);

    expect(fn () => DB::transaction(function () use ($locks): void {
        DB::afterCommit(fn () => throw new RuntimeException('after-commit failure'));
        $locks->withLock(123, fn () => null);
    }))->toThrow(RuntimeException::class, 'after-commit failure');

    Cache::lock('element:123')->forceRelease();
    expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeTrue();

    $ran = false;

    expect(fn () => $locks->withLock(123, function () use (&$ran): void {
        $ran = true;
    }))->toThrow(LockTimeoutException::class)
        ->and($ran)->toBeFalse();
});

it('holds a lock taken inside a savepoint until the root transaction ends', function (): void {
    $locks = app(ElementLocks::class);

    DB::transaction(function () use ($locks): void {
        try {
            DB::transaction(function () use ($locks): never {
                $locks->withLock(123, fn () => null);

                throw new RuntimeException('savepoint failure');
            });
        } catch (RuntimeException) {
        }

        expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeFalse();
    });

    expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeTrue();
});

it('extends a held lock, and throws once it expired or isn’t held', function (): void {
    $locks = app(ElementLocks::class);

    expect(fn () => $locks->extend(123))->toThrow(LockTimeoutException::class);

    $locks->withLock(123, function () use ($locks): void {
        test()->travel(50)->seconds();
        $locks->extend(123);
        test()->travel(50)->seconds();

        // Still held 100 seconds in, because extending it restarted its 60 seconds
        expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeFalse();

        test()->travel(61)->seconds();
        expect(Cache::lock('element:123', 15, 'other-process')->get())->toBeTrue()
            ->and(fn () => $locks->extend(123))->toThrow(LockTimeoutException::class);
    });

    expect(fn () => $locks->extend(123))->toThrow(LockTimeoutException::class);
});
