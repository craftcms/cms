<?php

declare(strict_types=1);

use craft\elements\GlobalSet;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Yii2Adapter\Policies\GlobalSetPolicy;
use CraftCms\Yii2Adapter\Tests\TestCase;
use Illuminate\Support\Str;

uses(TestCase::class);

it('only lets users with the global set permission save it', function(): void {
    $globalSet = new GlobalSet(['uid' => Str::uuid()->toString()]);
    $otherGlobalSet = new GlobalSet(['uid' => Str::uuid()->toString()]);
    $user = Mockery::mock(User::class)->makePartial();
    $user->shouldReceive('can')->andReturnUsing(fn(string $permission): bool => $permission === "editGlobalSet:$globalSet->uid");
    $policy = new GlobalSetPolicy();

    expect($policy->save($user, $globalSet))->toBeTrue()
        ->and($globalSet->canSave($user))->toBeTrue()
        ->and($policy->save($user, $otherGlobalSet))->toBeFalse()
        ->and($otherGlobalSet->canSave($user))->toBeFalse();
});
