<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Support\Sequence;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('next returns 1 on first call', function (): void {
    $result = Sequence::next('test-seq');

    expect($result)->toBe(1);
    expect(DB::table(Table::SEQUENCES)->where('name', 'test-seq')->value('next'))
        ->toBe(2);
});

test('next increments on subsequent calls', function (): void {
    expect(Sequence::next('test'))->toBe(1);
    expect(Sequence::next('test'))->toBe(2);
    expect(Sequence::next('test'))->toBe(3);

    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->value('next'))
        ->toBe(4);
});

test('current returns value without incrementing', function (): void {
    Sequence::next('test');
    Sequence::next('test');

    expect(Sequence::current('test'))->toBe(2);
    expect(Sequence::current('test'))->toBe(2);

    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->value('next'))
        ->toBe(3);
});

test('current returns 0 for non-existent sequence', function (): void {
    expect(Sequence::current('non-existent'))->toBe(0);

    expect(DB::table(Table::SEQUENCES)->where('name', 'non-existent')->exists())
        ->toBeFalse();
});

test('multiple sequences are independent', function (): void {
    expect(Sequence::next('seq-a'))->toBe(1);
    expect(Sequence::next('seq-a'))->toBe(2);

    expect(Sequence::next('seq-b'))->toBe(1);

    expect(Sequence::next('seq-c'))->toBe(1);
    expect(Sequence::next('seq-c'))->toBe(2);
    expect(Sequence::next('seq-c'))->toBe(3);

    expect(DB::table(Table::SEQUENCES)->where('name', 'seq-a')->value('next'))->toBe(3);
    expect(DB::table(Table::SEQUENCES)->where('name', 'seq-b')->value('next'))->toBe(2);
    expect(DB::table(Table::SEQUENCES)->where('name', 'seq-c')->value('next'))->toBe(4);
});

test('interleaved next and current calls', function (): void {
    expect(Sequence::next('test'))->toBe(1);
    expect(Sequence::current('test'))->toBe(1);
    expect(Sequence::next('test'))->toBe(2);
    expect(Sequence::current('test'))->toBe(2);
    expect(Sequence::next('test'))->toBe(3);
    expect(Sequence::current('test'))->toBe(3);
});

test('with length parameter returns zero-padded string', function (int $num, int $length, string $expected): void {
    // Seed sequence - current() returns next-1, so we need next = num + 1
    DB::table(Table::SEQUENCES)->insert(['name' => 'test', 'next' => $num + 1]);

    $result = Sequence::current('test', $length);

    expect($result)->toBe($expected);
    expect($result)->toBeString();
})->with([
    [1, 3, '001'],
    [1, 4, '0001'],
    [42, 5, '00042'],
    [999, 4, '0999'],
]);

test('length shorter than number does not truncate', function (): void {
    DB::table(Table::SEQUENCES)->insert(['name' => 'test', 'next' => 1001]);

    $result = Sequence::current('test', 2);

    expect($result)->toBe('1000');
    expect($result)->toBeString();
});

test('sequence names with forward slashes', function (): void {
    $result = Sequence::next('path/to/seq');

    expect($result)->toBe(1);
    expect(DB::table(Table::SEQUENCES)->where('name', 'path/to/seq')->exists())
        ->toBeTrue();
});

test('sequence names with backslashes', function (): void {
    $result = Sequence::next('namespace\\seq');

    expect($result)->toBe(1);
    expect(DB::table(Table::SEQUENCES)->where('name', 'namespace\\seq')->exists())
        ->toBeTrue();
});

test('sequence names with unicode characters', function (string $name): void {
    $result = Sequence::next($name);

    expect($result)->toBe(1);

    expect(DB::table(Table::SEQUENCES)->where('name', Str::emojiToShortcodes($name))->exists())
        ->toBeTrue();
})->with([
    'emoji' => '🔥-sequence',
    'german' => 'sequenz-äöü',
    'greek' => 'κόσμε',
]);

test('first next call inserts row with next=2', function (): void {
    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->exists())
        ->toBeFalse();

    $result = Sequence::next('test');

    expect($result)->toBe(1);

    $row = DB::table(Table::SEQUENCES)->where('name', 'test')->first();
    expect($row->name)->toBe('test');
    expect($row->next)->toBe(2);
});

test('subsequent next calls increment next column', function (): void {
    Sequence::next('test');

    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->value('next'))
        ->toBe(2);

    Sequence::next('test');

    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->value('next'))
        ->toBe(3);
});

test('current does not modify database', function (): void {
    Sequence::next('test');

    $before = DB::table(Table::SEQUENCES)->where('name', 'test')->first();

    Sequence::current('test');
    Sequence::current('test');

    $after = DB::table(Table::SEQUENCES)->where('name', 'test')->first();

    expect($after)->toEqual($before);
});

test('database state after complex sequence of operations', function (): void {
    Sequence::next('a');
    Sequence::next('b');
    Sequence::next('a');
    Sequence::current('a');
    Sequence::next('b');

    expect(DB::table(Table::SEQUENCES)->where('name', 'a')->value('next'))->toBe(3);
    expect(DB::table(Table::SEQUENCES)->where('name', 'b')->value('next'))->toBe(3);
});

test('next acquires cache lock with correct key', function (string $name, string $expectedLockKey): void {
    Cache::spy();

    Sequence::next($name);

    Cache::shouldHaveReceived('lock')->once()->with($expectedLockKey, 10);
})->with([
    ['test', 'seq--test'],
    ['test/path', 'seq--test-path'],
    ['test\\path', 'seq--test-path'],
    ['a/b\\c', 'seq--a-b-c'],
]);

test('handles large sequence numbers', function (): void {
    DB::table(Table::SEQUENCES)->insert(['name' => 'test', 'next' => 999999]);

    $result = Sequence::next('test');

    expect($result)->toBe(999999);
    expect(DB::table(Table::SEQUENCES)->where('name', 'test')->value('next'))
        ->toBe(1000000);
});

test('formatting works with large numbers', function (): void {
    DB::table(Table::SEQUENCES)->insert(['name' => 'test', 'next' => 1000001]);

    expect(Sequence::current('test', 10))->toBe('0001000000');
    expect(Sequence::current('test', 5))->toBe('1000000');
});
