<?php

declare(strict_types=1);

test('sentence adds a comma before the conjunction only for longer lists', function (string $locale, array $items, string $expected): void {
    app()->setLocale($locale);

    expect(collect($items)->sentence())->toBe($expected);
})->with([
    'one item' => ['en', ['name'], 'name'],
    'two items' => ['en', ['name', 'handle'], 'name and handle'],
    'three items' => ['en', ['name', 'handle', 'description'], 'name, handle, and description'],
    'two items in Dutch' => ['nl', ['naam', 'handvat'], 'naam en handvat'],
]);
