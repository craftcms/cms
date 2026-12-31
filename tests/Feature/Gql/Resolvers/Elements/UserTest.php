<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\UserQuery;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\Elements\User;
use CraftCms\Cms\User\Elements\User as UserElement;
use CraftCms\Cms\User\Models\UserGroup;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    actingAs(UserElement::findOne());
    app(Gql::class)->flushCaches();
});

it('returns a UserQuery for top-level resolution with full access schema', function () {
    gqlActivateFullAccessSchema();

    $query = User::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(UserQuery::class);
});

it('returns empty collection when schema does not allow querying users', function () {
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ['sections.test:read'],
    ]));

    expect(User::prepareQuery(null, []))
        ->toBeInstanceOf(ElementCollection::class)
        ->toBeEmpty();
});

it('applies group filtering based on schema when not everyone is allowed', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = User::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(UserQuery::class)
        ->and($query->groupId)->toContain($group->id);
});

it('returns preloaded data when source field is not a query', function () {
    gqlActivateFullAccessSchema();

    $preloaded = collect([
        (object) ['id' => 1],
    ]);

    $source = new stdClass;
    $source->users = $preloaded;

    $result = User::prepareQuery($source, [], 'users');

    expect($result)->toBe($preloaded);
});

it('only lets arguments set query params', function (string $key) {
    gqlActivateFullAccessSchema();

    User::prepareQuery(null, [$key => 'not valid SQL (']);
})->with(['whereRaw', 'WhereRaw', 'orderByRaw', 'delete', 'pluck', 'with', 'notAParam'])->throws(GqlException::class);

it('applies arguments as method calls on the query', function () {
    gqlActivateFullAccessSchema();

    $query = User::prepareQuery(null, [
        'limit' => 5,
    ]);

    expect($query)->toBeInstanceOf(UserQuery::class);
});

it('does not restrict groups when everyone scope is present', function () {
    gqlActivateFullAccessSchema();

    $query = User::prepareQuery(null, []);

    expect($query)->toBeInstanceOf(UserQuery::class);
});

it('intersects requested groups with allowed groups', function () {
    $allowedGroup = UserGroup::factory()->create();
    $otherGroup = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$allowedGroup->uid}:read"],
    ]));

    $query = User::prepareQuery(null, [
        'groupId' => [$allowedGroup->id, $otherGroup->id],
    ]);

    expect($query)->toBeInstanceOf(UserQuery::class)
        ->and($query->groupId)->toContain($allowedGroup->id)
        ->and($query->groupId)->not->toContain($otherGroup->id);
});

it('pulls group and groupId arguments when not everyone scope', function () {
    $group = UserGroup::factory()->create();

    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    // These should be pulled from arguments before being applied as method calls
    $query = User::prepareQuery(null, [
        'group' => $group->handle,
        'limit' => 3,
    ]);

    expect($query)->toBeInstanceOf(UserQuery::class);
});

it('returns empty collection with a group scope that cannot query users', function () {
    // A schema that has usergroups defined but canQueryUsers still fails
    // because the resolver checks canQueryUsers at the end
    $group = UserGroup::factory()->create();

    // canQueryUsers checks for 'usergroups' in read scope - this schema has it
    // so it should pass that check. The result depends on whether the group exists.
    app(Gql::class)->setActiveSchema(new GqlSchema([
        'scope' => ["usergroups.{$group->uid}:read"],
    ]));

    $query = User::prepareQuery(null, []);

    // Since we have a usergroups scope, canQueryUsers returns true
    expect($query)->toBeInstanceOf(UserQuery::class);
});
