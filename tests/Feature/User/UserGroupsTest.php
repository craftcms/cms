<?php

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Events\UserGroupDeleted;
use CraftCms\Cms\User\Events\UserGroupSaved;
use CraftCms\Cms\User\Models\UserGroup as UserGroupModel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    DB::table(Table::USERGROUPS)->delete();

    Edition::set(Edition::Pro);

    UserGroups::saveGroup($group = new UserGroup([
        'name' => 'Test group',
        'handle' => 'testGroup',
    ]));

    $this->group = $group;
});

it('can get all groups', function (): void {
    // Empty when solo
    Edition::set(Edition::Solo);
    expect(UserGroups::getAllGroups())->toBeEmpty();

    // TeamGroup when Team
    Edition::set(Edition::Team);
    expect(UserGroups::getAllGroups())->toHaveCount(1);
    expect(UserGroups::getAllGroups()->first()->name)->toBe('Team');

    // All groups when Pro
    Edition::set(Edition::Pro);
    expect(UserGroups::getAllGroups())->toHaveCount(2); // Initial + automatically created Team group
});

it('can get assignable groups', function (): void {
    // Empty when not logged in
    expect(UserGroups::getAssignableGroups())->toBeEmpty();

    $recipient = CraftCms\Cms\User\Models\User::factory()->createElement();
    $recipient->setGroups([$this->group]);

    expect(UserGroups::getAssignableGroups($recipient)->pluck('id'))->toContain($this->group->id);

    // All when admin
    actingAs(User::find()->admin()->one());
    expect(UserGroups::getAssignableGroups()->count())->toBeGreaterThan(0);

    // No group when user has no permissions to assign groups
    actingAs(CraftCms\Cms\User\Models\User::factory()->createElement());
    expect(UserGroups::getAssignableGroups())->toBeEmpty();
});

it('can get a group by id', function (): void {
    expect(UserGroups::getGroupById($this->group->id))->not()->toBeNull();
});

it('can get a group by uid', function (): void {
    expect(UserGroups::getGroupByUid($this->group->uid))->not()->toBeNull();
});

it('can get a group by handle', function (): void {
    expect(UserGroups::getGroupByHandle($this->group->handle))->not()->toBeNull();
});

it('does not save invalid groups', function (array $attributes, array $expectedErrors): void {
    $group = new UserGroup($attributes);
    $groupCount = UserGroupModel::count();

    expect(UserGroups::saveGroup($group))->toBeFalse()
        ->and($group->errors()->keys())->toEqualCanonicalizing($expectedErrors)
        ->and($group->id)->toBeNull()
        ->and($group->uid)->toBeNull()
        ->and(UserGroupModel::count())->toBe($groupCount);
})->with([
    'required values' => [[], ['name', 'handle']],
    'unique values' => [[
        'name' => 'Test group',
        'handle' => 'testGroup',
    ], ['name', 'handle']],
]);

it('can skip validation when saving a group', function (): void {
    $group = new UserGroup([
        'name' => 'Test group',
        'handle' => 'testGroup',
    ]);

    expect(UserGroups::saveGroup($group, runValidation: false))->toBeTrue()
        ->and($group->id)->not()->toBeNull()
        ->and($group->uid)->not()->toBeNull();
});

it('can get team group', function (): void {
    Edition::set(Edition::Team);

    expect(UserGroups::getTeamGroup())->not()->toBeNull();
});

it('saves changes to the team group without changing its identity', function (): void {
    Edition::set(Edition::Team);
    $group = UserGroups::getTeamGroup();
    $id = $group->id;
    $uid = $group->uid;
    $group->description = 'Updated description';

    expect(UserGroups::saveGroup($group))->toBeTrue()
        ->and($group->id)->toBe($id)
        ->and($group->uid)->toBe($uid)
        ->and(UserGroups::getGroupByUid($uid)->description)->toBe('Updated description');
});

it('creates a unique name and handle for the team group', function (): void {
    UserGroups::saveGroup(new UserGroup([
        'name' => 'Team',
        'handle' => 'team',
    ]));

    Edition::set(Edition::Team);

    expect(UserGroups::getTeamGroup()->name)->toBe('Team 2');
    expect(UserGroups::getTeamGroup()->handle)->toBe('team2');
});

it('can get groups by user id', function (): void {
    expect(UserGroups::getGroupsByUserId(User::find()->one()->id))->toBeEmpty();

    CraftCms\Cms\User\Models\User::firstOrFail()->userGroups()->attach($this->group->id);

    expect(UserGroups::getGroupsByUserId(User::find()->one()->id))->toHaveCount(1);
});

it('can delete a group by id', function (): void {
    expect(UserGroupModel::count())->toBe(1);

    UserGroups::deleteGroupById($this->group->id);

    expect(UserGroupModel::count())->toBe(0);
});

it('can delete a group', function (): void {
    expect(UserGroupModel::count())->toBe(1);

    UserGroups::deleteGroup($this->group);

    expect(UserGroupModel::count())->toBe(0);
});

it('only queries all groups once', function (): void {
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, Table::USERGROUPS)) {
            $queries++;
        }
    });

    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['testGroup'])
        ->and(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['testGroup'])
        ->and($queries)->toBe(1);
});

it('gets the current groups after they’re saved and deleted, including in event handlers', function (): void {
    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['testGroup']);

    $handlesDuringEvents = [];
    $listener = function () use (&$handlesDuringEvents): void {
        $handlesDuringEvents[] = UserGroups::getAllGroups()->pluck('handle')->all();
    };
    Event::listen(UserGroupSaved::class, $listener);
    Event::listen(UserGroupDeleted::class, $listener);

    UserGroups::saveGroup($group = new UserGroup(['name' => 'Another group', 'handle' => 'anotherGroup']));
    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['anotherGroup', 'testGroup']);

    $group->handle = 'renamedGroup';
    UserGroups::saveGroup($group);
    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['renamedGroup', 'testGroup']);

    UserGroups::deleteGroup($group);
    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['testGroup'])
        ->and($handlesDuringEvents)->toBe([
            ['anotherGroup', 'testGroup'],
            ['renamedGroup', 'testGroup'],
            ['testGroup'],
        ]);
});

it('gets groups changed by another process in the next operation', function (): void {
    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['testGroup']);

    DB::table(Table::USERGROUPS)->where('id', $this->group->id)->update(['handle' => 'changedGroup']);
    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect(UserGroups::getAllGroups()->pluck('handle')->all())->toBe(['changedGroup']);
});
