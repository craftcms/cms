<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;
use Illuminate\Support\Facades\DB;

uses(DatabaseTestCase::class);

test('cachedResult', function(): void {
    $query = User::find();
    expect($query->getCachedResult())->toBeNull();

    $query->setCachedResult([]);

    expect($query->getCachedResult())->toBe([]);

    $query->clearCachedResult();

    expect($query->getCachedResult())->toBeNull();
});

test('collect', function(): void {
    expect(User::find()->collect())->toBeInstanceOf(ElementCollection::class);
});

test('scalar', function(): void {
    $id = UserModel::factory()->create()->id;

    expect(User::find()->id($id)->select('elements.id')->scalar())->toBe($id)
        ->and(User::find()->id($id)->scalar())->toBe(array_values(User::find()->id($id)->asArray()->one())[0]);
});

test('column', function(): void {
    $users = UserModel::factory()->count(2)->create();
    $ids = $users->pluck('id')->all();

    expect(User::find()->id($ids)->select(['elements.uid', 'elements.id'])->orderBy('elements.id')->column())
        ->toBe(DB::table('elements')->whereIn('id', $ids)->orderBy('id')->pluck('uid')->all())
        ->toHaveCount(2)
        ->and(User::find()->id($ids)->select(['elements.id'])->orderBy('elements.id')->column())->toBe($ids);
});

test('addOrderBy', function(): void {
    // No exception
    $this->expectNotToPerformAssertions();
    User::find()->select('id')->addOrderBy(['id', SORT_ASC]);
});

test('andWhere', function(): void {
    [$x, $y, $z] = UserModel::factory()->count(3)->create()->pluck('id')->all();

    expect(User::find()->status(null)->id(999999999)->andWhere(['or', ['elements.id' => $x], ['elements.id' => $y]])->ids())->toBe([])
        ->and(User::find()->status(null)->id([$x, $z])->andWhere(['or', ['elements.id' => $x], ['elements.id' => $y]])->ids())->toBe([$x]);
});

test('filterWhere', function(): void {
    [$x, $y, $z] = UserModel::factory()->count(3)->create()->pluck('id')->all();

    expect(User::find()->status(null)->id(999999999)->filterWhere(['or', ['elements.id' => $x], ['elements.id' => $y]])->ids())->toBe([])
        ->and(User::find()->status(null)->id([$x, $z])->where('elements.id', $z)->filterWhere(['or', ['elements.id' => $x], ['elements.uid' => null]])->ids())->toBe([$x])
        ->and(User::find()->status(null)->id([$x, $z])->where('elements.id', $z)->filterWhere(['elements.uid' => null])->ids())->toBe([$z]);
});

test('andFilterWhere', function(): void {
    [$x, $y, $z] = UserModel::factory()->count(3)->create()->pluck('id')->all();

    expect(User::find()->status(null)->id(999999999)->andFilterWhere(['or', ['elements.id' => $x], ['elements.id' => $y]])->ids())->toBe([])
        ->and(User::find()->status(null)->id([$x, $z])->andFilterWhere(['or', ['elements.id' => $x], ['elements.uid' => null]])->ids())->toBe([$x]);
});

test('orFilterWhere', function(): void {
    [$x, $y, $z] = UserModel::factory()->count(3)->create()->pluck('id')->all();

    expect(User::find()->status(null)->id(999999999)->where('elements.id', $z)->orFilterWhere(['or', ['elements.id' => $x], ['elements.id' => $y]])->ids())->toBe([])
        ->and(User::find()->status(null)->id([$x, $y])->where('elements.id', $z)->orFilterWhere(['or', ['elements.id' => $x], ['elements.uid' => null]])->ids())->toBe([$x]);
});
