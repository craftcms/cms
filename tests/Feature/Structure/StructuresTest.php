<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Events\ElementMovedInStructure;
use CraftCms\Cms\Element\Events\ElementMovingInStructure;
use CraftCms\Cms\Structure\Data\Operation;
use CraftCms\Cms\Structure\Events\ElementUpdated;
use CraftCms\Cms\Structure\Events\StructureElementUpdating;
use CraftCms\Cms\Structure\Models\Structure;
use CraftCms\Cms\Structure\Models\StructureElement;
use CraftCms\Cms\Structure\Structures;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

it('releases the structure lock on failure and reacquires it on retry', function (string $eventClass): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $structures = app(Structures::class);
    $transactionLevel = DB::transactionLevel();
    Event::listen($eventClass, function (): never {
        throw new RuntimeException('Move failed.');
    });

    expect(fn () => $structures->moveAfter($structure->id, $child1, $child2))
        ->toThrow(RuntimeException::class, 'Move failed.');
    expect(DB::transactionLevel())->toBe($transactionLevel);

    expect(structuredEntry($child1->id, $structure->id)->lft)->toBe(2);

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    $contender->release();

    Event::forget($eventClass);

    Event::listen(ElementMovingInStructure::class, function () use ($structure): void {
        $contender = Cache::lock("structure:{$structure->id}", 30);
        expect($contender->get())->toBeFalse();
    });

    expect($structures->moveAfter($structure->id, $child1, $child2))->toBeTrue();
    expect(DB::transactionLevel())->toBe($transactionLevel);
    expect(structuredEntry($child1->id, $structure->id)->lft)->toBe(4);
})->with([
    'before event' => StructureElementUpdating::class,
    'before hook' => ElementMovingInStructure::class,
    'transaction start event' => TransactionBeginning::class,
    'after hook rollback' => ElementMovedInStructure::class,
]);

it('releases the structure lock when its element lookup fails', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $structures = app(Structures::class);
    $fail = true;
    $transactionLevel = DB::transactionLevel();

    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($child1, &$fail): void {
        if ($fail && str_contains($query, 'structureelements') && in_array($child1->id, $bindings, true)) {
            throw new RuntimeException('Lookup failed.');
        }
    });

    expect(fn () => $structures->moveAfter($structure->id, $child1, $child2))
        ->toThrow(RuntimeException::class, 'Lookup failed.');
    expect(DB::transactionLevel())->toBe($transactionLevel);

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    $contender->release();

    $fail = false;

    expect($structures->moveAfter($structure->id, $child1, $child2))->toBeTrue();
    expect(structuredEntry($child1->id, $structure->id)->lft)->toBe(4);
});

it('releases the structure lock when a move is vetoed', function (string $eventClass): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $transactionLevel = DB::transactionLevel();

    Event::listen($eventClass, function ($event): void {
        $event->isValid = false;
    });

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeFalse();
    expect(DB::transactionLevel())->toBe($transactionLevel);
    expect(structuredEntry($child1->id, $structure->id)->lft)->toBe(2);

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    $contender->release();
})->with([StructureElementUpdating::class, ElementMovingInStructure::class]);

it('rolls back a cancelled node operation and releases the structure lock', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $transactionLevel = DB::transactionLevel();

    StructureElement::saving(fn (StructureElement $model) => $model->elementId === $child1->id ? false : null);

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeFalse();
    expect(DB::transactionLevel())->toBe($transactionLevel);
    expect(structuredEntry($child1->id, $structure->id)->lft)->toBe(2);

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    $contender->release();
});

it('moves a node from positions another operation shifted while the move waited', function (): void {
    [
        'structure' => $structure,
        'root' => $root,
        'children' => [$child1, $child2],
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    // Close the grandchild's gap once both nodes have been loaded, as a delete committed while the move
    // waited for the structure lock would.
    $shifted = false;
    Event::listen(StructureElementUpdating::class, function () use ($grandChild, &$shifted): void {
        if (! $shifted) {
            $shifted = true;
            StructureElement::where('elementId', $grandChild->id)->firstOrFail()->deleteWithChildren();
        }
    });

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue();

    $nodes = StructureElement::where('structureId', $structure->id)
        ->orderBy('lft')
        ->get()
        ->map(fn (StructureElement $node) => [$node->elementId, $node->lft, $node->rgt])
        ->all();

    expect($shifted)->toBeTrue()
        ->and($nodes)->toBe([
            [$root->id, 1, 6],
            [$child2->id, 2, 3],
            [$child1->id, 4, 5],
        ]);
});

it('places a node from positions another connection committed after the transaction began', function (bool $isExisting): void {
    // The other connection only sees committed rows
    DB::commit();

    $structure = Structure::factory()->create();
    $structure->structureElements()->delete();
    config()->set('database.connections.structure_contender', config('database.connections.'.DB::getDefaultConnection()));

    try {
        // structureelements.elementId doesn't have a foreign key, so these elements don't need to exist. Resaving
        // ones skip activity logging, which would look them up.
        [$a, $b, $c, $d] = array_map(
            fn (int $id): User => new User(['id' => $id, 'resaving' => true]),
            [1001, 1002, 1003, 1004],
        );

        $structures = app(Structures::class);
        $structures->appendToRoot($structure->id, $a);
        $structures->appendToRoot($structure->id, $b);
        if ($isExisting) {
            $structures->appendToRoot($structure->id, $c);
        }

        DB::beginTransaction();

        // MySQL takes the transaction's snapshot on its first read
        expect(StructureElement::where('structureId', $structure->id)->count())->toBe($isExisting ? 4 : 3);

        // Meanwhile, another request adds D to A
        $contender = DB::connection('structure_contender');
        foreach (['lft', 'rgt'] as $column) {
            $contender->table(Table::STRUCTUREELEMENTS)
                ->where('structureId', $structure->id)
                ->where($column, '>=', 3)
                ->increment($column, 2);
        }
        $contender->table(Table::STRUCTUREELEMENTS)->insert([
            'structureId' => $structure->id,
            'elementId' => $d->id,
            'root' => $a->root,
            'lft' => 3,
            'rgt' => 4,
            'level' => 2,
            'dateCreated' => now(),
            'dateUpdated' => now(),
        ]);

        expect($structures->append($structure->id, $c, $b))->toBeTrue();
        DB::commit();

        $nodes = StructureElement::where('structureId', $structure->id)
            ->orderBy('lft')
            ->get()
            ->map(fn (StructureElement $node) => [$node->elementId, $node->lft, $node->rgt, $node->level])
            ->all();

        expect($nodes)->toBe([
            [null, 1, 10, 0],
            [$a->id, 2, 5, 1],
            [$d->id, 3, 4, 2],
            [$b->id, 6, 9, 1],
            [$c->id, 7, 8, 2],
        ]);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('structure_contender');
        DB::table(Table::STRUCTURES)->where('id', $structure->id)->delete();
    }
})->with([
    'new element' => false,
    'existing element' => true,
])->skip(fn () => DB::isSqlite(), 'SQLite allows only one writer at a time.');

it('rejects moving a node under its own child after another operation shifted it', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1],
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    // Shift both nodes once they've been loaded, as an insert committed while the move waited for the lock would
    $shifted = false;
    Event::listen(StructureElementUpdating::class, function () use ($structure, &$shifted): void {
        if (! $shifted) {
            $shifted = true;
            new StructureElement(['structureId' => $structure->id])
                ->prependTo(StructureElement::where('structureId', $structure->id)->where('level', 0)->firstOrFail());
        }
    });

    expect(fn () => app(Structures::class)->append($structure->id, $child1, $grandChild))
        ->toThrow(RuntimeException::class, 'Can not move a node when the target node is child.');
    expect($shifted)->toBeTrue();
});

it('waits for the structure lock before removing an element', function (): void {
    [
        'structure' => $structure,
        'nested' => [$grandChild],
    ] = createStructureHierarchy();

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    app(Structures::class)->mutexTimeout = 0;

    try {
        expect(fn () => app(Structures::class)->remove($structure->id, $grandChild))->toThrow(LockTimeoutException::class);
    } finally {
        $contender->release();
    }

    expect(StructureElement::where('elementId', $grandChild->id)->exists())->toBeTrue();
});

it('keeps a move’s structure lock until the outer transaction commits', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $lockAvailable = function () use ($structure): bool {
        $contender = Cache::lock("structure:{$structure->id}", 30);
        $acquired = $contender->get();

        if ($acquired) {
            $contender->release();
        }

        return $acquired;
    };

    DB::beginTransaction();

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue()
        ->and($lockAvailable())->toBeFalse();

    DB::commit();

    expect($lockAvailable())->toBeTrue();
});

it('keeps the structure lock for the rest of a callback after a nested move', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $lockHeldAfterMove = app(Structures::class)->withLock($structure->id, function () use ($structure, $child1, $child2): bool {
        expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue();

        $contender = Cache::lock("structure:{$structure->id}", 30);
        $acquired = $contender->get();

        if ($acquired) {
            $contender->release();
        }

        return ! $acquired;
    });

    expect($lockHeldAfterMove)->toBeTrue();
});

it('holds a structure lock taken inside a savepoint until the root transaction ends', function (): void {
    $structures = app(Structures::class);
    $lockAvailable = function (): bool {
        $contender = Cache::lock('structure:123', 30);
        $acquired = $contender->get();

        if ($acquired) {
            $contender->release();
        }

        return $acquired;
    };

    DB::transaction(function () use ($structures, $lockAvailable): void {
        try {
            DB::transaction(function () use ($structures): never {
                $structures->withLock(123, fn () => null);

                throw new RuntimeException('savepoint failure');
            });
        } catch (RuntimeException) {
        }

        expect($lockAvailable())->toBeFalse();
    });

    expect($lockAvailable())->toBeTrue();
});

it('holds the structure lock until the transaction commits', function (): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $transactionLevel = DB::transactionLevel();
    $lockHeldDuringMove = false;
    $afterEventHandled = false;

    Event::listen(ElementUpdated::class, function () use ($structure, $transactionLevel, &$afterEventHandled): void {
        $afterEventHandled = true;
        expect(DB::transactionLevel())->toBe($transactionLevel);

        $contender = Cache::lock("structure:{$structure->id}", 30);
        expect($contender->get())->toBeTrue();
        $contender->release();
    });

    Event::listen(ElementMovedInStructure::class, function (ElementMovedInStructure $event) use ($structure, $transactionLevel, &$lockHeldDuringMove): void {
        if ($event->structureId !== $structure->id) {
            return;
        }

        expect(DB::transactionLevel())->toBeGreaterThan($transactionLevel);

        $contender = Cache::lock("structure:{$structure->id}", 30);
        $lockHeldDuringMove = ! $contender->get();
        $contender->release();
    });

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue();
    expect($lockHeldDuringMove)->toBeTrue();
    expect($afterEventHandled)->toBeTrue();

    $lock = Cache::lock("structure:{$structure->id}", 30);

    expect($lock->get())->toBeTrue();

    $lock->release();
});

it('keeps the outer structure lock after nested moves', function (string $outcome): void {
    [
        'structure' => $structure,
        'children' => [$child1, $child2],
    ] = createStructureHierarchy();

    $nestedMoveHandled = false;
    $transactionLevel = DB::transactionLevel();

    Event::listen(ElementMovingInStructure::class, function (ElementMovingInStructure $event) use ($child2, $outcome): void {
        if ($event->element->id !== $child2->id) {
            return;
        }

        if ($outcome === 'exception') {
            throw new RuntimeException('Nested move failed.');
        }

        $event->isValid = $outcome !== 'veto';
    });

    Event::listen(ElementMovedInStructure::class, function (ElementMovedInStructure $event) use ($structure, $child1, $child2, $outcome, &$nestedMoveHandled): void {
        if ($event->structureId !== $structure->id || $nestedMoveHandled) {
            return;
        }

        $nestedMoveHandled = true;

        $transactionLevel = DB::transactionLevel();

        if ($outcome === 'exception') {
            expect(fn () => app(Structures::class)->moveAfter($structure->id, $child2, $child1))
                ->toThrow(RuntimeException::class, 'Nested move failed.');
        } else {
            expect(app(Structures::class)->moveAfter($structure->id, $child2, $child1))->toBe($outcome === 'success');
        }

        expect(DB::transactionLevel())->toBe($transactionLevel);

        $contender = Cache::lock("structure:{$structure->id}", 30);
        expect($contender->get())->toBeFalse();
    });

    expect(app(Structures::class)->moveAfter($structure->id, $child1, $child2))->toBeTrue();
    expect($nestedMoveHandled)->toBeTrue();
    expect(DB::transactionLevel())->toBe($transactionLevel);

    $contender = Cache::lock("structure:{$structure->id}", 30);
    expect($contender->get())->toBeTrue();
    $contender->release();
})->with(['success', 'veto', 'exception']);

it('represents removals as operations', function (): void {
    [
        'structure' => $structure,
        'children' => [$child],
    ] = createStructureHierarchy();

    $operation = null;

    StructureElement::deleting(function (StructureElement $model) use ($child, &$operation): void {
        if ($model->elementId === $child->id) {
            $operation = $model->nestedSetOperation?->type;
        }
    });

    expect(app(Structures::class)->remove($structure->id, $child))->toBeTrue();
    expect($operation)->toBe(Operation::Remove);
});
