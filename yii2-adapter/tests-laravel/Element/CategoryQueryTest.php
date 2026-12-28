<?php

declare(strict_types=1);

use craft\elements\Category;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\services\ProjectConfig as LegacyProjectConfig;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Structures;
use CraftCms\Yii2Adapter\DeprecatedConcepts;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\DB;

uses(DatabaseTestCase::class);

afterEach(function(): void {
    DeprecatedConcepts::resetSupport();
});

it('queries categories with staticStatuses enabled', function(): void {
    $this->artisan('craft:add-categories-support --force --no-interaction')->assertSuccessful();
    app(GeneralConfig::class)->staticStatuses = true;

    expect(Category::find()->all())->toBe([]);
});

it('remembers a deleted category’s parent after its descendants were deleted first', function(): void {
    $this->artisan('craft:add-categories-support --force --no-interaction')->assertSuccessful();
    app(ProjectConfig::class)
        ->onAdd(LegacyProjectConfig::PATH_CATEGORY_GROUPS . '.{uid}', fn($event) => Craft::$app->getCategories()->handleChangedCategoryGroup($event));

    $group = new CategoryGroup(['name' => 'Topics', 'handle' => 'topics']);
    $group->setSiteSettings([
        new CategoryGroup_SiteSettings(['siteId' => Sites::getPrimarySite()->id, 'hasUrls' => false]),
    ]);
    expect(Craft::$app->getCategories()->saveGroup($group))->toBeTrue();

    $categories = [];
    foreach (['Grandparent', 'Parent', 'Child'] as $i => $title) {
        $category = new Category(['groupId' => $group->id, 'title' => $title]);
        expect(Elements::saveElement($category))->toBeTrue();
        if ($parent = $categories[$i - 1] ?? null) {
            expect(Structures::append($parent->structureId, $category, $parent))->toBeTrue();
        }
        $categories[] = $category;
    }

    [$grandparent, $parent, $child] = Category::find()->id(array_map(fn(Category $category): ?int => $category->id, $categories))->all();

    expect(Elements::deleteElement($child))->toBeTrue()
        ->and(Elements::deleteElement($parent))->toBeTrue()
        ->and(DB::table('categories')->where('id', $parent->id)->value('parentId'))->toBe($grandparent->id);
});
