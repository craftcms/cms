<?php

declare(strict_types=1);

namespace CraftCms\Cms\Search\Jobs;

use CraftCms\Cms\Database\Expressions\Cast;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Queue\BatchedJob;
use CraftCms\Cms\Queue\Contracts\Batchable;
use CraftCms\Cms\Queue\QueryBatcher;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Override;
use RuntimeException;

/**
 * Finds and replaces text in element content.
 *
 * @since 6.0.0
 */
class FindAndReplace extends BatchedJob
{
    /**
     * The ID of the last row that was processed.
     */
    public int $lastId = 0;

    /** @var array<string, ElementInterface> */
    private array $pendingOwners = [];

    /** @var array<string, true> */
    private array $locked = [];

    private ?int $transactionLevel = null;

    public function __construct(
        public string $find,
        public string $replace,
        protected ?string $description = null,
    ) {
        parent::__construct();
    }

    protected function getQuery(): Builder
    {
        return DB::table(Table::ELEMENTS_SITES)
            ->join(Table::ELEMENTS, 'elements.id', '=', 'elements_sites.elementId')
            ->select(['elements_sites.id', 'elementId', 'siteId', 'title', 'content', 'elements.type', 'elements.archived'])
            ->orderBy('elements_sites.id')
            ->where('elements_sites.id', '>', $this->lastId)
            ->when($this->find === '', fn (Builder $query) => $query->whereRaw('0 = 1'))
            ->where(function (Builder $query): void {
                $query->where('title', 'like', "%$this->find%");

                if (DB::isSqlite()) {
                    $query->orWhereRaw(
                        "exists (select 1 from json_tree(content) where type = 'text' and instr(atom, ?) > 0)",
                        [$this->find],
                    );
                } else {
                    $query->orWhereLike(DB::isPgsql() ? new Cast('content', 'TEXT') : 'content', "%$this->find%");
                }
            });
    }

    /**
     * A replaced row can drop out of the query or still match it, so each batch
     * queries the rows after the last processed one, from the start, rather than
     * skipping those already processed.
     */
    #[Override]
    protected function queryOffset(): int
    {
        return -$this->itemOffset;
    }

    #[Override]
    protected function loadData(): Batchable
    {
        if (! DB::isSqlite()) {
            return parent::loadData();
        }

        // SQLite blocks cancellation writes until commit. End the batch early
        // rather than committing part of a batch that the queue might retry.
        return new readonly class($this->getQuery(), $this->queryOffset(), $this->queryLimit()) extends QueryBatcher
        {
            #[Override]
            public function getSlice(int $offset, int $limit): iterable
            {
                $items = parent::getSlice($offset, $limit);
                $deadline = now()->addSecond();
                foreach ($items as $item) {
                    yield $item;
                    if ($deadline->isPast()) {
                        break;
                    }
                }
            }
        };
    }

    #[Override]
    public function handle(): void
    {
        try {
            parent::handle();
        } finally {
            $this->rollBackReplacements();
            $this->pendingOwners = [];
        }
    }

    #[Override]
    public function shouldStillRun(): bool
    {
        if (parent::shouldStillRun()) {
            return true;
        }

        // Roll back before BatchedJob deletes the cancelled job from the database.
        $this->rollBackReplacements();

        return false;
    }

    private function rollBackReplacements(): void
    {
        if ($this->transactionLevel !== null) {
            DB::rollBack($this->transactionLevel);
            $this->transactionLevel = null;
        }
    }

    #[Override]
    protected function setProgress(int $progress, ?string $label = null): void
    {
        // Keep the progress row available for cancellation while the batch runs.
        if ($this->transactionLevel === null) {
            parent::setProgress($progress, $label);
        }
    }

    protected function processItem(mixed $item): void
    {
        $this->lastId = (int) $item->id;

        if (is_string($item->content)) {
            $item->content = Json::decode($item->content);
        }

        $title = $item->title;
        $content = $item->content;
        $this->replaceRecursive($title);
        $this->replaceRecursive($content);

        if ($title === $item->title && $content === $item->content) {
            return;
        }

        if ($this->transactionLevel === null) {
            $this->transactionLevel = DB::transactionLevel();
            // Cancellation checks must see other connections' writes.
            if ($this->transactionLevel === 0 && DB::isMysql()) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }
            DB::beginTransaction();
        }

        DB::table(Table::ELEMENTS_SITES)
            ->where('id', $item->id)
            ->update(['title' => $title, 'content' => $content]);

        $element = Elements::getElementById($item->elementId, $item->type, $item->siteId, [
            'archived' => (bool) $item->archived,
            'trashed' => null,
        ]);
        $owners = [];
        if ($element) {
            $this->refreshElement($element);
            unset($this->pendingOwners["$element->id:$element->siteId"]);
            $this->collectOwners($element, $owners);
        }

        // Consecutive siblings share a single refresh of their owners' Matrix fields.
        foreach (array_diff_key($this->pendingOwners, $owners) as $owner) {
            $this->refreshElement($owner);
        }
        $this->pendingOwners = $owners;
    }

    #[Override]
    protected function afterBatch(): void
    {
        if ($this->transactionLevel === null) {
            return;
        }

        foreach ($this->pendingOwners as $owner) {
            $this->refreshElement($owner);
        }
        if (! $this->shouldStillRun()) {
            return;
        }

        DB::commit();
        $this->transactionLevel = null;
        $this->pendingOwners = [];
    }

    #[Override]
    protected function spawnNextBatch(): void
    {
        if (! $this->shouldStillRun()) {
            return;
        }

        // Only a synchronous continuation shares this transaction and its locks.
        if ($this->job instanceof SyncJob) {
            parent::spawnNextBatch();
        } else {
            DB::afterCommit(fn () => parent::spawnNextBatch());
        }
    }

    private function refreshElement(ElementInterface $element): void
    {
        if (! ElementHelper::isRevision($element)) {
            $key = "searchindex:$element->id:$element->siteId";
            if (! isset($this->locked[$key])) {
                $lock = Cache::lock($key, max(30, $this->timeout));
                if (! $lock->get()) {
                    throw new RuntimeException("Could not acquire the search index lock: $key");
                }
                $this->locked[$key] = true;
                $release = function () use ($key, $lock): void {
                    unset($this->locked[$key]);
                    $lock->release();
                };
                DB::afterCommit($release);
                DB::afterRollBack($release);
            }

            app(Search::class)->writeKeywords($element, null);
        }
        ElementCaches::invalidateForElementAfterCommit($element);
    }

    /** @param array<string, ElementInterface> $owners */
    private function collectOwners(ElementInterface $element, array &$owners): void
    {
        if ($element instanceof NestedElementInterface && $element->getField()?->searchable) {
            foreach ($element->getOwners(['site' => $element->getSite(), 'revisions' => false]) as $owner) {
                $key = "$owner->id:$owner->siteId";
                if (! isset($owners[$key])) {
                    $owners[$key] = $owner;
                    $this->collectOwners($owner, $owners);
                }
            }
        }
    }

    /**
     * Recursively replaces text in a value.
     */
    private function replaceRecursive(mixed &$value): void
    {
        if ($value === null) {
            return;
        }

        if (is_string($value)) {
            $value = str_replace($this->find, $this->replace, $value);

            return;
        }

        foreach ($value as &$v) {
            if (is_string($v) || is_array($v)) {
                $this->replaceRecursive($v);
            }
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return I18N::prep('Replacing "{find}" with "{replace}"', [
            'find' => $this->find,
            'replace' => $this->replace,
        ]);
    }
}
