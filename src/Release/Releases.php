<?php

declare(strict_types=1);

namespace CraftCms\Cms\Release;

use Closure;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\ElementLocks;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Models\Draft;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Release\Activity\ReleaseOperation;
use CraftCms\Cms\Release\Data\ReleaseReadiness;
use CraftCms\Cms\Release\Enums\ReleaseStatus;
use CraftCms\Cms\Release\Events\ReleasePublished;
use CraftCms\Cms\Release\Exceptions\EarlyPublicationFailed;
use CraftCms\Cms\Release\Exceptions\ReleaseDeletionRetry;
use CraftCms\Cms\Release\Exceptions\ReleaseException;
use CraftCms\Cms\Release\Exceptions\ReleaseNotDue;
use CraftCms\Cms\Release\Exceptions\ReleasePublicationRetry;
use CraftCms\Cms\Release\Models\Release;
use CraftCms\Cms\Release\Models\ReleaseItem;
use CraftCms\Cms\Release\Notifications\ReleaseFailed;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use CraftCms\Cms\Workflow\Models\WorkflowRun;
use CraftCms\Cms\Workflow\Workflows;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class Releases
{
    public function __construct(
        private readonly Workflows $workflows,
        private readonly ConcurrencyErrorDetector $concurrencyErrorDetector,
    ) {}

    public function create(string $name, ?DateTimeInterface $targetDate, CraftUser $actor, ?string $description = null): Release
    {
        abort_unless($actor->can('manageReleases'), Response::HTTP_FORBIDDEN, t('You are not allowed to manage releases.'));

        return Release::query()->create([
            'name' => $name,
            'description' => $description,
            'targetDate' => $targetDate,
            'status' => ReleaseStatus::Draft,
            'createdById' => $actor->getCraftUserId(),
            'uid' => Str::uuid()->toString(),
        ]);
    }

    public function update(Release $release, string $name, ?DateTimeInterface $targetDate, CraftUser $actor, ?string $description = null): Release
    {
        return $this->updateMetadata($release, [
            'name' => $name,
            'description' => $description,
            'targetDate' => $targetDate,
        ], $actor);
    }

    /** @param array{name?: string, description?: string|null, targetDate?: DateTimeInterface|null} $changes */
    public function updateMetadata(Release $release, array $changes, CraftUser $actor): Release
    {
        abort_unless($actor->can('manageReleases'), Response::HTTP_FORBIDDEN, t('You are not allowed to manage releases.'));

        return DB::transaction(function () use ($release, $changes): Release {
            $release = $this->lockRelease($release->id);
            $this->ensureEditable($release);
            $release->update($changes);

            return $release->refresh();
        });
    }

    public function delete(Release $release, CraftUser $actor): void
    {
        abort_unless($actor->can('manageReleases'), Response::HTTP_FORBIDDEN, t('You are not allowed to manage releases.'));

        DB::transaction(function () use ($release): void {
            $release = $this->lockRelease($release->id);
            $this->ensureMutable($release);
            $release->delete();
        });
    }

    public function attach(Release $release, ElementInterface $draft, CraftUser $actor): ReleaseItem
    {
        $draftId = $this->draftId($draft);

        return DB::transaction(function () use ($release, $draftId, $actor): ReleaseItem {
            $release = $this->lockRelease($release->id);
            $this->ensureEditable($release);
            Draft::lockIds($draftId);
            $this->ensurePersistedDraftIsSaved($draftId);
            $draft = $this->freshDraft($draftId);
            $this->ensureAttachableDraft($draft);
            $this->lockRootIds((int) $draft->getCanonicalId());

            if (! $actor->can('attach', [$release, $draft])) {
                throw new ReleaseException(t('You are not allowed to add this draft to the release.'), Response::HTTP_FORBIDDEN);
            }

            $this->ensureReadyWorkflow($draft, true);

            if ($this->releaseForDraft($draft) !== null) {
                throw new ReleaseException(t('This draft already belongs to an active release.'));
            }

            if ($release->items()->where('canonicalId', $draft->getCanonicalId())->exists()) {
                throw new ReleaseException(t('This release already contains a draft for that element.'));
            }

            $item = $release->items()->create([
                'draftId' => $draft->draftId,
                'canonicalId' => $draft->getCanonicalId(),
            ]);

            // A scheduled release was ready when it was scheduled, so it shouldn't take on a draft that would stop it from publishing.
            $errors = $release->status === ReleaseStatus::Scheduled
                ? $this->itemsReadiness(collect([$release]), new Collection([$item]), $release->items()->get())[$item->id]['errors']
                : [];
            if ($errors !== []) {
                throw new ReleaseException(t('The draft can’t be added to a scheduled release until it’s ready to publish: {errors}', [
                    'errors' => implode(' ', $errors),
                ]));
            }

            return $item;
        });
    }

    public function detach(Release $release, ElementInterface|int $draft, CraftUser $actor): void
    {
        $draftId = $this->draftId($draft);

        DB::transaction(function () use ($release, $draftId, $actor): void {
            $release = $this->lockRelease($release->id);
            $this->ensureEditable($release);
            Draft::lockIds($draftId);
            $draft = $this->freshDraft($draftId);

            if (! $actor->can('detach', [$release, $draft])) {
                throw new ReleaseException(t('You are not allowed to remove this draft from the release.'), Response::HTTP_FORBIDDEN);
            }

            $deleted = $release->items()->where('draftId', $draftId)->delete();
            if ($deleted !== 1) {
                throw new ReleaseException(t('The draft is not attached to this release.'));
            }

            Release::invalidateCaches();

            $this->unscheduleIfEmpty($release);
        });
    }

    public function releaseForDraft(ElementInterface|int $draft): ?Release
    {
        $draftId = $this->draftId($draft);

        return Release::query()
            ->where('status', '!=', ReleaseStatus::Published)
            ->whereHas('items', fn (Builder $query) => $query->where('draftId', $draftId))
            ->first();
    }

    public function lockElements(ElementInterface ...$elements): void
    {
        $draftIds = collect($elements)
            ->flatMap(fn (ElementInterface $element): array => $this->owningDraftIds($element))
            ->unique()
            ->sort()
            ->values()
            ->all();

        Draft::lockIds(...$draftIds);
        $this->lockElementRoots($elements);
    }

    /**
     * Locks releases before their drafts, then removes deleted membership in the same transaction.
     * Carries membership discovered by locking reads across retries because an outer transaction may retain its read snapshot.
     *
     * @param  Closure(): bool  $delete
     */
    public function withElementDeletion(ElementInterface $element, Closure $delete): bool
    {
        $draftIds = null;
        $releaseIds = null;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($element, $delete, &$draftIds, &$releaseIds): bool {
                    $draftIds ??= $this->deletionDraftIds($element);
                    $releaseIds ??= ReleaseItem::query()->whereIn('draftId', $draftIds)
                        ->orderBy('releaseId')->pluck('releaseId')->unique()->all();
                    $releases = Release::query()->whereIn('id', $releaseIds)->orderBy('id')->lockForUpdate()->get();
                    ReleaseItem::query()->whereIn('releaseId', $releaseIds)->orderBy('id')->lockForUpdate()->get();

                    Draft::lockIds(...$draftIds);
                    $this->lockElements($element);

                    $currentDraftIds = $this->deletionDraftIds($element, true);
                    $currentReleaseIds = ReleaseItem::query()->whereIn('draftId', $currentDraftIds)
                        ->orderBy('releaseId')->lockForUpdate()->pluck('releaseId')->unique()->all();
                    if (array_diff($currentDraftIds, $draftIds) || array_diff($currentReleaseIds, $releaseIds)) {
                        $draftIds = $currentDraftIds;
                        $releaseIds = $currentReleaseIds;

                        throw new ReleaseDeletionRetry;
                    }

                    $deleted = $delete();
                    if ($deleted) {
                        ReleaseItem::query()->whereIn('draftId', $currentDraftIds)->delete();

                        // Hard-deleted drafts' items are already gone, through a cascading foreign key
                        if ($currentReleaseIds !== []) {
                            Release::invalidateCaches();
                        }
                        foreach ($releases as $release) {
                            $this->unscheduleIfEmpty($release);
                        }
                    }

                    return $deleted;
                }, 3);
            } catch (ReleaseDeletionRetry) {
                continue;
            }
        }

        throw new ReleaseException(t('Release membership changed while deleting the draft. Try again.'));
    }

    /** @return list<int> */
    private function deletionDraftIds(ElementInterface $element, bool $lock = false): array
    {
        $query = DB::table(Table::DRAFTS)->where('canonicalId', $element->id);
        if ($element->getIsDraft()) {
            $query->orWhere('id', $element->draftId);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param list<ElementInterface> $elements */
    private function lockElementRoots(array $elements): void
    {
        $rootIds = [];

        foreach ($elements as $element) {
            $visited = [];

            while ($element instanceof NestedElementInterface) {
                $objectId = spl_object_id($element);
                if (isset($visited[$objectId])) {
                    break;
                }
                $visited[$objectId] = true;

                $owner = $element->getOwner();
                if ($owner === null) {
                    break;
                }

                $element = $owner;
            }

            if (is_int($element->id) && $element->id > 0) {
                $rootIds[] = $element->id;
            }
        }

        $this->lockRootIds(...$rootIds);
    }

    public function checkReadiness(Release $release, CraftUser $actor): ReleaseReadiness
    {
        return $this->checkReadinessOfMany([$release], $actor)[$release->id];
    }

    /**
     * Checks several releases’ readiness at once, loading all their drafts together.
     *
     * @param  iterable<Release>  $releases
     * @return array<int, ReleaseReadiness> indexed by release ID
     */
    public function checkReadinessOfMany(iterable $releases, CraftUser $actor): array
    {
        if (! $actor->can('manageReleases') && ! $actor->can('publishReleases')) {
            throw new ReleaseException(t('You are not allowed to publish releases.'), Response::HTTP_FORBIDDEN);
        }

        return $this->buildReadiness(collect($releases));
    }

    /**
     * Loads release items’ elements in all their sites, with a few queries per element type rather than per item:
     * each item’s draft, or the element it was published to once its draft is gone. Drafts come with their
     * canonical elements, and entries with their authors.
     *
     * @internal
     *
     * @param  iterable<ReleaseItem>  $items
     * @return array<int, list<ElementInterface>> indexed by release item ID
     */
    public function itemElements(iterable $items): array
    {
        $items = collect($items);
        $draftIds = $items->pluck('draftId')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $elementIds = $items->whereNull('draftId')
            ->map(fn (ReleaseItem $item): int => (int) ($item->publishedElementId ?? $item->canonicalId))
            ->unique()->values()->all();

        if ($draftIds === [] && $elementIds === []) {
            return [];
        }

        $rows = DB::table(Table::ELEMENTS)
            ->where(fn (Builder $query) => $query->whereIn('draftId', $draftIds)->orWhereIn('id', $elementIds))
            ->get(['id', 'draftId', 'type']);
        $elementsByDraftId = [];
        $elementsById = [];

        foreach ($rows->groupBy('type') as $type => $typeRows) {
            if (! is_a($type, ElementInterface::class, true)) {
                continue;
            }

            $typeDraftIds = $typeRows->pluck('draftId')->filter()->map(fn ($id): int => (int) $id)->intersect($draftIds)->unique()->values()->all();
            $typeElementIds = $typeRows->pluck('id')->map(fn ($id): int => (int) $id)->intersect($elementIds)->values()->all();

            if ($typeDraftIds !== []) {
                $drafts = $this->withAuthors($type::find()
                    ->drafts()
                    ->provisionalDrafts(null)
                    ->whereIn('elements.draftId', $typeDraftIds)
                    ->site('*')
                    ->status(null))
                    ->all();
                $this->setCanonicals($type, $drafts);

                foreach ($drafts as $draft) {
                    $elementsByDraftId[$draft->draftId][] = $draft;
                }
            }

            if ($typeElementIds !== []) {
                foreach ($type::find()->id($typeElementIds)->drafts(null)->revisions(null)->site('*')->status(null)->all() as $element) {
                    $elementsById[$element->id][] = $element;
                }
            }
        }

        return $items
            ->mapWithKeys(fn (ReleaseItem $item): array => [$item->id => $item->draftId !== null
                ? $elementsByDraftId[$item->draftId] ?? []
                : $elementsById[$item->publishedElementId ?? $item->canonicalId] ?? []])
            ->all();
    }

    /**
     * @template TQuery of ElementQueryInterface
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function withAuthors(ElementQueryInterface $query): ElementQueryInterface
    {
        return $query instanceof EntryQuery ? $query->andWith(['authors', ['status' => null]]) : $query;
    }

    /**
     * Gives drafts the canonical elements they’d otherwise query one at a time, in their own sites.
     *
     * @param  class-string<ElementInterface>  $type
     * @param  list<ElementInterface>  $drafts
     */
    private function setCanonicals(string $type, array $drafts): void
    {
        $derivatives = array_filter($drafts, fn (ElementInterface $draft): bool => ! $draft->getIsCanonical());
        $canonicals = [];

        foreach (collect($derivatives)->groupBy(fn (ElementInterface $draft): string => (string) $draft->structureId) as $structureDrafts) {
            $query = $this->withAuthors($type::find()
                ->id($structureDrafts->map(fn (ElementInterface $draft): int => (int) $draft->getCanonicalId())->unique()->values()->all())
                ->structureId($structureDrafts->first()->structureId)
                ->site('*')
                ->status(null)
                ->trashed(null)
                ->ignorePlaceholders());

            foreach ($query->all() as $canonical) {
                $canonicals[$canonical->id][$canonical->siteId] = $canonical;
            }
        }

        foreach ($derivatives as $draft) {
            if ($canonical = $canonicals[$draft->getCanonicalId()][$draft->siteId] ?? null) {
                $draft->setCanonical($canonical);
            }
        }
    }

    public function schedule(Release $release, DateTimeInterface $publishAt, CraftUser $actor): Release
    {
        if ($publishAt <= now()) {
            throw new ReleaseException(t('The scheduled publication time must be in the future.'));
        }

        return DB::transaction(function () use ($release, $publishAt, $actor): Release {
            $release = $this->lockRelease($release->id);
            if (! $release->status->canTransitionTo(ReleaseStatus::Scheduled)) {
                throw new ReleaseException(t('Scheduled and completed releases cannot be changed.'));
            }
            $items = $this->lockReleaseDrafts($release);
            if (! $actor->can('publishReleases')) {
                throw new ReleaseException(t('You are not allowed to schedule releases.'), Response::HTTP_FORBIDDEN);
            }

            $release->publishedAt = Date::instance($publishAt);
            $this->lockRootIds(...$items->pluck('canonicalId')->map(fn ($id): int => (int) $id)->all());
            $readiness = $this->buildReadiness(collect([$release]), lockWorkflowRun: true)[$release->id];
            if (! $readiness->ready) {
                throw new ReleaseException(t('The release is not ready to be scheduled.'));
            }

            $release->transitionTo(ReleaseStatus::Scheduled, [
                'publishedAt' => $publishAt,
                'scheduledById' => $actor->getCraftUserId(),
                'lastError' => null,
            ]);

            return $release->refresh();
        });
    }

    public function unschedule(Release $release, CraftUser $actor): Release
    {
        abort_unless($actor->can('publishReleases'), Response::HTTP_FORBIDDEN, t('You are not allowed to publish releases.'));

        return DB::transaction(function () use ($release): Release {
            $release = $this->lockRelease($release->id);
            if (! $release->status->canTransitionTo(ReleaseStatus::Draft)) {
                throw new ReleaseException(t('Only scheduled releases can be unscheduled.'));
            }

            $release->transitionTo(ReleaseStatus::Draft, [
                'publishedAt' => null,
                'scheduledById' => null,
                'lastError' => null,
            ]);

            return $release->refresh();
        });
    }

    public function publish(Release $release, CraftUser $actor): Release
    {
        return $this->publishRelease($release, false, $actor);
    }

    /**
     * Returns whether any scheduled releases are due to be published.
     */
    public function hasDue(): bool
    {
        return $this->dueQuery()->exists();
    }

    public function publishDue(): int
    {
        $published = 0;
        $releaseIds = $this->dueQuery()
            ->orderBy('publishedAt')
            ->pluck('id');

        foreach ($releaseIds as $releaseId) {
            $release = Release::query()->find($releaseId);
            if ($release === null) {
                continue;
            }

            try {
                $this->publishRelease($release, true);
                $published++;
            } catch (Throwable) {
                continue;
            }
        }

        return $published;
    }

    /**
     * @template T
     *
     * @param  Closure(ElementInterface): T  $apply
     * @return T
     */
    public function publishAheadOfRelease(int $releaseId, ElementInterface $draft, CraftUser $actor, Closure $apply): mixed
    {
        $draftId = $this->draftId($draft);

        try {
            return $this->withElementLocks([$draft->getCanonicalId()], fn (Closure $ensureLocksHeld): mixed => DB::transaction(function () use ($releaseId, $draftId, $draft, $actor, $apply, $ensureLocksHeld): mixed {
                $release = $this->lockRelease($releaseId);
                $this->ensureEditable($release);
                $item = ReleaseItem::query()
                    ->where('releaseId', $release->id)
                    ->where('draftId', $draftId)
                    ->lockForUpdate()
                    ->first();

                if ($item === null) {
                    throw new ReleaseException(t('The draft is not attached to that release.'));
                }

                Draft::lockIds($draftId);
                $freshDraft = $this->freshDraft($draftId);
                if (! $actor->can('publishDraft', [Release::class, $freshDraft])) {
                    throw new ReleaseException(t('You are not allowed to publish this draft.'), Response::HTTP_FORBIDDEN);
                }

                $workflowDraft = $this->ensureReadyWorkflow($freshDraft, true);
                $draftToApply = $workflowDraft ?? $draft;
                $response = $apply($draftToApply);

                if (DB::table(Table::DRAFTS)->where('id', $draftId)->exists()) {
                    throw new EarlyPublicationFailed($response);
                }

                $item->delete();
                $this->unscheduleIfEmpty($release);
                $ensureLocksHeld();

                return $response;
            }));
        } catch (EarlyPublicationFailed $exception) {
            return $exception->response;
        }
    }

    private function publishRelease(Release $release, bool $scheduledExecution, ?CraftUser $actor = null): Release
    {
        try {
            [$publishedRelease, $failedRelease, $publicationFailure] = $this->publishReleaseInTransaction($release, $scheduledExecution, $actor);
        } catch (Throwable $exception) {
            $this->failStrandedPublication($release->id, $exception);

            throw $exception;
        }

        if ($publicationFailure instanceof Throwable) {
            $this->notifyPublicationFailure($failedRelease, $publicationFailure);

            throw $publicationFailure;
        }

        try {
            event(new ReleasePublished($publishedRelease));
        } catch (Throwable $exception) {
            report($exception);
        }

        return $publishedRelease;
    }

    /**
     * Publishes the release inside a transaction. If a draft fails to publish, the release moves to Failed.
     *
     * @return array{Release|null, Release|null, Throwable|null} the published release, or the failed release and its error
     */
    private function publishReleaseInTransaction(Release $release, bool $scheduledExecution, ?CraftUser $actor): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $canonicalIds = ReleaseItem::query()->where('releaseId', $release->id)->pluck('canonicalId')
                ->filter()->map(fn ($id): int => (int) $id)->all();

            try {
                return $this->withElementLocks($canonicalIds, fn (Closure $ensureLocksHeld): array => $this->publishLockedRelease($release, $scheduledExecution, $actor, $canonicalIds, $ensureLocksHeld));
            } catch (ReleasePublicationRetry) {
                continue;
            }
        }

        throw new ReleaseException(t('Release membership changed while publishing the release. Try again.'));
    }

    /**
     * @param  int[]  $canonicalIds  the members whose locks are held
     * @param  Closure(): void  $ensureLocksHeld  throws if a lock expired before the publication finished
     * @return array{Release|null, Release|null, Throwable|null}
     */
    private function publishLockedRelease(Release $release, bool $scheduledExecution, ?CraftUser $actor, array $canonicalIds, Closure $ensureLocksHeld): array
    {
        return DB::transaction(function () use ($release, $scheduledExecution, $actor, $canonicalIds, $ensureLocksHeld): array {
            $release = $this->lockRelease($release->id);
            if ($scheduledExecution && $release->status !== ReleaseStatus::Scheduled) {
                throw new ReleaseNotDue(t('The release is no longer scheduled.'));
            }

            if (! $release->status->canTransitionTo(ReleaseStatus::Publishing)) {
                throw new ReleaseException(t('This release cannot be published in its current state.'));
            }

            if ($scheduledExecution && ($release->publishedAt === null || $release->publishedAt->isFuture())) {
                throw new ReleaseNotDue(t('The release is not due yet.'));
            }

            $items = $this->lockReleaseDrafts($release);

            // A draft attached while this waited for the members' locks
            if (array_diff($items->pluck('canonicalId')->filter()->map(fn ($id): int => (int) $id)->all(), $canonicalIds)) {
                throw new ReleasePublicationRetry;
            }

            if ($actor !== null && ! $actor->can('publishReleases')) {
                throw new ReleaseException(t('You are not allowed to publish releases.'), Response::HTTP_FORBIDDEN);
            }

            try {
                $publishedRelease = DB::transaction(function () use ($release, $items, $ensureLocksHeld): Release {
                    $publishedRelease = $this->executePublication($release, $items);
                    $ensureLocksHeld();

                    return $publishedRelease;
                });

                return [$publishedRelease, null, null];
            } catch (Throwable $exception) {
                $connection = DB::connection();
                $physicalTransactionActive = $connection->getPdo()->inTransaction();
                if ($this->concurrencyErrorDetector->causedByConcurrencyError($exception) || ! $physicalTransactionActive) {
                    if (! $physicalTransactionActive && $connection->transactionLevel() > 0) {
                        $connection->rollBack(0);
                    }

                    throw $exception;
                }

                $release->refresh();
                // A failed release isn't scheduled anymore, so it drops the publication time it missed.
                $release->transitionTo(ReleaseStatus::Failed, [
                    'publishedAt' => null,
                    'lastError' => $exception->getMessage(),
                    'publishAttempts' => $release->publishAttempts + 1,
                ]);

                return [null, $release->refresh(), $exception];
            }
        }, 3);
    }

    /**
     * Moves a release that's still publishing to Failed after its publication threw.
     *
     * Publishing is normally set and resolved in one transaction, so it's never committed. When something commits
     * the transaction early, such as a MySQL statement with an implicit commit, the release would otherwise stay
     * Publishing, and nothing can publish, schedule or delete a release in that status.
     */
    private function failStrandedPublication(int $releaseId, Throwable $exception): void
    {
        $release = Release::query()->find($releaseId);

        if ($release?->status !== ReleaseStatus::Publishing) {
            return;
        }

        try {
            $release->transitionTo(ReleaseStatus::Failed, [
                'publishedAt' => null,
                'lastError' => $exception->getMessage(),
            ]);
        } catch (Throwable $transitionException) {
            report($transitionException);

            return;
        }

        $this->notifyPublicationFailure($release, $exception);
    }

    /** @param Collection<int, ReleaseItem> $items */
    private function executePublication(Release $release, Collection $items): Release
    {
        $this->lockRootIds(...$items->pluck('canonicalId')->map(fn ($id): int => (int) $id)->all());

        if ($items->isEmpty()) {
            throw new ReleaseException(t('The release has no drafts.'));
        }

        $release->transitionTo(ReleaseStatus::Publishing, [
            'lastError' => null,
            'publishAttempts' => $release->publishAttempts + 1,
        ]);

        // Group all activity from publishing the release, including structure moves
        ReleaseOperation::for($release)->scope(function () use ($items): void {
            foreach ($items as $item) {
                if ($item->draftId === null) {
                    throw new ReleaseException(t('The draft no longer exists.'));
                }

                $draft = $this->freshDraft((int) $item->draftId);
                if (! $draft::trackChanges() && ElementHelper::isOutdated($draft)) {
                    throw new ReleaseException(t('The live element changed after this draft was prepared.'));
                }

                if ($draft::trackChanges() && ElementHelper::isOutdated($draft)) {
                    app(Elements::class)->mergeCanonicalChanges($draft);
                }

                $this->ensureReadyWorkflow($draft, true);
                $item->update(['draftId' => null]);
                $canonical = $this->validateAndApplyDraft($draft);
                $item->update([
                    'draftId' => null,
                    'publishedElementId' => $canonical->id,
                    'publishedAt' => now(),
                ]);
            }
        });

        $release->transitionTo(ReleaseStatus::Published, [
            'publishedAt' => now(),
            'lastError' => null,
        ]);

        return $release->refresh()->load('items');
    }

    /**
     * @param  SupportCollection<int, Release>  $releases
     * @return array<int, ReleaseReadiness> indexed by release ID
     */
    private function buildReadiness(
        SupportCollection $releases,
        bool $lockWorkflowRun = false,
    ): array {
        $releaseItems = ReleaseItem::query()
            ->whereIn('releaseId', $releases->pluck('id')->all())
            ->orderBy('draftId')
            ->get();
        $itemReadiness = $this->itemsReadiness($releases, $releaseItems, $releaseItems, $lockWorkflowRun);
        $itemsByRelease = $releaseItems->groupBy('releaseId');
        $readiness = [];

        foreach ($releases as $release) {
            $errors = [];
            $itemErrors = [];
            $itemWarnings = [];
            $items = $itemsByRelease->get($release->id, collect());

            if ($items->isEmpty()) {
                $errors[] = t('The release has no drafts.');
            }

            foreach ($items as $item) {
                ['errors' => $errorsForItem, 'warnings' => $warningsForItem] = $itemReadiness[$item->id];
                if ($errorsForItem !== []) {
                    $itemErrors[$item->id] = $errorsForItem;
                }
                if ($warningsForItem !== []) {
                    $itemWarnings[$item->id] = $warningsForItem;
                }
            }

            $readiness[$release->id] = new ReleaseReadiness(
                ready: $errors === [] && $itemErrors === [],
                errors: $errors,
                warnings: [],
                itemErrors: $itemErrors,
                itemWarnings: $itemWarnings,
            );
        }

        return $readiness;
    }

    /**
     * Returns why a draft would stop its release from publishing. Only the
     * draft's own site is validated, as that's the one being edited.
     *
     * @return list<string>
     */
    public function draftBlockers(Release $release, ElementInterface $draft): array
    {
        $releaseItems = $release->items()->orderBy('draftId')->get();
        $item = $releaseItems->firstWhere('draftId', $this->draftId($draft));

        return $item !== null
            ? $this->itemsReadiness(collect([$release]), new Collection([$item]), $releaseItems, siteId: $draft->siteId)[$item->id]['errors']
            : [];
    }

    /**
     * Checks release items with a fixed number of queries, however many there are, apart from what validating
     * each draft queries.
     *
     * @param  SupportCollection<int, Release>  $releases  the items’ releases
     * @param  Collection<int, ReleaseItem>  $items  the items to check
     * @param  Collection<int, ReleaseItem>  $releaseItems  all the releases’ items
     * @param  int|null  $siteId  The only site to validate, or `null` for all of them.
     * @return array<int, array{errors: list<string>, warnings: list<string>}> indexed by item ID
     */
    private function itemsReadiness(
        SupportCollection $releases,
        Collection $items,
        Collection $releaseItems,
        bool $lockWorkflowRun = false,
        ?int $siteId = null,
    ): array {
        $releases = $releases->keyBy('id');
        $items = $items->keyBy('id');
        $itemElements = $this->itemElements($items->whereNotNull('draftId'));
        $primarySiteId = Sites::getPrimarySite()->id;
        $readiness = [];
        /** @var array<int, ElementInterface> $drafts indexed by item ID */
        $drafts = [];
        /** @var array<int, list<ElementInterface>> $approvalDrafts indexed by item ID */
        $approvalDrafts = [];

        foreach ($items as $item) {
            if ($item->draftId === null) {
                $readiness[$item->id] = ['errors' => [t('The draft no longer exists.')], 'warnings' => []];

                continue;
            }

            $siteDrafts = $itemElements[$item->id] ?? [];
            if ($siteDrafts === []) {
                $readiness[$item->id] = ['errors' => [t('The release draft no longer exists.')], 'warnings' => []];

                continue;
            }

            // Draft::findElement() prefers the primary site's draft, then the first site's.
            $draft = collect($siteDrafts)->firstWhere('siteId', $primarySiteId)
                ?? collect($siteDrafts)->sortBy('siteSettingsId')->first();

            // Deleting an element, or the section it's in, leaves its drafts
            // behind, so the draft loads but there's nothing left to apply it to.
            if (! $draft->getIsUnpublishedDraft() && $draft->getCanonical(true)->trashed) {
                $readiness[$item->id] = ['errors' => [t('The {type} has been deleted.', ['type' => $draft::lowerDisplayName()])], 'warnings' => []];

                continue;
            }

            $drafts[$item->id] = $draft;
            $approvalDrafts[$item->id] = array_values(array_filter($siteDrafts, $this->workflows->requiresApproval(...)));
        }

        $workflowRuns = $this->latestWorkflowRuns(
            collect($approvalDrafts)->filter()->keys()->map(fn (int $itemId): int => (int) $items[$itemId]->draftId)->all(),
            $lockWorkflowRun,
        );
        $linksToUnpublishedContent = $this->linksToUnpublishedContent($items->filter(fn (ReleaseItem $item): bool => isset($drafts[$item->id])), $drafts, $releaseItems);

        foreach ($drafts as $itemId => $draft) {
            $item = $items[$itemId];
            $errors = [];
            $warnings = [];

            if (ElementHelper::isOutdated($draft)) {
                if ($draft::trackChanges()) {
                    $warnings[] = t('Live changes will be merged into this draft before publication.');
                } else {
                    $errors[] = t('The live element changed after this draft was prepared.');
                }
            }

            try {
                $this->readyWorkflowDraft($approvalDrafts[$itemId], fn (): ?WorkflowRun => $workflowRuns[$item->draftId] ?? null);
            } catch (ReleaseException $exception) {
                $errors[] = $exception->getMessage();
            }

            $siteDrafts = array_values(array_filter(
                $itemElements[$itemId],
                fn (ElementInterface $siteDraft): bool => $siteId === null || $siteDraft->siteId === $siteId,
            ));

            foreach ($siteDrafts as $siteDraft) {
                $candidate = clone $siteDraft;
                if ($siteDraft instanceof Entry && $candidate instanceof Entry) {
                    $candidate->setAuthorIds($siteDraft->getAuthorIds());
                }
                if ($candidate::trackChanges() && ElementHelper::isOutdated($candidate)) {
                    $candidate->mergeCanonicalChanges();
                }
                if ($candidate->enabled && $candidate->getEnabledForSite()) {
                    $candidate->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
                }
                if (! $candidate->validate()) {
                    array_push($errors, ...$candidate->errors()->all());
                }
            }

            // Values shared across sites fail validation the same way in each one.
            $errors = array_values(array_unique($errors));

            $target = $releases[$item->releaseId]->publishedAt ?? now();
            $siteEntries = array_filter($siteDrafts, fn (ElementInterface $siteDraft): bool => $siteDraft instanceof Entry);
            if (array_any($siteEntries, fn (Entry $entry): bool => $entry->postDate !== null && $entry->postDate > $target)) {
                $warnings[] = t('This entry will remain pending in at least one site at the release time.');
            }
            if (array_any($siteEntries, fn (Entry $entry): bool => $entry->expiryDate !== null && $entry->expiryDate <= $target)) {
                $warnings[] = t('This entry will be expired in at least one site at the release time.');
            }

            if ($linksToUnpublishedContent[$itemId]) {
                $warnings[] = t('This draft links to unpublished content that is not part of the release.');
            }

            $readiness[$itemId] = ['errors' => $errors, 'warnings' => $warnings];
        }

        return $readiness;
    }

    /**
     * Returns which drafts, or the elements they own, relate to disabled elements or unpublished drafts outside
     * the draft's release.
     *
     * @param  Collection<int, ReleaseItem>  $items
     * @param  array<int, ElementInterface>  $drafts  indexed by item ID
     * @param  Collection<int, ReleaseItem>  $releaseItems  all the items’ releases’ items
     * @return array<int, bool> indexed by item ID
     */
    private function linksToUnpublishedContent(Collection $items, array $drafts, Collection $releaseItems): array
    {
        $draftElementIds = array_map(fn (ElementInterface $draft): int => (int) $draft->id, $drafts);
        $draftsBySource = $this->ownersByElementId(array_values(array_unique($draftElementIds)));
        $targetsByDraft = [];

        if ($draftsBySource !== []) {
            foreach (DB::table(Table::RELATIONS)->whereIn('sourceId', array_keys($draftsBySource))->get(['sourceId', 'targetId']) as $relation) {
                foreach (array_keys($draftsBySource[(int) $relation->sourceId]) as $draftElementId) {
                    $targetsByDraft[$draftElementId][(int) $relation->targetId] = true;
                }
            }
        }

        $unpublishedTargets = $targetsByDraft === [] ? collect() : DB::table(Table::ELEMENTS)
            ->whereIn('id', array_keys(array_replace(...array_values($targetsByDraft))))
            ->where(function (Builder $query): void {
                $query
                    ->where('enabled', false)
                    ->orWhere(function (Builder $query): void {
                        $query->whereNotNull('draftId')->whereNull('canonicalId');
                    });
            })
            ->get(['id', 'draftId'])
            ->keyBy('id');

        $releaseMembers = [];
        foreach ($releaseItems as $releaseItem) {
            $releaseMembers[$releaseItem->releaseId]['canonicalIds'][(int) $releaseItem->canonicalId] = true;
            if ($releaseItem->draftId !== null) {
                $releaseMembers[$releaseItem->releaseId]['draftIds'][(int) $releaseItem->draftId] = true;
            }
        }

        return $items->mapWithKeys(function (ReleaseItem $item) use ($draftElementIds, $targetsByDraft, $unpublishedTargets, $releaseMembers): array {
            $members = $releaseMembers[$item->releaseId];

            return [$item->id => collect(array_keys($targetsByDraft[$draftElementIds[$item->id]] ?? []))
                ->contains(fn (int $targetId): bool => ($target = $unpublishedTargets->get($targetId)) !== null
                    && ! isset($members['canonicalIds'][$targetId])
                    && ($target->draftId === null || ! isset($members['draftIds'][(int) $target->draftId])))];
        })->all();
    }

    /**
     * Returns the given elements and every element they own, nested or not, with the given elements that own them.
     *
     * @param  list<int>  $ownerIds
     * @return array<int, array<int, true>> owner IDs indexed by element ID
     */
    private function ownersByElementId(array $ownerIds): array
    {
        $owners = [];
        foreach ($ownerIds as $ownerId) {
            $owners[$ownerId][$ownerId] = true;
        }
        $unresolvedOwnerIds = $ownerIds;

        while ($unresolvedOwnerIds !== []) {
            $next = [];

            foreach (DB::table(Table::ELEMENTS_OWNERS)->whereIn('ownerId', $unresolvedOwnerIds)->get(['ownerId', 'elementId']) as $row) {
                $elementId = (int) $row->elementId;
                foreach (array_keys($owners[(int) $row->ownerId]) as $ownerId) {
                    if (! isset($owners[$elementId][$ownerId])) {
                        $owners[$elementId][$ownerId] = true;
                        $next[$elementId] = true;
                    }
                }
            }

            $unresolvedOwnerIds = array_keys($next);
        }

        return $owners;
    }

    /**
     * Runs a callback while holding the locks of the given canonical elements and the elements nested in them.
     *
     * Call it before opening a transaction. Writes to an element take its lock before they lock rows, and a
     * transaction’s reads could miss writes that finished while it waited. Taking the locks in ID order keeps
     * publications from deadlocking with each other. Once it holds them, it looks for nested elements again,
     * since a save may have added some while it waited, and starts over with those too.
     *
     * The locks can expire while it waits for later ones, or while the callback runs, and nested element
     * writes don’t take them again to notice. So it extends them all before calling the callback, and passes
     * the callback a closure that extends them again, or throws if one expired. Call that closure just before
     * the transaction commits.
     *
     * @template T
     *
     * @param  array<int|null>  $canonicalIds
     * @param  Closure(Closure(): void): T  $callback
     * @return T
     */
    private function withElementLocks(array $canonicalIds, Closure $callback): mixed
    {
        $canonicalIds = array_values(array_filter($canonicalIds));
        $ids = $this->withNestedElementIds($canonicalIds);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $nestedElementsChanged = false;
            $lockedIds = $ids;
            $ensureLocksHeld = function () use ($lockedIds): void {
                foreach ($lockedIds as $id) {
                    app(ElementLocks::class)->extend($id);
                }
            };
            $locked = function () use ($canonicalIds, $lockedIds, $callback, $ensureLocksHeld, &$ids, &$nestedElementsChanged): mixed {
                $ids = $this->withNestedElementIds($canonicalIds);
                if (array_diff($ids, $lockedIds)) {
                    $ids = array_values(array_unique([...$ids, ...$lockedIds]));
                    $nestedElementsChanged = true;

                    throw new ReleasePublicationRetry;
                }

                $ensureLocksHeld();

                return $callback($ensureLocksHeld);
            };

            rsort($lockedIds);
            foreach ($lockedIds as $id) {
                $locked = fn (): mixed => app(ElementLocks::class)->withLock($id, $locked, waitSeconds: 10);
            }

            try {
                return $locked();
            } catch (ReleasePublicationRetry $exception) {
                if (! $nestedElementsChanged) {
                    throw $exception;
                }
            }
        }

        throw new ReleaseException(t('Release membership changed while publishing the release. Try again.'));
    }

    /**
     * Returns the given element IDs along with the IDs of the elements nested in them, at any depth.
     *
     * Publishing merges changes to nested elements, such as Matrix entries, into the draft’s copies.
     *
     * @param  int[]  $ids
     * @return int[]
     */
    private function withNestedElementIds(array $ids): array
    {
        $unresolvedIds = $ids;

        while ($unresolvedIds !== []) {
            $unresolvedIds = array_values(array_diff(
                DB::table(Table::ELEMENTS_OWNERS)->whereIn('ownerId', $unresolvedIds)->pluck('elementId')->map(fn ($id): int => (int) $id)->all(),
                $ids,
            ));
            array_push($ids, ...$unresolvedIds);
        }

        return array_values(array_unique($ids));
    }

    private function lockRootIds(int ...$rootIds): void
    {
        $rootIds = array_values(array_unique($rootIds));
        sort($rootIds);

        if ($rootIds === []) {
            return;
        }

        DB::table(Table::ELEMENTS)
            ->whereIn('id', $rootIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    private function ensureReadyWorkflow(ElementInterface $draft, bool $lockRun = false): ?ElementInterface
    {
        return $this->readyWorkflowDraft(
            array_values(array_filter($this->localizedDrafts($draft), $this->workflows->requiresApproval(...))),
            fn (): ?WorkflowRun => $this->latestWorkflowRuns([(int) $draft->draftId], $lockRun)[$draft->draftId] ?? null,
        );
    }

    /**
     * Returns the site draft a workflow approved, or `null` when none of them needs approval.
     *
     * @param  list<ElementInterface>  $approvalDrafts  the draft's sites that need approval
     * @param  Closure(): ?WorkflowRun  $latestRun
     */
    private function readyWorkflowDraft(array $approvalDrafts, Closure $latestRun): ?ElementInterface
    {
        if ($approvalDrafts === []) {
            return null;
        }

        if ($latestRun()?->status !== WorkflowStatus::Approved) {
            throw new ReleaseException(t('The draft must complete its approval workflow before it can be added or published.'));
        }

        return $approvalDrafts[0];
    }

    /**
     * @param  list<int>  $draftIds
     * @return array<int, WorkflowRun> each draft's latest workflow run, indexed by draft ID
     */
    private function latestWorkflowRuns(array $draftIds, bool $lockForUpdate): array
    {
        if ($draftIds === []) {
            return [];
        }

        return WorkflowRun::query()
            ->whereIn('id', WorkflowRun::query()->selectRaw('max(id)')->whereIn('draftId', $draftIds)->groupBy('draftId'))
            ->when($lockForUpdate, fn (EloquentBuilder $query) => $query->lockForUpdate())
            ->get()
            ->keyBy('draftId')
            ->all();
    }

    private function ensureAttachableDraft(ElementInterface $draft): void
    {
        if (
            ! $draft::hasDrafts()
            || ($draft instanceof NestedElementInterface && $draft->getPrimaryOwnerId() !== null)
            || ! $draft->getIsDraft()
            || $draft->isProvisionalDraft
            || ! $draft->draftId
        ) {
            throw new ReleaseException(t('Only saved, named root drafts can be attached to a release.'));
        }
    }

    private function ensurePersistedDraftIsSaved(int $draftId): void
    {
        $saved = DB::table(Table::DRAFTS)
            ->where('id', $draftId)
            ->lockForUpdate()
            ->value('saved');

        if (! $saved) {
            throw new ReleaseException(t('Only saved, named root drafts can be attached to a release.'));
        }
    }

    private function ensureMutable(Release $release): void
    {
        if (! $release->status->isMutable()) {
            throw new ReleaseException(t('Scheduled and completed releases cannot be changed.'));
        }
    }

    private function ensureEditable(Release $release): void
    {
        if (! $release->status->isEditable()) {
            throw new ReleaseException(t('Releases that are publishing or published cannot be changed.'));
        }
    }

    /** Returns a scheduled release to a draft once it has no drafts left to publish. */
    private function unscheduleIfEmpty(Release $release): void
    {
        // Deleting a draft can already have unscheduled the release through withElementDeletion()
        $release->refresh();

        if ($release->status === ReleaseStatus::Scheduled && ! $release->items()->exists()) {
            $release->transitionTo(ReleaseStatus::Draft, [
                'publishedAt' => null,
                'scheduledById' => null,
                'lastError' => null,
            ]);
        }
    }

    /** @return EloquentBuilder<Release> */
    private function dueQuery(): EloquentBuilder
    {
        return Release::query()
            ->where('status', ReleaseStatus::Scheduled)
            ->where('publishedAt', '<=', Query::prepareDateForDb(now()));
    }

    private function lockRelease(int $releaseId): Release
    {
        return Release::query()->lockForUpdate()->find($releaseId)
            ?? throw new ReleaseException(t('The release no longer exists.'));
    }

    private function freshDraft(int $draftId): ElementInterface
    {
        return Draft::findElement($draftId) ?? throw new ReleaseException(t('The release draft no longer exists.'));
    }

    private function validateAndApplyDraft(ElementInterface $draft): ElementInterface
    {
        $workflowDraft = collect($this->localizedDrafts($draft))
            ->first($this->workflows->requiresApproval(...));
        $draftToApply = $draft;

        if ($workflowDraft !== null) {
            // Cloning marks every attribute and field as dirty, which would record them all as changed by the draft
            $draftToApply = clone $workflowDraft;
            $draftToApply->setDirtyAttributes($workflowDraft->getDirtyAttributes(), false);
            $draftToApply->setDirtyFields($workflowDraft->getDirtyFields(), false);
        }

        $drafts = app(Drafts::class);

        if (! $drafts->saveDraftForApplying($draftToApply, Sites::isMultiSite())) {
            // Cross-site errors link to the invalid site for the element editor;
            // a release reports them as text in its error, notifications and MCP.
            $errors = array_map(
                fn (string $error): string => trim(Html::decode(strip_tags($error))),
                $draftToApply->errors()->all(),
            );

            throw new ReleaseException(
                implode(' ', $errors) ?: t('The draft could not be validated for publication.'),
            );
        }

        return $drafts->applyDraft($draftToApply);
    }

    /** @return list<ElementInterface> */
    private function localizedDrafts(ElementInterface $draft): array
    {
        if (! is_int($draft->draftId) || $draft->draftId < 1) {
            return [$draft];
        }

        return $draft::find()
            ->draftId($draft->draftId)
            ->site('*')
            ->status(null)
            ->all();
    }

    /** @return list<int> */
    private function owningDraftIds(ElementInterface $element): array
    {
        $draftIds = [];
        $visited = [];

        while (true) {
            $objectId = spl_object_id($element);
            if (isset($visited[$objectId])) {
                break;
            }
            $visited[$objectId] = true;

            if ($element->getIsDraft() && $element->draftId) {
                $draftIds[] = (int) $element->draftId;
            }

            if (! $element instanceof NestedElementInterface) {
                break;
            }

            $owner = $element->getOwner();
            if ($owner === null) {
                break;
            }

            $element = $owner;
        }

        return array_values(array_unique($draftIds));
    }

    /** @return Collection<int, ReleaseItem> */
    private function lockReleaseDrafts(Release $release): Collection
    {
        $items = ReleaseItem::query()
            ->where('releaseId', $release->id)
            ->orderBy('draftId')
            ->lockForUpdate()
            ->get();
        $draftIds = $items->pluck('draftId')->filter()->map(fn ($id): int => (int) $id)->all();
        Draft::lockIds(...$draftIds);

        return $items;
    }

    private function notifyPublicationFailure(Release $release, Throwable $exception): void
    {
        try {
            Log::error("Release {$release->id} failed to publish: {$exception->getMessage()}", [
                'releaseId' => $release->id,
                'exception' => $exception,
            ]);
        } catch (Throwable $loggingException) {
            report($loggingException);
        }

        try {
            $managers = User::find()
                ->status(User::STATUS_ACTIVE)
                ->collect()
                ->filter(fn (User $user): bool => $user->can('manageReleases'));

            Notification::send($managers, new ReleaseFailed($release, $exception->getMessage()));
        } catch (Throwable $notificationException) {
            report($notificationException);
        }
    }

    private function draftId(ElementInterface|int $draft): int
    {
        $draftId = $draft instanceof ElementInterface ? $draft->draftId : $draft;
        if (! is_int($draftId) || $draftId < 1) {
            throw new ReleaseException(t('A saved draft is required.'));
        }

        return $draftId;
    }
}
