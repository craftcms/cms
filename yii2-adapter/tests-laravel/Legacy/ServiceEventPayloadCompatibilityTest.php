<?php

declare(strict_types=1);

use craft\events\FieldLayoutEvent;
use craft\services\Fields;
use CraftCms\Cms\Field\Events\FieldLayoutDeleted;
use CraftCms\Cms\Field\Events\FieldLayoutDeleting;
use CraftCms\Cms\Field\Events\FieldLayoutSaved;
use CraftCms\Cms\Field\Events\FieldLayoutSaving;
use CraftCms\Cms\FieldLayout\FieldLayout;

it('passes the field layout to legacy field layout event handlers', function (string $name, string $eventClass, bool $isNew): void {
    $layout = new FieldLayout();
    $received = null;
    $handler = function (FieldLayoutEvent $event) use (&$received): void {
        $received = $event;
    };
    $service = Craft::$app->getFields();
    $service->on($name, $handler);

    try {
        event($isNew ? new $eventClass($layout, true) : new $eventClass($layout));
    } finally {
        $service->off($name, $handler);
    }

    expect($received?->layout)->toBe($layout)
        ->and($received->isNew)->toBe($isNew);
})->with([
    'before save' => [Fields::EVENT_BEFORE_SAVE_FIELD_LAYOUT, FieldLayoutSaving::class, true],
    'after save' => [Fields::EVENT_AFTER_SAVE_FIELD_LAYOUT, FieldLayoutSaved::class, true],
    'before delete' => [Fields::EVENT_BEFORE_DELETE_FIELD_LAYOUT, FieldLayoutDeleting::class, false],
    'after delete' => [Fields::EVENT_AFTER_DELETE_FIELD_LAYOUT, FieldLayoutDeleted::class, false],
]);
