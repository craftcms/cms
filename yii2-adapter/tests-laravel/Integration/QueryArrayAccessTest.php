<?php

declare(strict_types=1);

use craft\db\Query;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\DB;

uses(DatabaseTestCase::class);

beforeEach(function(): void {
    Site::factory()->count(3 - DB::table(Table::SITES)->count())->create();
});

it('checks the row at the requested offset', function(bool $expected, int $n, array $queryParams = []): void {
    $query = (new Query())->from(Table::SITES);
    foreach ($queryParams as $key => $value) {
        $query->{$key} = $value;
    }

    expect(isset($query[$n]))->toBe($expected)
        ->and($query->offset)->toBe($queryParams['offset'] ?? null)
        ->and($query->limit)->toBe($queryParams['limit'] ?? null);
})->with([
    'first row' => [true, 0],
    'last row' => [true, 2],
    'past the last row' => [false, 3],
    'out of range' => [false, 999],
    'negative' => [false, -1],
    'last row with offset' => [true, 1, ['offset' => 1]],
    'past the last row with offset' => [false, 2, ['offset' => 1]],
    'last row with limit' => [true, 1, ['limit' => 2]],
    'past the limit' => [false, 2, ['limit' => 2]],
    'last row with offset and limit' => [true, 0, ['offset' => 2, 'limit' => 1]],
    'past the limit with offset' => [false, 1, ['offset' => 1, 'limit' => 1]],
]);

it('returns the fallback for out-of-range offsets', function(): void {
    $query = (new Query())->from(Table::SITES);

    expect($query[0] ?? null)->not->toBeNull()
        ->and($query[999] ?? null)->toBeNull();
});
