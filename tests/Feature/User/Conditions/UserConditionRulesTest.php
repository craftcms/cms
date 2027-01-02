<?php

declare(strict_types=1);

use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Condition\Events\ConditionRulesResolving;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\User\Conditions\AdminConditionRule;
use CraftCms\Cms\User\Conditions\AffiliatedSiteConditionRule;
use CraftCms\Cms\User\Conditions\CredentialedConditionRule;
use CraftCms\Cms\User\Conditions\EmailConditionRule;
use CraftCms\Cms\User\Conditions\FirstNameConditionRule;
use CraftCms\Cms\User\Conditions\GroupConditionRule;
use CraftCms\Cms\User\Conditions\LastLoginDateConditionRule;
use CraftCms\Cms\User\Conditions\LastNameConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Conditions\UsernameConditionRule;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Cms\User\Models\UserGroup as UserGroupModel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

describe('AdminConditionRule', function (): void {
    it('keeps saved Admin rules after downgrading from Pro', function (Edition $edition, string|array $type): void {
        Event::listen(ConditionRulesResolving::class, function (ConditionRulesResolving $event) use ($type): void {
            if ($event->condition instanceof UserCondition) {
                $event->conditionRules = [$type];
            }
        });

        Edition::set(Edition::Pro);
        $condition = User::createCondition();
        $condition->addConditionRule(new AdminConditionRule(['value' => true]));
        $config = $condition->getConfig();

        Edition::set($edition);
        $restored = User::createCondition();
        $restored->setConditionRules($config['conditionRules']);

        expect($restored->matchElement(new User(['admin' => true])))->toBeTrue()
            ->and($restored->matchElement(new User(['admin' => false])))->toBeFalse()
            ->and($restored->getSelectableConditionRules())->toBeEmpty();
    })->with([Edition::Team, Edition::Solo])->with([
        'class name' => [AdminConditionRule::class],
        'config array' => [['class' => AdminConditionRule::class]],
    ]);

    it('matchElement returns true for admin user when value is true', function (): void {
        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AdminConditionRule::class);
        $rule->value = true;

        $admin = User::find()->admin(true)->one();

        expect($rule->matchElement($admin))->toBeTrue();
    });

    it('modifyQuery filters by admin status', function (bool $ruleValue, bool $expectedAdmin): void {
        UserModel::factory()->create(['admin' => false]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AdminConditionRule::class);
        $rule->value = $ruleValue;

        $query = User::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $results = $query->all();

        expect($results)->not->toBeEmpty();
        expect(collect($results)->every(fn (User $user) => $user->admin === $expectedAdmin))->toBeTrue();
    })->with([
        'filters to admins only' => [true, true],
        'filters to non-admins only' => [false, false],
    ]);
});

it('matchElement with text-based rules', function (string $ruleClass, string $factoryAttribute, string $factoryValue, string $ruleValue, bool $expected): void {
    $userModel = UserModel::factory()->create([$factoryAttribute => $factoryValue]);

    $condition = new UserCondition(User::class);
    $rule = $condition->createConditionRule($ruleClass);
    $rule->operator = '=';
    $rule->value = $ruleValue;

    $element = User::find()->id($userModel->id)->one();

    expect($rule->matchElement($element))->toBe($expected);
})->with([
    'email matches' => [EmailConditionRule::class, 'email', 'test@example.com', 'test@example.com', true],
    'email does not match' => [EmailConditionRule::class, 'email', 'other@example.com', 'test@example.com', false],
    'username matches' => [UsernameConditionRule::class, 'username', 'craftuser', 'craftuser', true],
    'username does not match' => [UsernameConditionRule::class, 'username', 'otheruser', 'craftuser', false],
    'first name matches' => [FirstNameConditionRule::class, 'firstName', 'Alice', 'Alice', true],
    'first name does not match' => [FirstNameConditionRule::class, 'firstName', 'Bob', 'Alice', false],
    'last name matches' => [LastNameConditionRule::class, 'lastName', 'Smith', 'Smith', true],
    'last name does not match' => [LastNameConditionRule::class, 'lastName', 'Jones', 'Smith', false],
]);

it('modifyQuery filters users by text-based rules', function (string $ruleClass, string $factoryAttribute, string $operator, string $ruleValue, string $matchFactoryValue, string $otherFactoryValue, string $expectedFieldValue): void {
    UserModel::factory()->create([$factoryAttribute => $matchFactoryValue]);
    UserModel::factory()->create([$factoryAttribute => $otherFactoryValue]);

    $condition = new UserCondition(User::class);
    $rule = $condition->createConditionRule($ruleClass);
    $rule->operator = $operator;
    $rule->value = $ruleValue;

    $query = User::find();
    $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

    $results = $query->all();

    expect($results)->toHaveCount(1);
    expect($results[0]->{$factoryAttribute})->toBe($expectedFieldValue);
})->with([
    'email exact match' => [EmailConditionRule::class, 'email', '=', 'findme@example.com', 'findme@example.com', 'notme@example.com', 'findme@example.com'],
    'username exact match' => [UsernameConditionRule::class, 'username', '=', 'targetuser', 'targetuser', 'anotheruser', 'targetuser'],
    'first name exact match' => [FirstNameConditionRule::class, 'firstName', '=', 'Charlie', 'Charlie', 'Diana', 'Charlie'],
    'last name begins with' => [LastNameConditionRule::class, 'lastName', 'bw', 'Will', 'Williams', 'Brown', 'Williams'],
]);

it('modifyQuery with contains operator finds partial matches', function (): void {
    UserModel::factory()->create(['email' => 'alice@craft.test']);
    UserModel::factory()->create(['email' => 'bob@other.test']);

    $condition = new UserCondition(User::class);
    $rule = $condition->createConditionRule(EmailConditionRule::class);
    $rule->operator = '**';
    $rule->value = 'craft.test';

    $query = User::find();
    $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

    $results = $query->all();

    expect($results)->toHaveCount(1);
    expect($results[0]->email)->toBe('alice@craft.test');
});

describe('GroupConditionRule', function (): void {
    beforeEach(function (): void {
        DB::table(Table::USERGROUPS)->delete();
        Edition::set(Edition::Pro);
    });

    it('isSelectable returns true when groups exist', function (): void {
        UserGroupModel::factory()->create();

        expect(GroupConditionRule::isSelectable())->toBeTrue();
    });

    it('isSelectable returns false when no groups exist', function (): void {
        expect(GroupConditionRule::isSelectable())->toBeFalse();
    });

    it('keeps saved User Group rules after every group is deleted', function (): void {
        $group = UserGroupModel::factory()->create();
        $condition = User::createCondition();
        $condition->addConditionRule(new GroupConditionRule(['values' => [$group->uid]]));
        $config = $condition->getConfig();

        DB::table(Table::USERGROUPS)->delete();
        UserGroups::refreshGroups();

        $restored = User::createCondition();
        $restored->setConditionRules($config['conditionRules']);
        $query = User::find();
        $restored->modifyQuery($query);

        expect(User::find()->count())->toBeGreaterThan(0)
            ->and($query->count())->toBe(0)
            ->and($restored->getConditionRules()->getRules())->toHaveCount(1)
            ->and(array_map(fn (ConditionRuleInterface $rule) => $rule::class, $restored->getSelectableConditionRules()))
            ->not->toContain(GroupConditionRule::class);
    });

    it('keeps saved “is not one of” User Group rules in “any” groups after every group is deleted', function (): void {
        $group = UserGroupModel::factory()->create();
        $config = ['operator' => 'or', 'rules' => [
            ['class' => GroupConditionRule::class, 'operator' => 'ni', 'values' => [$group->uid]],
            ['class' => EmailConditionRule::class, 'operator' => '=', 'value' => 'nobody@craft.test'],
        ]];

        DB::table(Table::USERGROUPS)->delete();
        UserGroups::refreshGroups();

        $condition = User::createCondition();
        $condition->setConditionRules($config);
        $query = User::find();
        $condition->modifyQuery($query);

        expect($query->count())->toBeGreaterThan(0)
            ->and($query->count())->toBe(User::find()->count());
    });

    it('matchElement returns true when user is in the specified group', function (): void {
        $group = UserGroupModel::factory()->create();
        $userModel = UserModel::factory()->create();
        $group->users()->attach($userModel);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(GroupConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$group->uid];

        $element = User::find()->id($userModel->id)->one();

        expect($rule->matchElement($element))->toBeTrue();
    });

    it('matchElement returns false when user is not in the specified group', function (): void {
        $group = UserGroupModel::factory()->create();
        $userModel = UserModel::factory()->create();

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(GroupConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$group->uid];

        $element = User::find()->id($userModel->id)->one();

        expect($rule->matchElement($element))->toBeFalse();
    });

    it('modifyQuery filters users by group', function (): void {
        $group = UserGroupModel::factory()->create();
        $inGroup = UserModel::factory()->create();
        $notInGroup = UserModel::factory()->create();
        $group->users()->attach($inGroup);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(GroupConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$group->uid];

        $query = User::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $results = $query->all();

        expect(collect($results)->pluck('id')->toArray())->toContain($inGroup->id);
        expect(collect($results)->pluck('id')->toArray())->not->toContain($notInGroup->id);
    });
});

describe('CredentialedConditionRule', function (): void {
    it('matchElement with credentialed rule', function (array $userAttributes, bool $ruleValue, bool $clearStatus, bool $expected): void {
        $userModel = UserModel::factory()->create($userAttributes);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(CredentialedConditionRule::class);
        $rule->value = $ruleValue;

        $query = User::find()->id($userModel->id);
        if ($clearStatus) {
            $query->status(null);
        }
        $element = $query->one();

        expect($rule->matchElement($element))->toBe($expected);
    })->with([
        'active user with true' => [['active' => true, 'pending' => false], true, false, true],
        'pending user with true' => [['active' => false, 'pending' => true], true, true, true],
        'inactive non-pending with true' => [['active' => false, 'pending' => false], true, true, false],
    ]);

    it('modifyQuery with value true returns active and pending users', function (): void {
        $activeUser = UserModel::factory()->create(['active' => true, 'pending' => false]);
        $pendingUser = UserModel::factory()->create(['active' => false, 'pending' => true]);
        $inactiveUser = UserModel::factory()->create(['active' => false, 'pending' => false]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(CredentialedConditionRule::class);
        $rule->value = true;

        $query = User::find()->status(null);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $resultIds = collect($query->all())->pluck('id')->toArray();

        expect($resultIds)->toContain($activeUser->id);
        expect($resultIds)->toContain($pendingUser->id);
        expect($resultIds)->not->toContain($inactiveUser->id);
    });

    it('modifyQuery with value false returns only inactive users', function (): void {
        $activeUser = UserModel::factory()->create(['active' => true, 'pending' => false]);
        $inactiveUser = UserModel::factory()->create(['active' => false, 'pending' => false]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(CredentialedConditionRule::class);
        $rule->value = false;

        $query = User::find()->status(null);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $resultIds = collect($query->all())->pluck('id')->toArray();

        expect($resultIds)->toContain($inactiveUser->id);
        expect($resultIds)->not->toContain($activeUser->id);
    });
});

describe('LastLoginDateConditionRule', function (): void {
    it('matchElement with LastLoginDateConditionRule', function (Closure $createUser, string $rangeType, bool $expected): void {
        $userModel = $createUser();

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(LastLoginDateConditionRule::class);
        $rule->rangeType = $rangeType;

        $element = User::find()->id($userModel->id)->one();

        expect($rule->matchElement($element))->toBe($expected);
    })->with([
        'notempty matches user with a last login date' => [fn () => UserModel::factory()->create(['lastLoginDate' => new DateTime('2025-06-15')]), 'notempty', true],
        'notempty does not match user without a last login date' => [fn () => UserModel::factory()->create(['lastLoginDate' => null]), 'notempty', false],
        'empty matches user without a last login date' => [fn () => UserModel::factory()->create(['lastLoginDate' => null]), 'empty', true],
    ]);

    it('modifyQuery filters users by last login date', function (): void {
        $loggedInUser = UserModel::factory()->create(['lastLoginDate' => new DateTime('2025-06-15')]);
        UserModel::factory()->create(['lastLoginDate' => null]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(LastLoginDateConditionRule::class);
        $rule->rangeType = 'notempty';

        $query = User::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $results = $query->all();

        expect($results)->toHaveCount(1);
        expect($results[0]->id)->toBe($loggedInUser->id);
    });
});

describe('AffiliatedSiteConditionRule', function (): void {
    it('matchElement returns true when user is affiliated with the specified site', function (): void {
        Site::factory()->create(['handle' => 'extraSite']);
        Sites::refreshSites();

        $primarySite = Sites::getPrimarySite();
        $userModel = UserModel::factory()->create(['affiliatedSiteId' => $primarySite->id]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AffiliatedSiteConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$primarySite->uid];

        $element = $userModel->asElement();

        expect($rule->matchElement($element))->toBeTrue();
    });

    it('matchElement returns false when user is not affiliated with the specified site', function (): void {
        Site::factory()->create(['handle' => 'extraSite']);
        Sites::refreshSites();

        $primarySite = Sites::getPrimarySite();
        $userModel = UserModel::factory()->create(['affiliatedSiteId' => $primarySite->id]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AffiliatedSiteConditionRule::class);
        $rule->operator = 'in';
        $rule->values = ['bogus-uid'];

        $element = $userModel->asElement();

        expect($rule->matchElement($element))->toBeFalse();
    });

    it('modifyQuery filters users by affiliated site', function (): void {
        $primarySite = Sites::getPrimarySite();

        $affiliated = UserModel::factory()->create(['affiliatedSiteId' => $primarySite->id]);
        $notAffiliated = UserModel::factory()->create(['affiliatedSiteId' => null]);

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AffiliatedSiteConditionRule::class);
        $rule->operator = 'in';
        $rule->values = [$primarySite->uid];

        $query = User::find();
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        $resultIds = collect($query->all())->pluck('id')->toArray();

        expect($resultIds)->toContain($affiliated->id);
        expect($resultIds)->not->toContain($notAffiliated->id);
    });

    it('modifyQuery excludes users affiliated with the selected sites', function (): void {
        $otherSite = Site::factory()->create(['handle' => 'extraSite']);
        Sites::refreshSites();
        $primarySite = Sites::getPrimarySite();

        $primaryUser = UserModel::factory()->create(['affiliatedSiteId' => $primarySite->id]);
        $otherUser = UserModel::factory()->create(['affiliatedSiteId' => $otherSite->id]);
        $unaffiliatedUser = UserModel::factory()->create(['affiliatedSiteId' => null]);
        $userIds = [$primaryUser->id, $otherUser->id, $unaffiliatedUser->id];

        $condition = new UserCondition(User::class);
        $rule = $condition->createConditionRule(AffiliatedSiteConditionRule::class);
        $rule->operator = 'ni';
        $rule->values = [$primarySite->uid];

        $query = User::find()->id($userIds);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->ids())->toEqualCanonicalizing([$otherUser->id, $unaffiliatedUser->id])
            ->and($rule->matchElement($unaffiliatedUser->asElement()))->toBeTrue();

        $rule->values = [$primarySite->uid, $otherSite->uid];

        $query = User::find()->id($userIds);
        $query->where(fn (Builder $builder) => $rule->modifyQuery($builder, $query));

        expect($query->ids())->toBe([$unaffiliatedUser->id]);
    });
});
