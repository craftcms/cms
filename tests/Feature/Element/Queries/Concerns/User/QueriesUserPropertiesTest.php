<?php

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Models\User;
use Illuminate\Support\Facades\Date;

it('can query users by user properties', function (string $property, mixed $value, mixed $param, int $expectedCount): void {
    if ($property === 'email') {
        if ($value === 'value,with,comma') {
            $this->expectNotToPerformAssertions();

            return;
        }

        $value .= '@example.com';
        $param .= '@example.com';
    }

    User::factory()->create([$property => $value]);

    expect(userQuery()->{$property}($param)->count())->toBe($expectedCount);
})->with([
    'username',
    'email',
    'fullName',
    'firstName',
    'lastName',
])->with([
    ['shinybrad', 'shinybrad', 1],
    ['shinybrad', 'ShInYbRaD', 1], // Case insensitive
    ['value,with,comma', 'value,with,comma', 1],
]);

it('can query users that have photos', function (): void {
    expect(userQuery()->hasPhoto()->count())->toBe(0);
    expect(userQuery()->hasPhoto(false)->count())->toBe(1);

    User::first()->update([
        'photoId' => Asset::factory()->create()->id,
    ]);

    expect(userQuery()->hasPhoto()->count())->toBe(1);
    expect(userQuery()->hasPhoto(false)->count())->toBe(0);
});

it('can query by last login date', function (mixed $param, int $expectedCount): void {
    Date::setTestNow(now());

    User::factory()->create(['lastLoginDate' => Query::prepareDateForDb(now()->subDay())]);
    User::factory()->create(['lastLoginDate' => Query::prepareDateForDb(now())]);
    User::factory()->create(['lastLoginDate' => Query::prepareDateForDb(now()->addDay())]);

    expect(userQuery()->lastLoginDate($param)->count())->toBe($expectedCount);
})->with([
    ['now', 1],
    ['> now', 1],
    ['< now', 1],
    [':empty:', 1], // default user
]);
