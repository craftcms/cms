<?php

declare(strict_types=1);

use CraftCms\Cms\Ui\Nodes\Block;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\Scope;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

it('marks only nodes that lay out with fields as field grid items', function () {
    $payload = app(UiResolver::class)->resolve(Ui::make([
        Heading::make('intro', 'Intro'),
        Separator::make('rule'),
        Scope::make('settings', [Heading::make('nested', 'Nested')], 'settings'),
        Block::make('section', [Heading::make('title', 'Title')]),
    ]), new UiContext)->jsonSerialize();

    [$heading, $separator, $scope, $block] = $payload['nodes'];

    expect($heading['gridItem'])->toBeTrue()
        ->and($separator)->not->toHaveKey('gridItem')
        ->and($scope)->not->toHaveKey('gridItem')
        ->and($scope['children'][0]['gridItem'])->toBeTrue()
        ->and($block)->not->toHaveKey('gridItem')
        ->and($block['children'][0]['gridItem'])->toBeTrue();
});
