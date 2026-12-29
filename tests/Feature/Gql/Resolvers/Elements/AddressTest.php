<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address as AddressElement;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\Address;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Users;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(UserElement::findOne());
    app(Gql::class)->flushCaches();
});

it('returns null for a single address when no addresses are accessible on Solo', function () {
    Edition::set(Edition::Solo);
    $schema = new GqlSchema(['scope' => ['usergroups.solo:read']]);

    $result = app(Gql::class)->executeQuery($schema, '{ address { id } addresses { id } addressCount }');

    expect($result)->toBe(['data' => ['address' => null, 'addresses' => [], 'addressCount' => 0]]);
});

it('returns empty collection when schema has no concrete user group access', function () {
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ['usergroups.everyone:read'],
    ]));

    $result = Address::prepareQuery(null, []);

    expect($result)->toBeInstanceOf(ElementCollection::class)
        ->and($result)->toBeEmpty();
});

it('returns an AddressQuery for top-level resolution when schema grants access to a user group', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(AddressQuery::class);
});

it('restricts top-level results to addresses owned by users in allowed groups', function () {
    $group = UserGroup::factory()->create();
    $allowedUser = UserModel::factory()->active()->createElement();
    $otherUser = UserModel::factory()->active()->createElement();

    app(Users::class)->assignUserToGroups($allowedUser->id, [$group->id]);

    $allowedAddress = AddressModel::factory()->create([
        'primaryOwnerId' => $allowedUser->id,
        'countryCode' => 'US',
    ]);
    AddressModel::factory()->create([
        'primaryOwnerId' => $otherUser->id,
        'countryCode' => 'CA',
    ]);

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, []);

    $addresses = $query->all();

    expect($query)->toBeInstanceOf(AddressQuery::class)
        ->and(array_map(fn (AddressElement $address) => $address->id, $addresses))->toBe([$allowedAddress->id]);
});

it('applies arguments as method calls on the query', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, [
        'countryCode' => 'US',
    ]);

    expect($query)->toBeInstanceOf(AddressQuery::class)
        ->and($query->countryCode)->toBe('US');
});

it('returns preloaded data when source field is not an element query', function () {
    $preloaded = collect([
        (object) ['id' => 1],
        (object) ['id' => 2],
    ]);

    $source = new stdClass;
    $source->addresses = $preloaded;

    $result = Address::prepareQuery($source, [], 'addresses');

    expect($result)->toBe($preloaded);
});

it('reads from source field for relational resolution', function () {
    $source = new stdClass;
    $source->addresses = AddressElement::find();

    $result = Address::prepareQuery($source, [], 'addresses');

    expect($result)->toBeInstanceOf(AddressQuery::class);
});

it('ignores null argument values without throwing', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, [
        'nonExistentMethod' => null,
    ]);

    expect($query)->toBeInstanceOf(AddressQuery::class);
});

it('throws BadMethodCallException for invalid non-null argument', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    Address::prepareQuery(null, [
        'nonExistentMethod' => 'some_value',
    ]);
})->throws(BadMethodCallException::class);

it('filters addresses by their address fields through the schema', function () {
    $group = UserGroup::factory()->create();
    $user = UserModel::factory()->active()->createElement();
    app(Users::class)->assignUserToGroups($user->id, [$group->id]);

    foreach (['Oslo' => '0150', 'Bergen' => '5003'] as $locality => $postalCode) {
        AddressModel::factory()->create([
            'primaryOwnerId' => $user->id,
            'countryCode' => 'NO',
            'locality' => $locality,
            'postalCode' => $postalCode,
        ]);
    }

    $schema = new GqlSchema(['scope' => ["usergroups.{$group->uid}:read"]]);
    $result = app(Gql::class)->executeQuery($schema, '{ addresses(locality: "Bergen") { locality postalCode } }');

    expect($result)->toBe(['data' => ['addresses' => [['locality' => 'Bergen', 'postalCode' => '5003']]]]);
});

it('queries addresses by distance with the distanceTo argument', function () {
    $group = UserGroup::factory()->create();
    $user = UserModel::factory()->active()->createElement();
    app(Users::class)->assignUserToGroups($user->id, [$group->id]);

    foreach (['far' => 3, 'near' => 1, 'tooFar' => 10] as $name => $longitude) {
        AddressModel::factory()->create([
            'primaryOwnerId' => $user->id,
            'organization' => $name,
            'latitude' => 0,
            'longitude' => $longitude,
        ]);
    }

    $result = app(Gql::class)->executeQuery(
        new GqlSchema(['scope' => ["usergroups.{$group->uid}:read"]]),
        '{ addresses(distanceTo: {latitude: 0, longitude: 0, max: 400000}, orderBy: "distance") { organization distance } }',
    );

    expect($result['errors'] ?? null)->toBeNull()
        ->and(array_column($result['data']['addresses'], 'organization'))->toBe(['near', 'far'])
        ->and($result['data']['addresses'][0]['distance'])->toEqualWithDelta(111195.08, 0.01);

    $result = app(Gql::class)->executeQuery(
        new GqlSchema(['scope' => ["usergroups.{$group->uid}:read"]]),
        '{ addresses(distanceTo: {latitude: 0, longitude: 0, max: 250, unit: mi}, orderBy: "distance") { organization km: distance(unit: km) m: distance } }',
    );

    expect($result['errors'] ?? null)->toBeNull()
        ->and(array_column($result['data']['addresses'], 'organization'))->toBe(['near', 'far'])
        ->and($result['data']['addresses'][0]['km'])->toEqualWithDelta(111.19508, 0.00001)
        ->and($result['data']['addresses'][0]['m'])->toEqualWithDelta(111195.08, 0.01);
});

it('keeps native fields when an address custom field has the same handle', function (string $handle, array $expected) {
    $field = FieldModel::factory()->create(['handle' => $handle, 'type' => PlainText::class]);
    FieldLayoutModel::factory()->forField($field)->create(['type' => AddressElement::class]);
    Fields::refreshFields();

    $result = app(Gql::class)->executeQuery(
        new GqlSchema(['scope' => ['usergroups.everyone:read']]),
        '{ __type(name: "Address") { fields { name type { name } args { name } } } }',
    );

    expect(collect($result['data']['__type']['fields'])->firstWhere('name', $handle))->toBe($expected);
})->with([
    'distance' => ['distance', ['name' => 'distance', 'type' => ['name' => 'Float'], 'args' => [['name' => 'unit']]]],
    'latitude' => ['latitude', ['name' => 'latitude', 'type' => ['name' => 'Float'], 'args' => []]],
    'longitude' => ['longitude', ['name' => 'longitude', 'type' => ['name' => 'Float'], 'args' => []]],
]);

it('requires a latitude and longitude in the distanceTo argument', function () {
    $result = app(Gql::class)->executeQuery(
        new GqlSchema(['scope' => ['usergroups.everyone:read']]),
        '{ addresses(distanceTo: {latitude: 0, max: 1000}) { id } }',
    );

    expect($result['errors'][0]['message'] ?? '')->toContain('longitude');
});
