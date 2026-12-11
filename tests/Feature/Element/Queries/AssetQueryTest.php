<?php

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Asset as AssetModel;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\User\Elements\User;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;

use function Pest\Laravel\actingAs;

test('editable/savable returns 0 when having no access', function (string $method) {
    actingAs(User::find()->one());

    Edition::set(Edition::Pro);

    AssetModel::factory()->create();

    expect(assetQuery()->$method()->count())->toBe(1);

    actingAs(CraftCms\Cms\User\Models\User::factory()->createElement());

    // Access to nothing
    expect(assetQuery()->$method()->count())->toBe(0);
})->with([
    'editable',
    'savable',
]);

test('it adds the volume as a cache tag', function () {
    ElementCaches::startCollectingCacheInfo();

    $asset = AssetModel::factory()->create();

    assetQuery()->volumeId($asset->volumeId)->all();

    /** @var TagDependency $dependency */
    $dependency = ElementCaches::stopCollectingCacheInfo()[0];

    expect($dependency->tags)->toContain('element::'.Asset::class.'::volume:'.$asset->volumeId);
});

test('size accepts nested param values', function (mixed $size, array $expected) {
    foreach ([400, 1_000, 2_000, 3_000, 4_000] as $bytes) {
        AssetModel::factory()->create(['size' => $bytes]);
    }

    expect(assetQuery()->size($size)->orderBy('size')->pluck('size')->all())->toBe($expected);
})->with([
    'or of ranges' => [['or', ['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [1_000, 3_000]],
    'ranges without an operator' => [[['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [1_000, 3_000]],
    'and of ranges' => [['and', ['or', '< 1500', '> 3500'], ['or', '< 500', '> 2500']], [400, 4_000]],
    'not of ranges' => [['not', ['and', '>= 500', '< 1500'], ['and', '>= 2500', '< 3500']], [400, 2_000, 4_000]],
    'flat values' => [['and', '>= 1000', '< 3000'], [1_000, 2_000]],
]);
