<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\SchedulableElementInterface;
use CraftCms\Cms\Element\Data\PendingStatusComparison;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementStatusChanged;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Updates;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;
use WeakMap;

/**
 * Updates the stored statuses of {@see SchedulableElementInterface} elements when their dates pass, and dispatches
 * {@see ElementStatusChanged} when an element’s status changes in a site, from a save or a passed date.
 *
 * @since 6.0.0
 */
#[Scoped]
class ElementStatuses
{
    /**
     * The statuses by site ID of elements being saved, read before each save. `siteId` is set when the save only
     * propagates the element to that site, so only that site is compared. `joining` is whether a comparison for the
     * element was already pending when the save started.
     *
     * @var WeakMap<ElementInterface, array{statuses: array<int, string>, siteId: int|null, joining: bool}>
     */
    private readonly WeakMap $statusesBeforeSave;

    /**
     * Comparisons waiting for their transaction to commit, by element type and ID. A later save or scheduled run of the
     * element in that transaction joins its comparison, so the change is announced once, from the first statuses.
     *
     * @var array<string, PendingStatusComparison>
     */
    private array $comparingAfterCommit = [];

    public function __construct()
    {
        $this->statusesBeforeSave = new WeakMap;
    }

    /**
     * Updates the stored statuses of elements whose dates passed, invalidates their caches and dispatches
     * {@see ElementStatusChanged} for each site whose status changed. Returns the number of elements it updated.
     *
     * The `craft:update-element-statuses` command calls this, and the scheduler calls it every minute. If a run is
     * late or skipped, the next run updates every element whose dates passed in the meantime.
     */
    public function updateScheduled(): int
    {
        // Until the migration updates stored statuses, every outdated one would look like a new change
        if (! Cms::isInstalled() || Updates::isCraftUpdatePending()) {
            return 0;
        }

        $count = 0;

        foreach (Elements::getAllElementTypes() as $elementType) {
            if (! is_subclass_of($elementType, SchedulableElementInterface::class)) {
                continue;
            }

            foreach ($elementType::findIdsWithOutdatedStatus() as $elementId) {
                // Report a failure or a listener exception, and move on to the next element
                try {
                    $update = $elementType::updateStoredStatus($elementId);

                    if ($update === null) {
                        continue;
                    }

                    $count++;

                    $this->compareAfterCommit(
                        $elementType,
                        $elementId,
                        $update['before'],
                        siteIds: null,
                        write: ['replaced' => null, 'written' => $update['status']],
                        invalidateCaches: true,
                    );
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $count;
    }

    /** @internal */
    public function handleElementSaving(ElementSaving $event): void
    {
        $element = $event->element;

        if (
            ! $element instanceof SchedulableElementInterface ||
            // A save’s caches are invalidated by the save itself, so with no listeners there’s nothing to compare
            ! Event::hasListeners(ElementStatusChanged::class) ||
            // This includes nested elements added or edited in drafts, which have no draft ID of their own
            ElementHelper::isDraftOrRevision($element)
        ) {
            return;
        }

        $siteId = null;

        if ($element->propagating) {
            // The save that propagates the element compares every site when it finishes. Only compare this site if
            // the element is being propagated on its own, such as to a newly added site.
            $from = $element->propagatingFrom;

            if ($from !== null && $this->comparesEverySite($from)) {
                return;
            }

            $siteId = $element->siteId;
        }

        // A save that joins a comparison already pending keeps the comparison’s statuses, so it doesn’t need its own
        $joining = isset($this->comparingAfterCommit[self::key($element::class, $element->id)]);

        $this->statusesBeforeSave[$element] = [
            'statuses' => $element->id && ! $joining ? ($element::storedStatuses([$element->id])[$element->id] ?? []) : [],
            'siteId' => $siteId,
            'joining' => $joining,
        ];
    }

    /** @internal */
    public function handleElementSaved(ElementSaved $event): void
    {
        $element = $event->element;

        if (! $element instanceof SchedulableElementInterface || ! isset($this->statusesBeforeSave[$element])) {
            return;
        }

        ['statuses' => $before, 'siteId' => $siteId, 'joining' => $joining] = $this->statusesBeforeSave[$element];
        unset($this->statusesBeforeSave[$element]);

        // Compare the stored status that the save replaced with the one it wrote. Both were read under the row lock,
        // so a change that a scheduled run makes in another transaction is left for that run to dispatch.
        $write = $element->getStoredStatusWrite();

        if ($write !== null && $write['replaced'] !== null) {
            $before = self::withDateStatus($before, $write['replaced']);
        }

        // Wait until every site is written. Applying a draft, for example, saves the other sites after this one.
        // The save already invalidated the element’s caches.
        $this->compareAfterCommit(
            $element::class,
            $element->id,
            $before,
            $siteId !== null ? [$siteId] : null,
            $write,
            invalidateCaches: false,
            // A comparison that started during this save, from a save of the element in a listener, started after
            // this save’s change, so it compares from this save’s statuses instead
            replacesBefore: ! $joining,
        );
    }

    /**
     * Forgets the statuses read before a save that failed, so a later save of the element object doesn’t take
     * them for a save in progress.
     *
     * @internal
     */
    public function forgetSave(ElementInterface $element): void
    {
        unset($this->statusesBeforeSave[$element]);
    }

    /**
     * @return array<class-string, string>
     *
     * @internal
     */
    public function subscribe(): array
    {
        return [
            ElementSaving::class => 'handleElementSaving',
            ElementSaved::class => 'handleElementSaved',
        ];
    }

    /**
     * Compares the element’s statuses when the outermost transaction commits, or joins a comparison already waiting
     * for it.
     *
     * @param  class-string<SchedulableElementInterface>  $elementType
     * @param  array<int, string>  $before  The element’s statuses by site ID, before the change
     * @param  list<int>|null  $siteIds  The sites to compare, or `null` for every site
     * @param  array{replaced: string|null, written: string}|null  $write
     */
    private function compareAfterCommit(
        string $elementType,
        int $elementId,
        array $before,
        ?array $siteIds,
        ?array $write,
        bool $invalidateCaches,
        bool $replacesBefore = false,
    ): void {
        $key = self::key($elementType, $elementId);

        if (isset($this->comparingAfterCommit[$key])) {
            $previous = $this->comparingAfterCommit[$key];
            $this->comparingAfterCommit[$key] = $previous->join($siteIds, $write, $invalidateCaches, $replacesBefore ? $before : null);

            // If this savepoint rolls back, the comparison goes back to what it was before this change. When several
            // joined changes roll back together, their callbacks can run in any order, so keep the earliest.
            DB::afterRollBack(function () use ($key, $previous): void {
                if (isset($this->comparingAfterCommit[$key]) && $this->comparingAfterCommit[$key]->joins > $previous->joins) {
                    $this->comparingAfterCommit[$key] = $previous;
                }
            });

            return;
        }

        $this->comparingAfterCommit[$key] = new PendingStatusComparison($elementType, $elementId, $before, $siteIds, $write, $invalidateCaches);

        DB::afterRollBack(function () use ($key): void {
            unset($this->comparingAfterCommit[$key]);
        });

        DB::afterCommit(function () use ($key): void {
            $comparison = $this->comparingAfterCommit[$key];
            unset($this->comparingAfterCommit[$key]);

            if (! $comparison->invalidateCaches && ! Event::hasListeners(ElementStatusChanged::class)) {
                return;
            }

            // Report a failure, so Laravel still runs the other elements’ comparisons
            try {
                // A scheduled run that nothing joined already knows its statuses. Reading them again could pick up a
                // change committed since, which that change’s own save announces.
                $after = $comparison->invalidateCaches && $comparison->joins === 0
                    ? $comparison->before
                    : $comparison->elementType::storedStatuses([$comparison->elementId])[$comparison->elementId] ?? [];

                if ($comparison->siteIds !== null) {
                    $after = array_intersect_key($after, array_flip($comparison->siteIds));
                }

                if ($comparison->write !== null) {
                    $after = self::withDateStatus($after, $comparison->write['written']);
                }

                $this->dispatchChanges(
                    $comparison->elementType,
                    $comparison->elementId,
                    $comparison->before,
                    $after,
                    $comparison->invalidateCaches,
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Runs once the outermost transaction commits.
     *
     * @param  class-string<SchedulableElementInterface>  $elementType
     * @param  array<int, string>  $before  The element’s statuses by site ID, before the change
     * @param  array<int, string>  $after  The element’s statuses by site ID, after the change
     */
    private function dispatchChanges(
        string $elementType,
        int $elementId,
        array $before,
        array $after,
        bool $invalidateCaches,
    ): void {
        $changedSiteIds = array_keys(array_filter(
            $after,
            fn (string $status, int $siteId): bool => ($before[$siteId] ?? null) !== $status,
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changedSiteIds === [] && ! $invalidateCaches) {
            return;
        }

        // Load the committed element rather than reusing the saved object, which keeps the values of any later save
        // whose savepoint rolled back. `status(null)` still leaves out archived elements, so ask for them when that’s
        // the new status.
        $find = function (int $siteId) use ($elementType, $elementId, $after): ?ElementInterface {
            $query = $elementType::find()->id($elementId)->siteId($siteId)->status(null);

            if ($after[$siteId] === Element::STATUS_ARCHIVED) {
                $query->archived();
            }

            return $query->one();
        };

        $siteElements = array_filter(array_map($find, array_combine($changedSiteIds, $changedSiteIds)));
        $anySiteElement = reset($siteElements) ?: null;

        // Invalidating caches needs the element in any site, if no changed site loaded
        if ($anySiteElement === null && $invalidateCaches) {
            foreach (array_diff(array_keys($after), $changedSiteIds) as $siteId) {
                if (($anySiteElement = $find($siteId)) !== null) {
                    break;
                }
            }
        }

        // Scheduled runs find nested elements added or edited in drafts, because their rows have no draft ID
        if ($anySiteElement === null || ElementHelper::isDraftOrRevision($anySiteElement)) {
            return;
        }

        // The stored status already changed, so a later run can’t announce it again. Report a listener exception and
        // still invalidate caches and announce the other sites.
        if ($invalidateCaches) {
            try {
                // The element’s cache tags cover all of its sites
                ElementCaches::invalidateForElement($anySiteElement);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        foreach ($siteElements as $siteId => $siteElement) {
            try {
                event(new ElementStatusChanged($siteElement, $before[$siteId] ?? null, $after[$siteId]));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Returns whether a save of the element is already being compared in every site, so a save that propagates it
     * doesn’t need comparing on its own. A pending comparison that covers only some sites doesn’t cover the
     * propagated one, so that save joins it instead.
     */
    private function comparesEverySite(ElementInterface $element): bool
    {
        if (isset($this->statusesBeforeSave[$element])) {
            return true;
        }

        $comparison = $this->comparingAfterCommit[self::key($element::class, $element->id)] ?? null;

        return $comparison !== null && $comparison->siteIds === null;
    }

    private static function key(string $elementType, ?int $elementId): string
    {
        return $elementType.':'.$elementId;
    }

    /**
     * Sets each site’s status to the given date-based status, except in sites where the element is disabled or
     * archived.
     *
     * @param  array<int, string>  $statuses
     * @return array<int, string>
     */
    private static function withDateStatus(array $statuses, string $dateStatus): array
    {
        return array_map(
            fn (string $status): string => in_array($status, [Element::STATUS_DISABLED, Element::STATUS_ARCHIVED], true) ? $status : $dateStatus,
            $statuses,
        );
    }
}
