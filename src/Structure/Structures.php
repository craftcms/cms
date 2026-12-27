<?php

declare(strict_types=1);

namespace CraftCms\Cms\Structure;

use Closure;
use CraftCms\Cms\Activity\ElementActivity;
use CraftCms\Cms\Activity\StructuralElementActivity;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Structure\Data\Structure;
use CraftCms\Cms\Structure\Enums\Action;
use CraftCms\Cms\Structure\Enums\Mode;
use CraftCms\Cms\Structure\Events\ElementInserted;
use CraftCms\Cms\Structure\Events\ElementUpdated;
use CraftCms\Cms\Structure\Events\StructureElementInserted;
use CraftCms\Cms\Structure\Events\StructureElementUpdating;
use CraftCms\Cms\Structure\Models\Structure as StructureModel;
use CraftCms\Cms\Structure\Models\StructureElement as StructureElementModel;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * @since 6.0.0
 */
#[Singleton]
class Structures
{
    /**
     * @var int The timeout to pass to [[\yii\mutex\Mutex::acquire()]] when acquiring a lock on the structure.
     */
    public int $mutexTimeout = 3;

    /**
     * @var StructureElementModel[]
     */
    private array $rootElementRecordsByStructureId = [];

    /** @var array<int, Lock> */
    private array $locks = [];

    /**
     * The transactions that structure locks are held until the end of.
     *
     * @var array<int, DatabaseTransactionRecord>
     */
    private array $lockTransactions = [];

    public function __construct(
        private readonly ElementCaches $elementCaches,
    ) {}

    // Structure CRUD
    // -------------------------------------------------------------------------

    public function getStructureById(int $structureId, bool $withTrashed = false): ?Structure
    {
        $result = DB::table(Table::STRUCTURES)
            ->select([
                'id',
                'maxLevels',
                'uid',
            ])
            ->unless(
                $withTrashed,
                fn (Builder $query) => $query->whereNull('dateDeleted'),
            )
            ->find($structureId);

        return $result ? new Structure($result) : null;
    }

    public function getStructureByUid(string $structureUid, bool $withTrashed = false): ?Structure
    {
        $result = DB::table(Table::STRUCTURES)
            ->select([
                'id',
                'maxLevels',
                'uid',
            ])
            ->where('uid', $structureUid)
            ->unless(
                $withTrashed,
                fn (Builder $query) => $query->whereNull('dateDeleted'),
            )
            ->first();

        return $result ? new Structure($result) : null;
    }

    /**
     * Patches an array of entries, filling in any gaps in the tree.
     *
     * @template T of ElementInterface
     *
     * @param  T[]  $elements
     */
    public function fillGapsInElements(array &$elements): void
    {
        /** @var ElementInterface|null $prevElement */
        $prevElement = null;
        $patchedElements = [];

        // https://github.com/craftcms/cms/issues/16085
        // don't assume that elements are in the top to bottom order
        usort($elements, fn (ElementInterface $a, ElementInterface $b): int => $a->lft <=> $b->lft);

        foreach ($elements as $element) {
            // An element that isn’t in a structure has no ancestors to fill in
            if ($element->structureId === null) {
                $patchedElements[] = $element;

                continue;
            }

            // Did we just skip any elements?
            if (
                $element->level !== 1 &&
                (
                    $prevElement === null ||
                    (! $element->isSiblingOf($prevElement) && ! $element->isChildOf($prevElement))
                )
            ) {
                // Merge in any missing ancestors
                $ancestorQuery = $element::find()
                    ->structureId($element->structureId)
                    ->ancestorOf($element)
                    ->siteId($element->siteId)
                    ->status(null);

                if ($prevElement) {
                    $ancestorQuery->where('structureelements.lft', '>', $prevElement->lft);
                }

                /** @var T $ancestor */
                foreach ($ancestorQuery->all() as $ancestor) {
                    $patchedElements[] = $ancestor;
                }
            }

            $patchedElements[] = $element;
            $prevElement = $element;
        }

        $elements = $patchedElements;
    }

    /**
     * Filters an array of elements down to only <= X branches.
     *
     * @template T of ElementInterface
     *
     * @param  T[]  $elements
     */
    public function applyBranchLimitToElements(array &$elements, int $branchLimit): void
    {
        $branchCount = 0;
        $prevElement = null;

        foreach ($elements as $i => $element) {
            // Is this a new branch?
            if ($prevElement === null || ! $element->isDescendantOf($prevElement)) {
                $branchCount++;

                // Have we gone over?
                if ($branchCount > $branchLimit) {
                    array_splice($elements, $i);
                    break;
                }
            }

            $prevElement = $element;
        }
    }

    /**
     * Saves a structure
     *
     * @return bool Whether the structure was saved successfully
     */
    public function saveStructure(Structure $structure): bool
    {
        if ($structure->id) {
            $structureModel = StructureModel::query()
                ->withTrashed()
                ->findOrFail($structure->id);
        } else {
            $structureModel = new StructureModel;
        }

        $structureModel->maxLevels = $structure->maxLevels;
        $structureModel->uid = $structure->uid;
        $structureModel->dateDeleted = null;

        if ($success = $structureModel->save()) {
            $structure->id = $structureModel->id;
        }

        return $success;
    }

    public function deleteStructureById(int $structureId): bool
    {
        if (! $structureId) {
            return false;
        }

        return (bool) DB::table(Table::STRUCTURES)->softDelete($structureId);
    }

    /**
     * Returns the descendant level delta for a given element.
     */
    public function getElementLevelDelta(int $structureId, ElementInterface $element): int
    {
        $structureElementModel = $this->getElementModel($structureId, $element);

        if ($structureElementModel === null) {
            return 0;
        }

        /** @var StructureElementModel|null $deepestDescendant */
        $deepestDescendant = $structureElementModel
            ->children()
            ->reorderDesc('level')
            ->first();

        if ($deepestDescendant) {
            return $deepestDescendant->level - $structureElementModel->level;
        }

        return 0;
    }

    // Moving elements around
    // -------------------------------------------------------------------------

    /**
     * Prepends an element to another within a given structure.
     */
    public function prepend(
        int $structureId,
        ElementInterface $element,
        ElementInterface|int $parentElement,
        Mode $mode = Mode::Auto,
    ): bool {
        $parentElementRecord = $this->getElementModel($structureId, $parentElement);

        if ($parentElementRecord === null) {
            throw new Exception('There was a problem getting the parent element.');
        }

        return $this->doIt($structureId, $element, $parentElementRecord, Action::Prepend, $mode);
    }

    /**
     * Appends an element to another within a given structure.
     */
    public function append(
        int $structureId,
        ElementInterface $element,
        ElementInterface|int $parentElement,
        Mode $mode = Mode::Auto,
    ): bool {
        $parentElementRecord = $this->getElementModel($structureId, $parentElement);

        if ($parentElementRecord === null) {
            throw new Exception('There was a problem getting the parent element.');
        }

        return $this->doIt($structureId, $element, $parentElementRecord, Action::Append, $mode);
    }

    /**
     * Prepends an element to the root of a given structure.
     */
    public function prependToRoot(int $structureId, ElementInterface $element, Mode $mode = Mode::Auto): bool
    {
        $parentElementRecord = $this->getRootElementRecord($structureId);

        return $this->doIt($structureId, $element, $parentElementRecord, Action::Prepend, $mode);
    }

    /**
     * Appends an element to the root of a given structure.
     */
    public function appendToRoot(int $structureId, ElementInterface $element, Mode $mode = Mode::Auto): bool
    {
        $parentElementRecord = $this->getRootElementRecord($structureId);

        return $this->doIt($structureId, $element, $parentElementRecord, Action::Append, $mode);
    }

    /**
     * Moves an element before another within a given structure.
     */
    public function moveBefore(
        int $structureId,
        ElementInterface $element,
        ElementInterface|int $nextElement,
        Mode $mode = Mode::Auto,
    ): bool {
        $nextElementRecord = $this->getElementModel($structureId, $nextElement);

        if ($nextElementRecord === null) {
            throw new Exception('There was a problem getting the next element.');
        }

        return $this->doIt($structureId, $element, $nextElementRecord, Action::PlaceBefore, $mode);
    }

    /**
     * Moves an element after another within a given structure.
     */
    public function moveAfter(
        int $structureId,
        ElementInterface $element,
        ElementInterface|int $prevElement,
        Mode $mode = Mode::Auto,
    ): bool {
        $prevElementRecord = $this->getElementModel($structureId, $prevElement);

        if ($prevElementRecord === null) {
            throw new Exception('There was a problem getting the previous element.');
        }

        return $this->doIt($structureId, $element, $prevElementRecord, Action::PlaceAfter, $mode);
    }

    /**
     * Removes an element from a given structure.
     */
    public function remove(int $structureId, ElementInterface $element): bool
    {
        $removed = $this->withLock($structureId, function () use ($structureId, $element): bool {
            $elementRecord = $this->getElementModel($structureId, $element);

            return ! $elementRecord || $elementRecord->delete();
        });

        if (! $removed) {
            return false;
        }

        $element->root = null;
        $element->lft = null;
        $element->rgt = null;
        $element->level = null;

        return true;
    }

    /**
     * Returns a structure element model from given structure and element IDs.
     */
    private function getElementModel(int $structureId, ElementInterface|int $element): ?StructureElementModel
    {
        $elementId = is_numeric($element) ? $element : $element->id;

        if ($elementId) {
            return StructureElementModel::query()
                ->where('structureId', $structureId)
                ->where('elementId', $elementId)
                ->first();
        }

        return null;
    }

    /**
     * Returns the root node for a given structure ID, or creates one if it doesn't exist.
     */
    private function getRootElementRecord(int $structureId): StructureElementModel
    {
        if (isset($this->rootElementRecordsByStructureId[$structureId])) {
            return $this->rootElementRecordsByStructureId[$structureId];
        }

        /** @var StructureElementModel|null $elementRecord */
        $elementRecord = StructureElementModel::query()
            ->where('structureId', $structureId)
            ->roots()
            ->first();

        if (! $elementRecord) {
            // Create it
            $elementRecord = new StructureElementModel([
                'structureId' => $structureId,
            ]);
            $elementRecord->makeRoot();
        }

        return $this->rootElementRecordsByStructureId[$structureId] = $elementRecord;
    }

    /**
     * Updates a ElementInterface with the new structure attributes from a StructureElement record.
     */
    private function doIt(
        int $structureId,
        ElementInterface $element,
        StructureElementModel $targetElementModel,
        Action $action,
        Mode $mode,
    ): bool {
        // Hold the lock until the enclosing transaction ends, so nothing else in the structure acts on positions
        // this move changed before they're committed.
        $moved = $this->withLock($structureId, function () use ($structureId, $element, $targetElementModel, $action, $mode, &$afterEvent, &$targetElementId): bool {
            $structureElementModel = null;

            /** @var Element $element */
            // Figure out what we're doing
            if ($mode !== Mode::Insert) {
                // See if there's an existing structure element record
                $structureElementModel = $this->getElementModel($structureId, $element);

                if ($structureElementModel !== null) {
                    $mode = Mode::Update;
                }
            }

            if ($structureElementModel === null) {
                $structureElementModel = new StructureElementModel([
                    'structureId' => $structureId,
                    'elementId' => $element->id,
                ]);

                $mode = Mode::Insert;
            }

            $recordMove = $mode === Mode::Update && ElementActivity::shouldRecordWrite($element);
            $structureUid = null;
            $origin = null;

            /** @var Mode::Insert|Mode::Update $mode */
            [$beforeEvent, $afterEvent] = match ($mode) {
                Mode::Insert => [StructureElementInserted::class, ElementInserted::class],
                Mode::Update => [StructureElementUpdating::class, ElementUpdated::class],
            };

            $targetElementId = $targetElementModel->isRoot() ? null : $targetElementModel->elementId;

            event($event = new $beforeEvent(
                element: $element,
                structureId: $structureId,
                targetElementId: $targetElementId,
                action: $action,
            ));

            if (! $event->isValid) {
                return false;
            }

            // Tell the element about it
            if (! $element->beforeMoveInStructure($structureId)) {
                return false;
            }

            $method = match ($action) {
                Action::Prepend => 'prependTo',
                Action::Append => 'appendTo',
                Action::PlaceBefore => 'insertBefore',
                Action::PlaceAfter => 'insertAfter',
            };

            $transactionLevel = DB::transactionLevel();

            try {
                DB::beginTransaction();

                if ($recordMove) {
                    $structureUid = $this->getStructureById($structureId)->uid
                        ?? throw new Exception("Structure $structureId does not have a UID.");
                    $originalElement = $element::find()
                        ->id($element->id)
                        ->siteId($element->siteId)
                        ->structureId($structureId)
                        ->status(null)
                        ->one() ?? throw new Exception('Unable to capture the original element position.');
                    $origin = StructuralElementActivity::position($structureUid, $originalElement);
                }

                if (! $structureElementModel->{$method}($targetElementModel)) {
                    DB::rollBack($transactionLevel);

                    return false;
                }

                // Update the element with the latest values.
                $element->root = $structureElementModel->root;
                $element->lft = $structureElementModel->lft;
                $element->rgt = $structureElementModel->rgt;
                $element->level = $structureElementModel->level;

                // Tell the element about it
                $element->afterMoveInStructure($structureId);

                if ($recordMove) {
                    $movedElement = $element::find()
                        ->id($element->id)
                        ->siteId($element->siteId)
                        ->structureId($structureId)
                        ->status(null)
                        ->one() ?? throw new Exception('Unable to capture the moved element position.');

                    StructuralElementActivity::recordMoved(
                        $movedElement,
                        $origin,
                        StructuralElementActivity::position($structureUid, $movedElement),
                    );
                }

                DB::commit();
            } catch (Throwable $e) {
                DB::rollBack($transactionLevel);

                throw $e;
            }

            return true;
        });

        if (! $moved) {
            return false;
        }

        // Invalidate all caches for the element type
        // (see https://github.com/craftcms/cms/issues/14846)
        $this->elementCaches->invalidateForElementType($element::class);

        event(new $afterEvent(
            element: $element,
            structureId: $structureId,
            targetElementId: $targetElementId,
            action: $action,
        ));

        return true;
    }

    /**
     * Runs a callback while holding a structure's lock, which every move in the structure also takes.
     *
     * The lock is held until the enclosing transaction commits or rolls back, so nothing else in the structure
     * acts on positions the callback changed before they're committed.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withLock(int $structureId, Closure $callback): mixed
    {
        if (! $this->acquireLock($structureId)) {
            return $callback();
        }

        $lock = $this->locks[$structureId];

        try {
            return $callback();
        } finally {
            // Only once the callback is done, so operations nested in it keep using the lock
            $release = function () use ($structureId, $lock): void {
                if (($this->locks[$structureId] ?? null) === $lock) {
                    $this->releaseLock($structureId);
                }
            };

            // Register on the root transaction itself, since DB::afterRollBack() would register on the
            // innermost one, and rolling back a savepoint would then release the lock too early.
            if ($transaction = $this->rootTransaction()) {
                $this->lockTransactions[$structureId] = $transaction;
                $transaction->addCallback($release);
                $transaction->addCallbackForRollback($release);
            } else {
                $release();
            }
        }
    }

    /**
     * Gets a structure's lock or throws, unless this instance already holds it.
     *
     * @return bool Whether this call acquired the lock, and must release it
     */
    private function acquireLock(int $structureId): bool
    {
        if (isset($this->locks[$structureId])) {
            // A transaction-scoped lock outlives its transaction when an earlier after-commit callback throws,
            // as Laravel then skips the rest, so release it once the transaction it was held for has ended.
            $transaction = $this->lockTransactions[$structureId] ?? null;

            if ($transaction === null || $this->rootTransaction() === $transaction) {
                return false;
            }

            $this->releaseLock($structureId);
        }

        $lock = Cache::lock('structure:'.$structureId, 30);
        $lock->block($this->mutexTimeout);
        $this->locks[$structureId] = $lock;

        return true;
    }

    /**
     * Returns the outermost open transaction whose commit runs after-commit callbacks.
     */
    private function rootTransaction(): ?DatabaseTransactionRecord
    {
        $connection = DB::connection()->getName();

        return app('db.transactions')
            ->callbackApplicableTransactions()
            ->first(fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection);
    }

    private function releaseLock(int $structureId): void
    {
        $this->locks[$structureId]->release();
        unset($this->locks[$structureId], $this->lockTransactions[$structureId]);
    }
}
