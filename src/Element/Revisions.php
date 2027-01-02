<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Activity\EventTypes\RevisionRestored;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Events\ElementRevertingToRevision;
use CraftCms\Cms\Element\Events\RevertedToRevision;
use CraftCms\Cms\Element\Events\RevisionCreated;
use CraftCms\Cms\Element\Events\RevisionCreating;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Jobs\PruneRevisions;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Activities;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
readonly class Revisions
{
    public function __construct(
        private Elements $elements,
    ) {}

    /**
     * Creates a new revision for the given element and returns its ID.
     *
     * If the element appears to have not changed since its last revision, its last revision’s ID will be returned instead.
     *
     * @param  ElementInterface  $canonical  The element to create a revision for
     * @param  int|null  $creatorId  The user ID that the revision should be attributed to
     * @param  string|null  $notes  The revision notes
     * @param  array<string,mixed>  $newAttributes  any attributes to apply to the draft
     * @param  bool  $force  Whether to force a new revision even if the element doesn't appear to have changed since the last revision
     * @return int The revision ID
     *
     * @throws Throwable
     */
    public function createRevision(
        ElementInterface $canonical,
        ?int $creatorId = null,
        ?string $notes = null,
        array $newAttributes = [],
        bool $force = false,
    ): int {
        // Make sure the source isn't a draft or revision
        if ($canonical->getIsDraft() || $canonical->getIsRevision()) {
            throw new InvalidArgumentException('Cannot create a revision from another revision or draft.');
        }

        $lockKey = 'revision:'.$canonical->id;
        $mutex = Cache::lock($lockKey, 30);
        $mutex->block(3);

        $num = Arr::pull($newAttributes, 'revisionNum');
        $allocateNum = ! $force || ! $num;
        $lastRevisionInfo = null;

        try {
            if ($allocateNum) {
                $lastRevisionInfo = DB::useWriteConnectionWhenReading()
                    ->table(Table::ELEMENTS, 'e')
                    ->select(['e.id', 'r.num', 'e.dateCreated'])
                    ->join(Table::REVISIONS.' as r', 'r.id', 'e.revisionId')
                    ->where('r.canonicalId', $canonical->id)
                    ->orderByDesc('r.num')
                    ->first();

                if (
                    ! $force &&
                    $lastRevisionInfo &&
                    DateTimeHelper::toDateTime($lastRevisionInfo->dateCreated)->getTimestamp() === $canonical->dateUpdated->getTimestamp() &&
                    // Make sure all its data is in-tact
                    $canonical::find()->id($lastRevisionInfo->id)->revisions()->status(null)->siteId($canonical->siteId)->exists()
                ) {
                    // The canonical element hasn't been updated since the last revision's creation date,
                    // so there's no need to create a new one
                    return $lastRevisionInfo->id;
                }

                // Get the next revision number for this element
                if ($lastRevisionInfo) {
                    $num = $lastRevisionInfo->num + 1;
                } else {
                    $num = 1;
                }
            }

            $creatorId ??= currentUser()?->getCraftUserId();

            event($event = new RevisionCreating(
                canonical: $canonical,
                revisionNum: $num,
                creatorId: $creatorId,
                revisionNotes: $notes,
            ));

            // only bail early if we have at least one revision
            if ($event->handled && $lastRevisionInfo) {
                return $lastRevisionInfo->id;
            }

            $notes = $event->revisionNotes;
            $creatorId = $event->creatorId;
            $canonical = $event->canonical;

            DB::beginTransaction();
            try {
                // Even if no existing revision info was found, there could be an orphaned row in there.
                // When the number was allocated here, a row that has an element belongs to a concurrent
                // request, so leave it for the unique index to reject this one.
                DB::table(Table::REVISIONS)
                    ->where('canonicalId', $canonical->id)
                    ->where('num', $num)
                    ->when($allocateNum, fn (Builder $query) => $query->whereNotExists(
                        DB::table(Table::ELEMENTS.' as e')->selectRaw('1')->whereColumn('e.revisionId', Table::REVISIONS.'.id'),
                    ))
                    ->delete();

                // Create the revision row
                $newAttributes['revisionId'] = DB::table(Table::REVISIONS)->insertGetId([
                    'canonicalId' => $canonical->id,
                    'creatorId' => $creatorId,
                    'num' => $num,
                    'notes' => $notes,
                ]);

                // Duplicate the element
                $newAttributes['canonicalId'] = $canonical->id;
                $newAttributes['revisionCreatorId'] = $creatorId;
                $newAttributes['revisionNum'] = $num;
                $newAttributes['revisionNotes'] = $notes;

                $newAttributes['dateCreated'] ??= $canonical->dateUpdated;

                $revision = $this->elements->duplicateElement(
                    element: $canonical,
                    newAttributes: $newAttributes,
                    copyModifiedFields: true,
                );

                DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            event(new RevisionCreated(
                canonical: $canonical,
                revisionNum: $num,
                creatorId: $creatorId,
                revisionNotes: $notes,
                revision: $revision,
            ));
        } finally {
            $mutex->release();
        }

        // Prune any excess revisions, once the save commits. Pruning within the save's transaction (with the
        // `sync` queue) would keep the deleted revisions' rows locked until then, and deadlock against other saves.
        if (Cms::config()->maxRevisions) {
            dispatch(new PruneRevisions(
                elementType: $canonical::class,
                canonicalId: $canonical->id,
                siteId: $canonical->siteId,
            ))->onQueue(Cms::config()->queue->lowPriorityName)->afterCommit();
        }

        return $revision->id;
    }

    /**
     * Reverts an element to a revision and creates a new revision for the element.
     *
     * @param  ElementInterface  $revision  The revision whose source element should be reverted to
     * @param  int  $creatorId  The user ID that the new revision should be attributed to
     * @return ElementInterface The new source element
     *
     * @throws InvalidElementException
     * @throws LockTimeoutException if another process holds the source element’s lock
     * @throws Throwable
     */
    public function revertToRevision(ElementInterface $revision, int $creatorId): ElementInterface
    {
        return app(ElementLocks::class)->withLock($revision->getCanonicalId(), fn () => DB::transaction(function () use ($revision, $creatorId): ElementInterface {
            $canonical = $revision->getCanonical();

            event(new ElementRevertingToRevision(
                canonical: $canonical,
                revisionNum: $revision->revisionNum,
                creatorId: $creatorId,
                revisionNotes: $revision->revisionNotes,
                revision: $revision,
            ));

            // "Duplicate" the revision with the source element’s ID and UID
            $newSource = $this->elements->updateCanonicalElement($revision, [
                'revisionCreatorId' => $creatorId,
                'revisionNotes' => t('Reverted content from revision {num}.', ['num' => $revision->revisionNum]),
            ]);

            Activities::record(new RevisionRestored(
                subject: $newSource,
                site: Sites::getSiteById($newSource->siteId),
                revisionNum: $revision->revisionNum,
            ));

            event(new RevertedToRevision(
                canonical: $canonical,
                revisionNum: $revision->revisionNum,
                creatorId: $creatorId,
                revisionNotes: $revision->revisionNotes,
                revision: $revision,
            ));

            return $newSource;
        }));
    }
}
