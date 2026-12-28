<?php

declare(strict_types=1);

namespace CraftCms\Cms\Search\Jobs;

use CraftCms\Cms\Database\Expressions\Cast;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Queue\BatchedJob;
use CraftCms\Cms\Search\Search;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Json;
use Illuminate\Database\Query\Builder;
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

    /** @var list<object> */
    private array $replacements = [];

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

        $item->title = $title;
        $item->content = $content;
        $this->replacements[] = $item;
    }

    #[Override]
    protected function afterBatch(): void
    {
        $items = $this->replacements;
        $this->replacements = [];
        if ($items === []) {
            return;
        }

        DB::transaction(function () use ($items): void {
            // Owners must see all their nested entries' replacements when we rebuild their keywords.
            foreach ($items as $item) {
                DB::table(Table::ELEMENTS_SITES)
                    ->where('id', $item->id)
                    ->update(['title' => $item->title, 'content' => $item->content]);
            }

            $refreshed = [];
            foreach ($items as $item) {
                $element = Elements::getElementById($item->elementId, $item->type, $item->siteId, [
                    'archived' => (bool) $item->archived,
                    'trashed' => null,
                ]);
                if ($element) {
                    $this->refreshElement($element, $refreshed);
                }
            }
        });
    }

    /** @param array<string, true> $refreshed */
    private function refreshElement(ElementInterface $element, array &$refreshed): void
    {
        $key = "$element->id:$element->siteId";
        if (isset($refreshed[$key])) {
            return;
        }
        $refreshed[$key] = true;

        if (! ElementHelper::isRevision($element) && ! app(Search::class)->tryIndexElementAttributes($element)) {
            throw new RuntimeException("Could not acquire the search index lock for element $element->id in site $element->siteId.");
        }
        ElementCaches::invalidateForElementAfterCommit($element);

        if ($element instanceof NestedElementInterface && $element->getField()?->searchable) {
            foreach ($element->getOwners(['site' => $element->getSite(), 'revisions' => false]) as $owner) {
                $this->refreshElement($owner, $refreshed);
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
