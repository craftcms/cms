<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Events\ElementLifecycleDeleted;
use CraftCms\Cms\Element\Events\ElementLifecycleDeleting;
use CraftCms\Cms\Element\Events\ElementLifecyclePropagated;
use CraftCms\Cms\Element\Events\ElementLifecycleRestored;
use CraftCms\Cms\Element\Events\ElementLifecycleRestoring;
use CraftCms\Cms\Element\Events\ElementLifecycleSaved;
use CraftCms\Cms\Element\Events\ElementLifecycleSaving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());
    $entryModel = EntryModel::factory()->create();
    $this->entry = Entry::findOne($entryModel->id);
});

test('beforeSave triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleSaving $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->beforeSave(false);

    expect($triggered)->toBeTrue();
});

test('beforeSave event can prevent save', function (): void {
    Event::listen(function (ElementLifecycleSaving $event): void {
        $event->isValid = false;
    });

    // Prevent revision
    $this->entry->id = null;

    $result = $this->entry->beforeSave(false);

    expect($result)->toBeFalse();
});

test('beforeSave event receives isNew parameter', function (): void {
    $receivedIsNew = [];
    Event::listen(function (ElementLifecycleSaving $event) use (&$receivedIsNew): void {
        $receivedIsNew[] = $event->isNew;
    });

    $this->entry->beforeSave(true);

    expect(count($receivedIsNew))->toBeGreaterThan(0);
});

test('afterSave triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleSaved $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->afterSave(false);

    expect($triggered)->toBeTrue();
});

test('afterSave event receives isNew parameter', function (): void {
    $receivedIsNew = null;
    Event::listen(function (ElementLifecycleSaved $event) use (&$receivedIsNew): void {
        $receivedIsNew = $event->isNew;
    });

    $this->entry->afterSave(false);

    expect($receivedIsNew)->toBeFalse();
});

test('afterPropagate triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecyclePropagated $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->afterPropagate(false);

    expect($triggered)->toBeTrue();
});

test('afterPropagate event receives isNew parameter', function (): void {
    $receivedIsNew = [];
    Event::listen(function (ElementLifecyclePropagated $event) use (&$receivedIsNew): void {
        $receivedIsNew[] = $event->isNew;
    });

    $this->entry->afterPropagate(false);

    expect(count($receivedIsNew))->toBeGreaterThan(0);
});

test('beforeDelete triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleDeleting $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->beforeDelete();

    expect($triggered)->toBeTrue();
});

test('beforeDelete event can prevent delete', function (): void {
    Event::listen(function (ElementLifecycleDeleting $event): void {
        $event->isValid = false;
    });

    $result = $this->entry->beforeDelete();

    expect($result)->toBeFalse();
});

test('afterDelete triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleDeleted $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->afterDelete();

    expect($triggered)->toBeTrue();
});

test('beforeRestore triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleRestoring $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->beforeRestore();

    expect($triggered)->toBeTrue();
});

test('beforeRestore event can prevent restore', function (): void {
    Event::listen(function (ElementLifecycleRestoring $event): void {
        $event->isValid = false;
    });

    $result = $this->entry->beforeRestore();

    expect($result)->toBeFalse();
});

test('afterRestore triggers event', function (): void {
    $triggered = false;
    Event::listen(function (ElementLifecycleRestored $event) use (&$triggered): void {
        $triggered = true;
    });

    $this->entry->afterRestore();

    expect($triggered)->toBeTrue();
});
