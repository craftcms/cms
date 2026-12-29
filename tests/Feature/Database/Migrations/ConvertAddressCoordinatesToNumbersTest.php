<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives the addresses table the text coordinate columns that Craft 5 and earlier 6.0 pre-releases have,
 * with the given values, and runs the migration.
 *
 * @param  array<string, array{string|null, string|null}>  $coordinates
 * @return array<string, array{mixed, mixed}> the coordinates after the migration, by organization
 */
function convertAddressCoordinates(array $coordinates): array
{
    $ids = [];

    foreach ($coordinates as $name => $_) {
        $ids[$name] = Address::factory()->create(['organization' => $name])->id;
    }

    Schema::table(Table::ADDRESSES, function (Blueprint $table): void {
        $table->dropIndex(Schema::indexName(Table::ADDRESSES, ['latitude', 'longitude']));
        $table->dropColumn(['latitude', 'longitude']);
    });
    Schema::table(Table::ADDRESSES, function (Blueprint $table): void {
        $table->string('latitude')->nullable();
        $table->string('longitude')->nullable();
    });

    foreach ($coordinates as $name => [$latitude, $longitude]) {
        DB::table(Table::ADDRESSES)->where('id', $ids[$name])->update(['latitude' => $latitude, 'longitude' => $longitude]);
    }

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_28_000000_convert_address_coordinates_to_numbers.php';
    $migration->up();

    return DB::table(Table::ADDRESSES)
        ->whereIn('id', $ids)
        ->orderBy('id')
        ->get(['organization', 'latitude', 'longitude'])
        ->mapWithKeys(fn (object $row) => [$row->organization => [
            $row->latitude === null ? null : (float) $row->latitude,
            $row->longitude === null ? null : (float) $row->longitude,
        ]])
        ->all();
}

it('converts coordinates to numbers and drops the old columns when every value converts', function () {
    $converted = convertAddressCoordinates([
        'decimal' => ['50.93515', '-6.936852'],
        'padded' => [' +45.5 ', '.5'],
        'integer' => ['-90', '180'],
        'trailingPoint' => ['5.', '0'],
        'leadingZeros' => ['00045.5', '-0007'],
        'blank' => ['', ' '],
        'none' => [null, null],
        'latitudeOnly' => ['10', null],
    ]);

    expect($converted)->toBe([
        'decimal' => [50.93515, -6.936852],
        'padded' => [45.5, 0.5],
        'integer' => [-90.0, 180.0],
        'trailingPoint' => [5.0, 0.0],
        'leadingZeros' => [45.5, -7.0],
        'blank' => [null, null],
        'none' => [null, null],
        'latitudeOnly' => [10.0, null],
    ])
        ->and(Schema::hasColumn(Table::ADDRESSES, 'latitude_old'))->toBeFalse()
        ->and(Schema::hasColumn(Table::ADDRESSES, 'longitude_old'))->toBeFalse()
        ->and(Schema::hasIndex(Table::ADDRESSES, ['latitude', 'longitude']))->toBeTrue();
});

it('keeps the old columns when a value doesn’t convert', function () {
    $converted = convertAddressCoordinates([
        'valid' => ['50.5', '7.25'],
        'text' => ['north', 'east'],
        'outOfRange' => ['95', '-181'],
        'twoPoints' => ['1.2.3', '1-2'],
        'exponent' => ['1e2', '999999999999'],
    ]);

    expect($converted)->toBe([
        'valid' => [50.5, 7.25],
        'text' => [null, null],
        'outOfRange' => [null, null],
        'twoPoints' => [null, null],
        'exponent' => [null, null],
    ])
        ->and(DB::table(Table::ADDRESSES)->where('organization', 'text')->value('latitude_old'))->toBe('north')
        ->and(DB::table(Table::ADDRESSES)->where('organization', 'outOfRange')->value('longitude_old'))->toBe('-181')
        ->and(Schema::hasIndex(Table::ADDRESSES, ['latitude', 'longitude']))->toBeTrue();
});

it('leaves numeric columns alone', function () {
    Address::factory()->create(['latitude' => 12.5, 'longitude' => 1]);

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_28_000000_convert_address_coordinates_to_numbers.php';
    $migration->up();

    expect(Schema::hasColumn(Table::ADDRESSES, 'latitude_old'))->toBeFalse()
        ->and((float) DB::table(Table::ADDRESSES)->value('latitude'))->toBe(12.5);
});

it('finishes a run that stopped after renaming the old columns', function () {
    $id = Address::factory()->create()->id;

    Schema::table(Table::ADDRESSES, function (Blueprint $table): void {
        $table->dropIndex(Schema::indexName(Table::ADDRESSES, ['latitude', 'longitude']));
        $table->dropColumn(['latitude', 'longitude']);
    });
    Schema::table(Table::ADDRESSES, function (Blueprint $table): void {
        $table->string('latitude_old')->nullable();
        $table->string('longitude')->nullable();
    });
    DB::table(Table::ADDRESSES)->where('id', $id)->update(['latitude_old' => '12.5', 'longitude' => '-3']);

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_28_000000_convert_address_coordinates_to_numbers.php';
    $migration->up();

    $row = DB::table(Table::ADDRESSES)->where('id', $id)->first();

    expect([(float) $row->latitude, (float) $row->longitude])->toBe([12.5, -3.0])
        ->and(Schema::hasColumn(Table::ADDRESSES, 'latitude_old'))->toBeFalse()
        ->and(Schema::hasColumn(Table::ADDRESSES, 'longitude_old'))->toBeFalse()
        ->and(Schema::hasIndex(Table::ADDRESSES, ['latitude', 'longitude']))->toBeTrue();
});

it('finishes a run that stopped after adding the numeric columns', function () {
    $id = Address::factory()->create()->id;

    Schema::table(Table::ADDRESSES, fn (Blueprint $table) => $table->dropIndex(Schema::indexName(Table::ADDRESSES, ['latitude', 'longitude'])));
    Schema::table(Table::ADDRESSES, function (Blueprint $table): void {
        $table->string('latitude_old')->nullable();
        $table->string('longitude_old')->nullable();
    });
    DB::table(Table::ADDRESSES)->where('id', $id)->update(['latitude_old' => '12.5', 'longitude_old' => '-3']);

    $migration = require dirname(__DIR__, 4).'/src/Database/Migrations/2026_12_28_000000_convert_address_coordinates_to_numbers.php';
    $migration->up();

    $row = DB::table(Table::ADDRESSES)->where('id', $id)->first();

    expect([(float) $row->latitude, (float) $row->longitude])->toBe([12.5, -3.0])
        ->and(Schema::hasColumn(Table::ADDRESSES, 'latitude_old'))->toBeFalse()
        ->and(Schema::hasIndex(Table::ADDRESSES, ['latitude', 'longitude']))->toBeTrue();
});
