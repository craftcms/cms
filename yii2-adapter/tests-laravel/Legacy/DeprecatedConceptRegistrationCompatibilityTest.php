<?php

declare(strict_types=1);

use craft\base\Event as YiiEvent;
use craft\elements\Category;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use craft\events\RegisterCpNavItemsEvent;
use craft\gql\ArgumentManager as LegacyArgumentManager;
use craft\services\Categories as LegacyCategories;
use craft\services\Elements as LegacyElements;
use craft\services\Globals as LegacyGlobals;
use craft\services\UserPermissions as LegacyUserPermissions;
use craft\web\twig\variables\Cp as CpVariable;
use CraftCms\Cms\Element\ElementTypes;
use CraftCms\Cms\Gql\GqlArguments;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Yii2Adapter\DeprecatedConcepts;
use CraftCms\Yii2Adapter\Policies\CategoryPolicy;
use CraftCms\Yii2Adapter\Policies\GlobalSetPolicy;
use CraftCms\Yii2Adapter\Policies\TagPolicy;
use Illuminate\Support\Collection;

afterEach(function (): void {
    DeprecatedConcepts::resetSupport();
    YiiEvent::off(LegacyElements::class, LegacyElements::EVENT_REGISTER_ELEMENT_TYPES);
    YiiEvent::off(LegacyArgumentManager::class, LegacyArgumentManager::EVENT_DEFINE_GQL_ARGUMENT_HANDLERS);
    YiiEvent::off(LegacyUserPermissions::class, LegacyUserPermissions::EVENT_REGISTER_PERMISSIONS);
    YiiEvent::off(CpVariable::class, CpVariable::EVENT_REGISTER_CP_NAV_ITEMS);
});

it('reuses legacy element policies only within the current scope', function (string $class): void {
    $policy = app($class);
    expect(app($class))->toBe($policy);

    app()->forgetScopedInstances();

    expect(app($class))->not->toBe($policy);
})->with([CategoryPolicy::class, GlobalSetPolicy::class, TagPolicy::class]);

it('finalizes registrations added by deprecated concepts after the early bridge setup', function (): void {
    new ReflectionProperty(DeprecatedConcepts::class, 'supportsCategories')->setValue(null, true);
    new ReflectionProperty(DeprecatedConcepts::class, 'supportsGlobalSets')->setValue(null, true);
    new ReflectionProperty(DeprecatedConcepts::class, 'supportsTags')->setValue(null, true);
    YiiEvent::off(LegacyElements::class, LegacyElements::EVENT_REGISTER_ELEMENT_TYPES);
    YiiEvent::off(LegacyArgumentManager::class, LegacyArgumentManager::EVENT_DEFINE_GQL_ARGUMENT_HANDLERS);
    YiiEvent::off(LegacyUserPermissions::class, LegacyUserPermissions::EVENT_REGISTER_PERMISSIONS);
    DeprecatedConcepts::bootYiiEvents();

    $categories = Craft::$app->getCategories();
    $globals = Craft::$app->getGlobals();

    Craft::$app->set('categories', Mockery::mock(LegacyCategories::class, function ($mock): void {
        $mock->shouldReceive('getAllGroups')->andReturn([(object) [
            'name' => 'News',
            'uid' => 'news',
        ]]);
    }));
    Craft::$app->set('globals', Mockery::mock(LegacyGlobals::class, function ($mock): void {
        $mock->shouldReceive('getAllSets')->andReturn([(object) [
            'name' => 'Company',
            'uid' => 'company',
        ]]);
    }));

    app()->instance(Plugins::class, Mockery::mock(Plugins::class, function ($mock): void {
        $mock->shouldReceive('getAllPlugins')->andReturn([]);
    }));
    app()->instance(Utilities::class, Mockery::mock(Utilities::class, function ($mock): void {
        $mock->shouldReceive('getAllUtilityTypes')->andReturn(Collection::make());
    }));
    UserGroups::shouldReceive('getAllGroups')->andReturn(Collection::make());
    Sites::shouldReceive('isMultiSite')->andReturnFalse();
    Sections::shouldReceive('getAllSections')->andReturn(Collection::make());
    Volumes::shouldReceive('getAllVolumes')->andReturn(Collection::make());

    try {
        LegacyElements::finalizeRegistrationEvents();
        LegacyUserPermissions::finalizeRegistrationEvents();

        $permissionKeys = app(UserPermissions::class)->getAllPermissions()
            ->flatMap->permissions
            ->pluck('key');

        expect(app(ElementTypes::class)->types())
            ->toContain(Category::class, GlobalSet::class, Tag::class)
            ->and(app(GqlArguments::class)->handlers())
            ->toHaveKeys(['relatedToCategories', 'relatedToTags'])
            ->and($permissionKeys)
            ->toContain('viewCategories:news', 'editGlobalSet:company');
    } finally {
        Craft::$app->set('categories', $categories);
        Craft::$app->set('globals', $globals);
    }
});

it('adds Globals and Categories after the last content item inside a nav group', function (): void {
    new ReflectionProperty(DeprecatedConcepts::class, 'supportsCategories')->setValue(null, true);
    new ReflectionProperty(DeprecatedConcepts::class, 'supportsGlobalSets')->setValue(null, true);
    YiiEvent::off(CpVariable::class, CpVariable::EVENT_REGISTER_CP_NAV_ITEMS);
    DeprecatedConcepts::bootYiiEvents();

    $categories = Craft::$app->getCategories();
    $globals = Craft::$app->getGlobals();

    Craft::$app->set('categories', Mockery::mock(LegacyCategories::class, function ($mock): void {
        $mock->shouldReceive('getEditableGroupIds')->andReturn([1]);
    }));
    Craft::$app->set('globals', Mockery::mock(LegacyGlobals::class, function ($mock): void {
        $mock->shouldReceive('getEditableSets')->andReturn([(object) ['name' => 'Company']]);
    }));

    $event = new RegisterCpNavItemsEvent(['navItems' => [
        ['label' => 'Dashboard', 'url' => 'dashboard'],
        ['label' => 'Content', 'group' => true, 'url' => null, 'subnav' => [
            ['label' => 'Entries', 'href' => 'content/entries'],
            ['label' => 'Assets', 'href' => 'assets'],
        ]],
        ['label' => 'Administration', 'group' => true, 'url' => null, 'subnav' => [
            ['label' => 'Settings', 'href' => 'settings'],
        ]],
    ]]);

    try {
        YiiEvent::trigger(CpVariable::class, CpVariable::EVENT_REGISTER_CP_NAV_ITEMS, $event);
    } finally {
        Craft::$app->set('categories', $categories);
        Craft::$app->set('globals', $globals);
    }

    expect(array_column($event->navItems, 'label'))->toBe(['Dashboard', 'Content', 'Administration'])
        ->and(array_column($event->navItems[1]['subnav'], 'label'))->toBe(['Entries', 'Globals', 'Categories', 'Assets']);
});
