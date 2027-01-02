<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Support\Json;

use function CraftCms\Cms\renderString;

test('elements encode their attributes as JSON', function (): void {
    $model = EntryModel::factory()->create();
    $model->element->siteSettings()->update(['title' => 'Theories of life']);
    $entry = Entry::find()->id($model->id)->one();

    $fromPhp = json_encode($entry, JSON_THROW_ON_ERROR);
    $fromTwig = renderString('{{ entry|json_encode }}', ['entry' => $entry]);

    foreach ([$fromPhp, $fromTwig] as $json) {
        expect(Json::decode($json))
            ->toHaveKey('id', $entry->id)
            ->toHaveKey('uid', $entry->uid)
            ->toHaveKey('title', 'Theories of life');
    }
});
