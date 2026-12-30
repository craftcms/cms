<?php

declare(strict_types=1);

use craft\elements\Tag;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Yii2Adapter\Policies\TagPolicy;
use CraftCms\Yii2Adapter\Tests\TestCase;

uses(TestCase::class);

afterEach(function(): void {
    app(Gql::class)->setActiveSchema(null);
});

it('only lets tags be saved outside of authenticated GraphQL requests', function(): void {
    $tag = new Tag();
    $user = Mockery::mock(User::class)->makePartial();
    $policy = new TagPolicy();

    // Outside of GraphQL
    expect($policy->save($user, $tag))->toBeTrue()
        ->and($tag->canSave($user))->toBeTrue();

    // GraphQL schema tokens
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => []]));
    expect($policy->save($user, $tag))->toBeTrue()
        ->and($tag->canSave($user))->toBeTrue();

    // Authenticated GraphQL requests, where tags would otherwise authorize changes to their nested elements
    app(Gql::class)->setActiveSchema(new GqlSchema(['scope' => [], 'user' => $user]));
    expect($policy->save($user, $tag))->toBeFalse()
        ->and($tag->canSave($user))->toBeFalse();
});
