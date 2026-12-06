<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Jobs\DelocalizeRelations;
use CraftCms\Cms\Element\Jobs\LocalizeRelations;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Json;
use Illuminate\Support\Facades\Queue;

it('updates existing relations only when the field starts or stops localizing them', function (string $oldMethod, string $newMethod, ?string $expectedJob) {
    Fields::saveField($field = Fields::createField([
        'type' => Entries::class,
        'name' => 'Related',
        'handle' => 'related',
        'translationMethod' => $oldMethod,
    ]));

    Queue::fake();

    $field = Fields::getFieldById($field->id);
    $field->name = 'Related entries';
    $field->translationMethod = $newMethod;
    expect(Fields::saveField($field))->toBeTrue(Json::encode($field->errors()->toArray()));

    $pushed = array_map(
        fn (string $job) => count(Queue::pushed($job)),
        [LocalizeRelations::class => LocalizeRelations::class, DelocalizeRelations::class => DelocalizeRelations::class],
    );

    expect(array_filter($pushed))->toBe($expectedJob ? [$expectedJob => 1] : []);
})->with([
    'none to site' => ['none', 'site', LocalizeRelations::class],
    'site to none' => ['site', 'none', DelocalizeRelations::class],
    'site unchanged' => ['site', 'site', null],
    'site to language' => ['site', 'language', null],
    'none unchanged' => ['none', 'none', null],
]);

it('localizes relations only when the field is translatable', function () {
    Fields::saveField($field = Fields::createField([
        'type' => Entries::class,
        'name' => 'Related',
        'handle' => 'related',
        'translationMethod' => 'none',
    ]));
    Fields::refreshFields();

    $field = Fields::getFieldById($field->id);
    expect($field->localizeRelations())->toBeFalse();

    $field->translationMethod = 'site';
    expect($field->localizeRelations())->toBeTrue();
});
