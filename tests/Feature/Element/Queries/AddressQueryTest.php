<?php

use CraftCms\Cms\Address\Enums\DistanceUnit;
use CraftCms\Cms\Address\Models\Address;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use Illuminate\Support\Facades\DB;

it('queries addresses', function () {
    Address::factory()->create();

    expect(new AddressQuery()->count())->toBe(1);
});

test('field(false) only returns addresses with no field', function () {
    $field = Field::factory()->create([
        'type' => Addresses::class,
    ]);

    Fields::refreshFields();

    $userAddress = Address::factory()->create([
        'primaryOwnerId' => Entry::factory()->create()->id,
    ]);

    $owner = Entry::factory()->create();
    $nested = Address::factory()->create([
        'primaryOwnerId' => $owner->id,
        'fieldId' => $field->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)
        ->insert([
            'elementId' => $nested->id,
            'ownerId' => $owner->id,
            'sortOrder' => 1,
        ]);

    expect(new AddressQuery()->field(false)->ids())->toEqualCanonicalizing([$userAddress->id]);
});

test('field(false) with an owner returns the owner’s addresses outside any field', function () {
    $field = Field::factory()->create([
        'type' => Addresses::class,
    ]);

    Fields::refreshFields();

    $owner = Entry::factory()->create();
    $ownAddress = Address::factory()->create([
        'primaryOwnerId' => $owner->id,
    ]);
    $fieldAddress = Address::factory()->create([
        'primaryOwnerId' => $owner->id,
        'fieldId' => $field->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)
        ->insert([
            'elementId' => $fieldAddress->id,
            'ownerId' => $owner->id,
            'sortOrder' => 1,
        ]);

    expect(new AddressQuery()->field(false)->ownerId($owner->id)->ids())->toEqual([$ownAddress->id])
        ->and(new AddressQuery()->fieldId($field->id)->ownerId($owner->id)->ids())->toEqual([$fieldAddress->id]);
});

it('queries by properties', function (string $property, mixed $value, mixed $param, int $expectedCount) {
    Address::factory()->create([$property => 'bar']);
    Address::factory()->create([$property => $value]);

    expect(new AddressQuery()->{$property}($param)->count())->toBe($expectedCount);
})->with([
    'countryCode',
    'administrativeArea',
    'locality',
    'dependentLocality',
    'postalCode',
    'sortingCode',
    'organization',
    'organizationTaxId',
    'addressLine1',
    'addressLine2',
    'addressLine3',
    'lastName',
    'firstName',
    'fullName',
])->with([
    ['foo', 'foo', 1],
    ['foo', 'f*', 1],
    ['foo', 'not foo', 1],
    ['foo', ['not',  'foo'], 1],
    ['foo', ['foo', 'bar'], 2],
]);

test('owner() hydrates addresses with the given owner', function () {
    $field = Field::factory()->create(['type' => Addresses::class]);
    Fields::refreshFields();

    $owner = Entry::factory()->createElement();
    $fieldAddress = Address::factory()->create([
        'primaryOwnerId' => $owner->id,
        'fieldId' => $field->id,
    ]);

    DB::table(Table::ELEMENTS_OWNERS)->insert([
        'elementId' => $fieldAddress->id,
        'ownerId' => $owner->id,
        'sortOrder' => 1,
    ]);

    $address = new AddressQuery()->owner($owner)->fieldId($field->id)->one();

    expect($address->getOwner())->toBe($owner)
        ->and($address->getPrimaryOwner())->toBe($owner);
});

describe('distanceTo', function () {
    // The length of one degree along a great circle of a sphere with Earth’s mean radius (6,371,008.8 m)
    $degree = 6371008.8 * M_PI / 180;

    /**
     * Creates addresses with the given organizations and coordinates.
     *
     * @param  array<string, array{float|null, float|null}>  $coordinates
     */
    $createAddresses = function (array $coordinates): void {
        foreach ($coordinates as $name => [$latitude, $longitude]) {
            Address::factory()->create([
                'organization' => $name,
                'latitude' => $latitude,
                'longitude' => $longitude,
            ]);
        }
    };

    /** @return array<string, float> the distances to the addresses the query finds, nearest first */
    $distances = fn (array $distanceTo): array => new AddressQuery()
        ->distanceTo($distanceTo)
        ->orderBy('distance')
        ->get()
        ->mapWithKeys(fn ($address) => [$address->organization => $address->distance])
        ->all();

    it('calculates distances', function () use ($degree, $createAddresses, $distances) {
        $createAddresses([
            'east' => [0, 1],
            'north' => [1, 0],
            'same' => [0, 0],
            'opposite' => [0, 180],
            'none' => [null, null],
            'noLongitude' => [10, null],
        ]);

        $result = $distances(['latitude' => 0, 'longitude' => 0]);

        expect(array_keys($result))->toEqualCanonicalizing(['east', 'north', 'same', 'opposite'])
            ->and($result['east'])->toEqualWithDelta($degree, 0.01)
            ->and($result['north'])->toEqualWithDelta($degree, 0.01)
            ->and($result['same'])->toEqualWithDelta(0, 0.01)
            ->and($result['opposite'])->toEqualWithDelta(180 * $degree, 0.01);
    });

    it('narrows results by minimum and maximum distance', function () use ($degree, $createAddresses, $distances) {
        $createAddresses([
            'oneDegree' => [0, 1],
            'twoDegrees' => [0, 2],
            'threeDegrees' => [0, -3],
        ]);

        expect(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'max' => $degree - 1])))->toBe([])
            ->and(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'max' => $degree + 1])))->toBe(['oneDegree'])
            ->and(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'min' => $degree + 1])))->toBe(['twoDegrees', 'threeDegrees'])
            ->and(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'min' => '111196', 'max' => 2.5 * $degree])))->toBe(['twoDegrees']);
    });

    it('narrows results by distances in other units', function (DistanceUnit|string $unit, float $metersPerUnit) use ($degree, $createAddresses, $distances) {
        $createAddresses([
            'oneDegree' => [0, 1],
            'twoDegrees' => [0, 2],
        ]);

        $limit = fn (float $meters): float => $meters / $metersPerUnit;

        expect(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'max' => $limit($degree - 1), 'unit' => $unit])))->toBe([])
            ->and(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'max' => $limit($degree + 1), 'unit' => $unit])))->toBe(['oneDegree'])
            ->and(array_keys($distances(['latitude' => 0, 'longitude' => 0, 'min' => $limit($degree + 1), 'unit' => $unit])))->toBe(['twoDegrees']);
    })->with([
        'kilometers' => ['km', 1000],
        'miles' => ['mi', 1609.344],
        'feet' => ['ft', 0.3048],
        'nautical miles enum' => [DistanceUnit::NauticalMiles, 1852],
    ]);

    it('converts distances to other units', function () use ($degree, $createAddresses) {
        $createAddresses(['oneDegree' => [0, 1]]);

        $address = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0, 'unit' => 'mi'])->one();

        expect($address->distance)->toEqualWithDelta($degree, 0.01)
            ->and($address->getDistance())->toEqualWithDelta($degree, 0.01)
            ->and($address->getDistance('km'))->toEqualWithDelta($degree / 1000, 0.00001)
            ->and($address->getDistance('mi'))->toEqualWithDelta($degree / 1609.344, 0.00001)
            ->and($address->getDistance(DistanceUnit::Yards))->toEqualWithDelta($degree / 0.9144, 0.01)
            ->and(new AddressQuery()->one()->getDistance('km'))->toBeNull()
            ->and(fn () => $address->getDistance('furlongs'))->toThrow(InvalidArgumentException::class);
    });

    it('sets the distance on placeholder addresses', function () use ($degree, $createAddresses) {
        $createAddresses(['oneDegree' => [0, 1]]);

        $placeholder = new AddressQuery()->one();
        Elements::setPlaceholderElement($placeholder);

        $address = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0])->one();

        expect($address)->toBe($placeholder)
            ->and($address->distance)->toEqualWithDelta($degree, 0.01);

        $placeholder->distance = null;
        $address = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0])->cursor()->first();

        expect($address)->toBe($placeholder)
            ->and($address->distance)->toEqualWithDelta($degree, 0.01);
    });

    it('finds addresses across the antimeridian', function () use ($degree, $createAddresses, $distances) {
        $createAddresses([
            'acrossAntimeridian' => [0, -179.5],
            'sameSide' => [0, 178.5],
            'tooFar' => [0, 178],
        ]);

        $result = $distances(['latitude' => 0, 'longitude' => 179.5, 'max' => 1.2 * $degree]);

        expect(array_keys($result))->toEqualCanonicalizing(['acrossAntimeridian', 'sameSide'])
            ->and($result['acrossAntimeridian'])->toEqualWithDelta($degree, 0.01);
    });

    it('finds addresses across a pole', function () use ($degree, $createAddresses, $distances) {
        $createAddresses([
            'acrossPole' => [89.5, 180],
            'sameMeridian' => [88.7, 0],
            'tooFar' => [88, 0],
        ]);

        $result = $distances(['latitude' => 89.5, 'longitude' => 0, 'max' => 1.2 * $degree]);

        expect(array_keys($result))->toEqualCanonicalizing(['acrossPole', 'sameMeridian'])
            ->and($result['acrossPole'])->toEqualWithDelta($degree, 0.01);
    });

    it('orders, paginates and counts by distance', function () use ($createAddresses) {
        $createAddresses([
            'third' => [0, 3],
            'first' => [0, 1],
            'fourth' => [0, -4],
            'second' => [2, 0],
        ]);

        $query = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0])->orderBy('distance');

        expect($query->get()->pluck('organization')->all())->toBe(['first', 'second', 'third', 'fourth'])
            ->and(new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0])->orderBy('distance', 'desc')->limit(1)->get()->pluck('organization')->all())->toBe(['fourth'])
            ->and((clone $query)->offset(2)->limit(1)->get()->pluck('organization')->all())->toBe(['third'])
            ->and((clone $query)->count())->toBe(4)
            ->and((clone $query)->ids())->toHaveCount(4);
    });

    it('ignores coordinates written outside Craft that are out of range', function () use ($createAddresses, $distances) {
        $createAddresses([
            'valid' => [0, 1],
            'outOfRange' => [95, 0],
        ]);

        expect(array_keys($distances(['latitude' => 0, 'longitude' => 0])))->toBe(['valid']);
    });

    it('finds an address at the point itself with a maximum distance of 0', function () use ($createAddresses, $distances) {
        $createAddresses([
            'here' => [44.0473, -121.3338],
            'nearby' => [44.0473, -121.3337],
        ]);

        expect($distances(['latitude' => 44.0473, 'longitude' => -121.3338, 'max' => 0]))->toBe(['here' => 0.0]);
    });

    it('finds the same point written another way with a maximum distance of 0', function () use ($createAddresses, $distances) {
        $createAddresses([
            'antimeridian' => [0, -180],
            'pole' => [90, 50],
        ]);

        expect(array_keys($distances(['latitude' => 0, 'longitude' => 180, 'max' => 0])))->toBe(['antimeridian'])
            ->and(array_keys($distances(['latitude' => 90, 'longitude' => 0, 'max' => 0])))->toBe(['pole']);
    });

    it('selects the distance only with the default columns or by name', function () use ($degree, $createAddresses) {
        $createAddresses([
            'near' => [0, 1],
            'far' => [0, 3],
        ]);

        $query = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0, 'max' => 2 * $degree]);
        $near = new AddressQuery()->organization('near')->ids();

        expect(new AddressQuery()->whereIn('elements.id', (clone $query)->select('elements.id'))->ids())->toBe($near)
            ->and((clone $query)->pluck('distance')->all())->toEqualWithDelta([$degree], 0.01)
            ->and((clone $query)->select(['id', 'distance as d'])->asArray()->get()->all())
            ->sequence(fn ($row) => $row->toHaveKeys(['id', 'd'])->not->toHaveKey('distance'));
    });

    it('reverses the distance order with inReverse()', function () use ($createAddresses) {
        $createAddresses([
            'second' => [0, 2],
            'first' => [0, 1],
            'third' => [0, 3],
        ]);

        $query = new AddressQuery()->distanceTo(['latitude' => 0, 'longitude' => 0])->orderBy('distance');

        expect((clone $query)->inReverse()->get()->pluck('organization')->all())->toBe(['third', 'second', 'first']);
    });

    it('rejects invalid values', function (array $value) {
        new AddressQuery()->distanceTo($value)->all();
    })->throws(InvalidArgumentException::class)->with([
        'missing longitude' => [['latitude' => 0]],
        'latitude out of range' => [['latitude' => 91, 'longitude' => 0]],
        'longitude out of range' => [['latitude' => 0, 'longitude' => 181]],
        'unknown key' => [['latitude' => 0, 'longitude' => 0, 'radius' => 1000]],
        'negative max' => [['latitude' => 0, 'longitude' => 0, 'max' => -1]],
        'non-numeric min' => [['latitude' => 0, 'longitude' => 0, 'min' => '10km']],
        'NaN latitude' => [['latitude' => NAN, 'longitude' => 0]],
        'infinite longitude' => [['latitude' => 0, 'longitude' => INF]],
        'infinite max' => [['latitude' => 0, 'longitude' => 0, 'max' => INF]],
        'overflowing min' => [['latitude' => 0, 'longitude' => 0, 'min' => '1e309']],
        'max overflowing after unit conversion' => [['latitude' => 0, 'longitude' => 0, 'max' => 1e308, 'unit' => 'km']],
        'unknown unit' => [['latitude' => 0, 'longitude' => 0, 'max' => 10, 'unit' => 'furlongs']],
        'non-string unit' => [['latitude' => 0, 'longitude' => 0, 'max' => 10, 'unit' => 1000]],
    ]);
});
