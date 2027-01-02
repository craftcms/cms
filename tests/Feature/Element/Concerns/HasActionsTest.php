<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Actions\ClientAction;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Duplicate;
use CraftCms\Cms\Element\Actions\SetStatus;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Events\ElementActionsResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\Event;

function extractActionTypes(array $actions): array
{
    return array_map(fn ($action) => match (true) {
        $action instanceof ClientAction => $action->key,
        is_array($action) => $action['type'],
        default => $action,
    }, $actions);
}

test('includes default actions', function (): void {
    $actions = Entry::actions('all');
    $actionTypes = extractActionTypes($actions);

    expect($actionTypes)->toContain(Duplicate::class)
        ->and($actionTypes)->toContain('edit')
        ->and($actionTypes)->toContain('view')
        ->and($actionTypes)->toContain(Delete::class);
});

test('includes SetStatus for elements with status support', function (): void {
    // Entry has status support via includeSetStatusAction returning true
    $actions = Entry::actions('all');
    $actionTypes = extractActionTypes($actions);

    expect($actionTypes)->toContain(SetStatus::class);
});

test('defineActions merges with default actions', function (): void {
    $class = new class extends Element
    {
        protected static function defineActions(string $source): array
        {
            return [Foo::class];
        }
    };

    expect($class::actions('all'))->toContain(Foo::class);
});

test('ElementActionsResolving event allows adding custom actions', function (): void {
    Event::listen(function (ElementActionsResolving $event): void {
        if ($event->elementType === Entry::class) {
            $event->actions[] = CustomAction::class;
        }
    });

    $actions = Entry::actions('all');
    $actionTypes = extractActionTypes($actions);

    expect($actionTypes)->toContain(CustomAction::class);
});

class CustomAction {}
class Foo {}
