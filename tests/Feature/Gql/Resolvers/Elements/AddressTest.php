<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address as AddressElement;
use CraftCms\Cms\Address\Models\Address as AddressModel;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\AddressQuery;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\Address;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\Users;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(UserElement::findOne());
    app(Gql::class)->flushCaches();
});

it('returns null for a single address when no addresses are accessible on Solo', function (): void {
    Edition::set(Edition::Solo);
    $schema = new GqlSchema(['scope' => ['usergroups.solo:read']]);

    $result = app(Gql::class)->executeQuery($schema, '{ address { id } addresses { id } addressCount }');

    expect($result)->toBe(['data' => ['address' => null, 'addresses' => [], 'addressCount' => 0]]);
});

it('returns empty collection when schema has no concrete user group access', function (): void {
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ['usergroups.everyone:read'],
    ]));

    $result = Address::prepareQuery(null, []);

    expect($result)->toBeInstanceOf(ElementCollection::class)
        ->and($result)->toBeEmpty();
});

it('returns an AddressQuery for top-level resolution when schema grants access to a user group', function (): void {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(AddressQuery::class);
});

it('restricts top-level results to addresses owned by users in allowed groups', function (): void {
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

it('applies arguments as method calls on the query', function (): void {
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

it('returns preloaded data when source field is not an element query', function (): void {
    $preloaded = collect([
        (object) ['id' => 1],
        (object) ['id' => 2],
    ]);

    $source = new stdClass;
    $source->addresses = $preloaded;

    $result = Address::prepareQuery($source, [], 'addresses');

    expect($result)->toBe($preloaded);
});

it('reads from source field for relational resolution', function (): void {
    $source = new stdClass;
    $source->addresses = AddressElement::find();

    $result = Address::prepareQuery($source, [], 'addresses');

    expect($result)->toBeInstanceOf(AddressQuery::class);
});

it('ignores null argument values without throwing', function (): void {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = Address::prepareQuery(null, [
        'nonExistentMethod' => null,
    ]);

    expect($query)->toBeInstanceOf(AddressQuery::class);
});

it('throws a GqlException for an argument with a value that isn’t a query param', function (): void {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    Address::prepareQuery(null, [
        'nonExistentMethod' => 'some_value',
    ]);
})->throws(GqlException::class);

it('only lets arguments set query params', function (string $key): void {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    Address::prepareQuery(null, [$key => 'not valid SQL (']);
})->with(['whereRaw', 'WhereRaw', 'orderByRaw', 'delete', 'pluck', 'with'])->throws(GqlException::class);

it('filters addresses by their address fields through the schema', function (): void {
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
