<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Http\Controllers\Utilities\AssetIndexesController;
use CraftCms\Cms\Support\Facades\AssetIndexer;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\AssetIndexes;

function assetIndexesUi(): array
{
    return app(UiResolver::class)->resolve(AssetIndexes::ui(), new UiContext)->jsonSerialize();
}

it('lists the indexing sessions above the form that starts one', function (): void {
    $volume = Volume::factory()->create();
    $session = AssetIndexer::createIndexingSession([Volumes::getVolumeById($volume->id)]);

    [$sessions, $form] = assetIndexesUi()['nodes'];

    expect($sessions['component'])->toBe('craft:asset-indexing-sessions')
        ->and(array_column($sessions['props']['sessions'], 'id'))->toBe([$session->id])
        ->and($form['component'])->toBe('craft:form')
        ->and($form['props']['action'])->toBe(action([AssetIndexesController::class, 'startIndexing']));
});

it('indexes every volume by default', function (): void {
    $volume = Volume::factory()->create();
    $values = assetIndexesUi()['values'];

    expect($values['volumes'])->toBe(['*'])
        ->and(collect(assetIndexesUi()['nodes'][1]['children'][0]['control']['props']['options'])->pluck('value'))
        ->toContain((string) $volume->id);
});
