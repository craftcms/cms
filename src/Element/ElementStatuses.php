<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\SchedulableElementInterface;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSaving;
use CraftCms\Cms\Element\Events\ElementStatusChanged;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Updates;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;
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
     * propagates the element to that site, so only that site is compared.
     *
     * @var WeakMap<ElementInterface, array{statuses: array<int, string>, siteId: int|null}>
     */
    private readonly WeakMap $statusesBeforeSave;

    /**
     * Comparisons waiting for their transaction to commit, by element type and ID. Saving the element again in that
     * transaction joins its comparison, so the change is announced once, from the first save’s statuses. `siteIds`
     * lists the sites to compare, or is `null` for every site. `joins` counts the saves that joined, so a rollback only
     * ever restores an earlier state.
     *
     * @var array<string, array{element: ElementInterface&SchedulableElementInterface, before: array<int, string>, siteIds: list<int>|null, write: array{replaced: string|null, written: string}|null, joins: int}>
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

                    $this->dispatchChanges(
                        $elementType,
                        $elementId,
                        $update['before'],
                        self::withDateStatus($update['before'], $update['status']),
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

            // A pending comparison that covers only some sites doesn’t cover this one, so this save joins it instead
            if ($from !== null && (isset($this->statusesBeforeSave[$from]) || (isset($this->comparingAfterCommit[self::key($from)]) && $this->comparingAfterCommit[self::key($from)]['siteIds'] === null))) {
                return;
            }

            $siteId = $element->siteId;
        }

        $this->statusesBeforeSave[$element] = [
            'statuses' => $element->id ? ($element::storedStatuses([$element->id])[$element->id] ?? []) : [],
            'siteId' => $siteId,
        ];
    }

    /** @internal */
    public function handleElementSaved(ElementSaved $event): void
    {
        $element = $event->element;

        if (! $element instanceof SchedulableElementInterface || ! isset($this->statusesBeforeSave[$element])) {
            return;
        }

        ['statuses' => $before, 'siteId' => $siteId] = $this->statusesBeforeSave[$element];
        unset($this->statusesBeforeSave[$element]);

        // Compare the stored status that the save replaced with the one it wrote. Both were read under the row lock,
        // so a change that a scheduled run makes before or after the save is left for that run to dispatch.
        $write = $element->getStoredStatusWrite();

        if ($write !== null && $write['replaced'] !== null) {
            $before = self::withDateStatus($before, $write['replaced']);
        }

        // Wait until every site is written. Applying a draft, for example, saves the other sites after this one.
        // The save already invalidated the element’s caches.
        $key = self::key($element);
        $siteIds = $siteId !== null ? [$siteId] : null;

        if (isset($this->comparingAfterCommit[$key])) {
            $previous = $this->comparingAfterCommit[$key];
            $this->comparingAfterCommit[$key] = [
                'element' => $element,
                // The first save read every site, so a site it didn’t have is new to the element
                'before' => $previous['before'],
                'siteIds' => $previous['siteIds'] !== null && $siteIds !== null
                    ? array_values(array_unique([...$previous['siteIds'], ...$siteIds]))
                    : null,
                'write' => $write ?? $previous['write'],
                'joins' => $previous['joins'] + 1,
            ];

            // If this save’s savepoint rolls back, the comparison goes back to what it was before this save. When
            // several joined saves roll back together, their callbacks can run in any order, so keep the earliest.
            DB::afterRollBack(function () use ($key, $previous): void {
                if (isset($this->comparingAfterCommit[$key]) && $this->comparingAfterCommit[$key]['joins'] > $previous['joins']) {
                    $this->comparingAfterCommit[$key] = $previous;
                }
            });

            return;
        }

        $this->comparingAfterCommit[$key] = ['element' => $element, 'before' => $before, 'siteIds' => $siteIds, 'write' => $write, 'joins' => 0];

        DB::afterRollBack(function () use ($key): void {
            unset($this->comparingAfterCommit[$key]);
        });

        DB::afterCommit(function () use ($key): void {
            ['element' => $element, 'before' => $before, 'siteIds' => $siteIds, 'write' => $write] = $this->comparingAfterCommit[$key];
            unset($this->comparingAfterCommit[$key]);

            // Report a listener exception, so Laravel still runs the other elements’ comparisons
            try {
                $after = $element::storedStatuses([$element->id])[$element->id] ?? [];

                if ($siteIds !== null) {
                    $after = array_intersect_key($after, array_flip($siteIds));
                }

                if ($write !== null) {
                    $after = self::withDateStatus($after, $write['written']);
                }

                $this->dispatchChanges(
                    $element::class,
                    $element->id,
                    $before,
                    $after,
                    invalidateCaches: false,
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        });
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

        if ($invalidateCaches) {
            // The element’s cache tags cover all of its sites
            ElementCaches::invalidateForElementAfterCommit($anySiteElement);
        }

        // Dispatch after commit here rather than letting Laravel defer each event, so the `try` catches a listener
        // exception when the run is inside a transaction too. The stored status already changed, so a later run
        // can’t announce it again. Report the exception and still announce the other sites.
        DB::afterCommit(function () use ($siteElements, $before, $after): void {
            foreach ($siteElements as $siteId => $siteElement) {
                try {
                    event(new ElementStatusChanged($siteElement, $before[$siteId] ?? null, $after[$siteId]));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private static function key(ElementInterface $element): string
    {
        return $element::class.':'.$element->id;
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
