<?php

declare(strict_types=1);

namespace CraftCms\Cms\Search;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Claim;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Search\Events\KeywordsIndexing;
use CraftCms\Cms\Search\Events\SearchPerformed;
use CraftCms\Cms\Search\Events\SearchResultsResolving;
use CraftCms\Cms\Search\Events\SearchScoresResolving;
use CraftCms\Cms\Search\Events\SearchStarting;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\MemoizableArray;
use CraftCms\Cms\Support\Search as SearchHelper;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * @since 6.0.0
 */
#[Singleton]
class Search
{
    /**
     * @var bool Whether fulltext searches should be used ever. (MySQL only.)
     */
    public bool $useFullText = true;

    /**
     * @var int|null The minimum word length that keywords must be in order to use a full-text search (MySQL only).
     */
    public ?int $minFullTextWordLength = null;

    private readonly bool $isMysql;

    private readonly bool $isPgsql;

    /** @var list<string>|null */
    private ?array $mysqlStopWords = null;

    /**
     * @var int Because the `keywords` column in the search index table is a
     *          B-TREE index on Postgres, you can get an "index row size exceeds maximum
     *          for index" error with a lot of data. This value is a hard limit to
     *          truncate search index data for a single row in Postgres.
     */
    public int $maxPostgresKeywordLength = 2450;

    public function __construct()
    {
        $this->isMysql = DB::isMysql();
        $this->isPgsql = DB::isPgsql();

        if ($this->isMysql && ! isset($this->minFullTextWordLength)) {
            $this->minFullTextWordLength = 4;
        }
    }

    /** @param list<string>|null $fieldHandles */
    public function indexElementAttributes(ElementInterface $element, ?array $fieldHandles = null): bool
    {
        $mutex = Cache::lock("searchindex:$element->id:$element->siteId", 30);

        if (! $mutex->get()) {
            return true;
        }

        try {
            $this->writeKeywords($element, $fieldHandles);
        } finally {
            $mutex->release();
        }

        return true;
    }

    /**
     * The caller must hold the search index lock for this element and site.
     *
     * @param  list<string>|null  $fieldHandles
     *
     * @internal
     */
    public function writeKeywords(ElementInterface $element, ?array $fieldHandles): void
    {
        $customFields = array_values(array_filter(
            $element->getFieldLayout()?->getCustomFields() ?? [],
            fn (FieldInterface $field): bool => $field->searchable && $field->layoutElement !== null,
        ));

        // Reindex every instance of a field when any of its instances is being reindexed, so rows
        // indexed before keywords were split by layout element (which cover every instance) are
        // always replaced as a whole.
        /** @var array<int, true>|null $updateFieldIds */
        $updateFieldIds = null;

        if ($fieldHandles !== null) {
            $fieldHandles = array_flip($fieldHandles);
            $updateFieldIds = [];

            foreach ($customFields as $field) {
                if (isset($fieldHandles[$field->handle])) {
                    $updateFieldIds[$field->id] = true;
                }
            }
        }

        /** @var array<string, FieldInterface> $updateFields */
        $updateFields = [];
        /** @var array<string, int> $ignoreFields */
        $ignoreFields = [];

        foreach ($customFields as $field) {
            if ($updateFieldIds === null || isset($updateFieldIds[$field->id])) {
                $updateFields[$field->layoutElement->uid] = $field;
            } else {
                $ignoreFields[$field->layoutElement->uid] = $field->id;
            }
        }

        $ignoreFieldIds = array_values(array_unique($ignoreFields));

        $staleKeywords = DB::table(Table::SEARCHINDEX)
            ->useWritePdo()
            ->where('elementId', $element->id)
            ->where('siteId', $element->siteId)
            ->unless(
                $ignoreFields === [],
                fn (Builder $query) => $query->whereNotIn('layoutElementUid', array_keys($ignoreFields)),
            )
            ->unless(
                $ignoreFieldIds === [],
                fn (Builder $query) => $query->whereNot(fn (Builder $query) => $query
                    ->where('layoutElementUid', '0')
                    ->whereIn('fieldId', array_map(fn (int $fieldId): string => (string) $fieldId, $ignoreFieldIds))),
            );

        // Only issue the delete if there’s something to delete: a delete that matches nothing, such as for a
        // new element, can take a gap lock on the primary index and deadlock against other transactions
        // inserting keywords for their own new elements.
        $deletedStaleKeywords = $staleKeywords->exists();
        if ($deletedStaleKeywords) {
            $staleKeywords->delete();
        }

        $rows = [];

        foreach ($this->searchableAttributes($element) as $attribute) {
            $value = $element->getSearchKeywords($attribute);
            $rows[] = $this->keywordsRow($element, $value, attribute: $attribute);
        }

        foreach ($updateFields as $layoutElementUid => $field) {
            $fieldValue = $element->getFieldValue($field->handle);
            $keywords = $field->getSearchKeywords($fieldValue, $element);
            $rows[] = $this->keywordsRow($element, $keywords, fieldId: $field->id, layoutElementUid: $layoutElementUid);
        }

        $attempts = DB::transactionLevel() === 0 ? 3 : 1;
        $insertKeywords = function () use ($rows, $attempts): void {
            foreach (array_chunk(array_values(array_filter($rows)), 100) as $chunk) {
                retry($attempts, function () use ($chunk): void {
                    DB::table(Table::SEARCHINDEX)->insert($chunk);
                }, 1_000, fn (Throwable $e): bool => $e instanceof QueryException && stripos($e->getPrevious()?->getMessage() ?? '', 'deadlock') !== false);
            }
        };

        try {
            $insertKeywords();
        } catch (UniqueConstraintViolationException $e) {
            // Postgres reads committed rows, so the check can't have missed any, and the failed insert aborted
            // any active transaction
            if ($deletedStaleKeywords || DB::isPgsql()) {
                throw $e;
            }

            // Within a MySQL transaction, the existence check reads the transaction’s snapshot, so it can miss
            // keywords another process indexed since. The delete sees them, so replace them now.
            $staleKeywords->delete();
            $insertKeywords();
        }
    }

    /** @return string[] */
    private function searchableAttributes(ElementInterface $element): array
    {
        $searchableAttributes = array_flip($element::searchableAttributes());
        $searchableAttributes['slug'] = true;

        if ($element::hasTitles()) {
            $searchableAttributes['title'] = true;
        }

        return array_keys($searchableAttributes);
    }

    /** @param  string[]  $fieldHandles */
    public function queueIndexElement(ElementInterface $element, array $fieldHandles): void
    {
        try {
            $this->createOrUpdateIndexJob($element, $fieldHandles);
        } catch (QueryException) {
            return;
        }

        dispatch(new UpdateSearchIndex(
            elementType: $element::class,
            elementId: $element->id,
            siteId: $element->siteId,
            queued: true,
        ))->onQueue(Cms::config()->queue->lowPriorityName)->afterCommit();
    }

    /**
     * @throws QueryException
     */
    /** @param list<string> $fieldHandles */
    private function createOrUpdateIndexJob(ElementInterface $element, array $fieldHandles): void
    {
        $jobId = $this->pendingIndexJobId($element->id, $element->siteId);

        if ($jobId) {
            if ($fieldHandles === []) {
                return;
            }

            $mutex = Cache::lock("searchqueue:$jobId", 30);

            if ($mutex->get()) {
                try {
                    if ($this->isIndexJobPending($jobId)) {
                        foreach ($fieldHandles as $fieldHandle) {
                            DB::table(Table::SEARCHINDEXQUEUE_FIELDS)
                                ->upsert([
                                    'jobId' => $jobId,
                                    'fieldHandle' => $fieldHandle,
                                ], ['jobId', 'fieldHandle']);
                        }

                        return;
                    }
                } finally {
                    $mutex->release();
                }
            }
        }

        DB::transaction(function () use ($element, $fieldHandles): void {
            $jobId = DB::table(Table::SEARCHINDEXQUEUE)
                ->insertGetId([
                    'elementId' => $element->id,
                    'siteId' => $element->siteId,
                ]);

            $fieldData = array_map(fn (string $fieldHandle): array => [
                'jobId' => $jobId,
                'fieldHandle' => $fieldHandle,
            ], $fieldHandles);

            DB::table(Table::SEARCHINDEXQUEUE_FIELDS)
                ->insert($fieldData);
        });
    }

    /** @param  class-string<ElementInterface>|null  $elementType */
    public function indexElementIfQueued(int $elementId, int $siteId, ?string $elementType = null): void
    {
        $jobId = $this->pendingIndexJobId($elementId, $siteId);

        if (! $jobId) {
            return;
        }

        $mutex = Cache::lock("searchqueue:$jobId", 5);

        if (! $mutex->get()) {
            throw new RuntimeException("Unable to acquire a mutex lock for search queue job $jobId");
        }

        try {
            if (! $this->indexJobClaim()->claim(DB::table(Table::SEARCHINDEXQUEUE)->where('id', $jobId))) {
                return;
            }
        } finally {
            $mutex->release();
        }

        try {
            $fieldHandles = DB::table(Table::SEARCHINDEXQUEUE_FIELDS)
                ->where('jobId', $jobId)
                ->pluck('fieldHandle')
                ->all();

            $elementType ??= DB::table(Table::ELEMENTS)
                ->where('id', $elementId)
                ->value('type');

            if ($elementType && is_a($elementType, ElementInterface::class, true)) {
                $query = $elementType::find()
                    ->drafts(null)
                    ->provisionalDrafts(null)
                    ->id($elementId)
                    ->siteId($siteId)
                    ->status(null);

                $element = $query->one() ?? $query->archived()->one();
                if ($element) {
                    $this->indexElementAttributes($element, $fieldHandles);
                }
            }

            DB::table(Table::SEARCHINDEXQUEUE)->delete($jobId);
        } catch (Throwable $e) {
            DB::table(Table::SEARCHINDEXQUEUE)
                ->where('id', $jobId)
                ->update(['reserved' => false]);

            throw $e;
        }
    }

    private function pendingIndexJobId(int $elementId, int $siteId): ?int
    {
        return $this->indexJobClaim()->whereClaimable(DB::table(Table::SEARCHINDEXQUEUE))
            ->where([
                'elementId' => $elementId,
                'siteId' => $siteId,
            ])
            ->value('id');
    }

    private function isIndexJobPending(int $jobId): bool
    {
        return $this->indexJobClaim()->whereClaimable(DB::table(Table::SEARCHINDEXQUEUE))
            ->where('id', $jobId)
            ->exists();
    }

    /**
     * Index jobs reserved for more than 5 minutes count as abandoned, so another job can index the element.
     */
    private function indexJobClaim(): Claim
    {
        return new Claim('reserved', true, false, ttl: 300, timestampColumn: 'dateReserved');
    }

    public function shouldCallSearchElements(ElementQueryInterface $elementQuery): bool
    {
        return false;
    }

    /** @return array<string,int> The element scores (descending) indexed by element ID and site ID (e.g. `'100-1'`). */
    public function searchElements(ElementQueryInterface $elementQuery): array
    {
        $searchQuery = $this->normalizeSearchQuery($elementQuery->search);

        $elementQuery = (clone $elementQuery)
            ->select('elements.id')
            ->search(null)
            ->offset(null)
            ->limit(null);

        event(new SearchStarting($elementQuery, $searchQuery));

        $query = $this->createDbQuery($searchQuery, $elementQuery);

        if ($query === false) {
            return [];
        }

        if ($elementQuery instanceof ElementQuery) {
            $elementQuery->reorder();
            $elementQuery->select('elements.id as id');
            $elementQuery->offset(null);
            $elementQuery->limit(null);
            $ids = $elementQuery->pluck('id')->all();
        } else {
            $ids = $elementQuery;
        }

        $results = $query
            ->whereIn('elementId', $ids)
            ->get()
            ->map(fn ($row): array => (array) $row)
            ->all();

        event($event = new SearchResultsResolving($elementQuery, $searchQuery, $results));

        $results = $event->results;
        $scores = $this->scoreResults($results, $searchQuery);

        event($event = new SearchScoresResolving($elementQuery, $searchQuery, $results, $scores));

        $scores = $event->scores;

        ksort($scores, SORT_NATURAL);
        arsort($scores);

        event(new SearchPerformed($elementQuery, $searchQuery, $results, $scores));

        return $scores;
    }

    /** @param string|array{query: string, subLeft?: bool, subRight?: bool, exclude?: bool, exact?: bool}|SearchQuery $searchQuery */
    public function createDbQuery(string|array|SearchQuery $searchQuery, ElementQueryInterface $elementQuery): Builder|false
    {
        $searchQuery = $this->normalizeSearchQuery($searchQuery);

        [$terms, $groups] = $this->splitQueryTokens($searchQuery);

        if ($elementQuery->customFields !== null) {
            $customFields = new MemoizableArray($elementQuery->customFields);
        } else {
            $customFields = null;
        }

        $where = $this->getWhereClause($terms, $groups, $elementQuery->siteId, $customFields);

        if ($where === false) {
            return false;
        }

        $query = DB::table(Table::SEARCHINDEX)->whereRaw($where['sql'], $where['bindings']);

        if ($elementQuery->siteId !== null) {
            $query->whereIn('siteId', Arr::wrap($elementQuery->siteId));
        }

        return $query;
    }

    /**
     * @param  list<array{elementId: int|string, siteId: int|string, keywords: string, attribute: string}>  $results
     * @param  SearchQuery  $searchQuery  The operation-local query whose terms should score the results
     * @return array<string, int>
     */
    private function scoreResults(array $results, SearchQuery $searchQuery): array
    {
        [$terms, $groups] = $this->splitQueryTokens($searchQuery);
        $scores = [];

        foreach ($results as $row) {
            $key = sprintf('%s-%s', $row['elementId'], $row['siteId']);

            $scores[$key] ??= 0;

            $scores[$key] += $this->scoreRow($row, $terms, $groups);
        }

        return $scores;
    }

    /** @return array{list<SearchQueryTerm>, list<list<SearchQueryTerm>>} */
    private function splitQueryTokens(SearchQuery $searchQuery): array
    {
        $terms = [];
        $groups = [];

        foreach ($searchQuery->getTokens() as $token) {
            if ($token instanceof SearchQueryTermGroup) {
                $groups[] = $token->terms;
            } else {
                $terms[] = $token;
            }
        }

        return [$terms, $groups];
    }

    /** @param string|array{query: string, subLeft?: bool, subRight?: bool, exclude?: bool, exact?: bool}|SearchQuery $searchQuery */
    public function normalizeSearchQuery(string|array|SearchQuery $searchQuery): SearchQuery
    {
        if ($searchQuery instanceof SearchQuery) {
            return $searchQuery;
        }

        if (is_string($searchQuery)) {
            return new SearchQuery($searchQuery, Cms::config()->defaultSearchTermOptions);
        }

        $options = array_merge($searchQuery);
        $searchQuery = Arr::pull($options, 'query');
        $options = array_merge(Cms::config()->defaultSearchTermOptions, $options);

        return new SearchQuery($searchQuery, $options);
    }

    public function deleteOrphanedIndexes(): void
    {
        DB::table(Table::SEARCHINDEX, 's')
            ->whereNotExists(
                DB::table(Table::ELEMENTS_SITES, 'es')
                    ->whereColumn('elementId', 's.elementId')
                    ->whereColumn('siteId', 's.siteId'),
            )
            ->delete();
    }

    public function deleteOrphanedIndexJobs(): void
    {
        DB::table(Table::SEARCHINDEXQUEUE, 'q')
            ->whereNotExists(
                DB::table(Table::ELEMENTS_SITES, 'elements')
                    ->whereColumn('elementId', 'q.elementId')
                    ->whereColumn('siteId', 'q.siteId'),
            )
            ->delete();
    }

    /**
     * The search index row for an attribute's or field's keywords, or `null` if a listener vetoed indexing them.
     *
     * @return array<string, int|string>|null
     */
    private function keywordsRow(
        ElementInterface $element,
        string $keywords,
        ?string $attribute = null,
        ?int $fieldId = null,
        ?string $layoutElementUid = null,
    ): ?array {
        if ($attribute !== null) {
            $attribute = strtolower($attribute);
        }

        $site = $element->getSite();
        $keywords = SearchHelper::normalizeKeywords($keywords, [], true, $site->getLanguage());

        $event = new KeywordsIndexing($element, $attribute, $fieldId, $keywords, $layoutElementUid);
        event($event);

        if (! $event->isValid) {
            return null;
        }

        $keywords = $event->keywords;

        $columns = [
            'elementId' => $element->id,
            'attribute' => $attribute ?? 'field',
            'fieldId' => $fieldId ? (string) $fieldId : '0',
            'layoutElementUid' => $layoutElementUid ?? '0',
            'siteId' => $site->id,
        ];

        if ($keywords !== '') {
            $keywords = ' '.$keywords.' ';
        }

        $isPgsql = DB::connection()->isPgsql();
        if ($isPgsql) {
            $maxSize = $this->maxPostgresKeywordLength;
        } else {
            $maxSize = 65535;
        }

        $keywords = $this->truncateSearchIndexKeywords($keywords, $maxSize);

        $columns['keywords'] = $keywords;

        if ($isPgsql) {
            $columns['keywords_vector'] = $keywords;
        }

        return $columns;
    }

    /**
     * @param  array{elementId: int|string, siteId: int|string, keywords: string, attribute: string}  $row
     * @param  list<SearchQueryTerm>  $terms
     * @param  list<list<SearchQueryTerm>>  $groups
     */
    private function scoreRow(array $row, array $terms, array $groups): int
    {
        $score = 0;

        foreach ($terms as $term) {
            $score += $this->scoreTerm($term, $row, 1);
        }

        foreach ($groups as $group) {
            $weight = 1 / count($group);

            foreach ($group as $term) {
                $score += $this->scoreTerm($term, $row, $weight);
            }
        }

        return (int) round($score);
    }

    /** @param array{elementId: int|string, siteId: int|string, keywords: string, attribute: string} $row */
    private function scoreTerm(SearchQueryTerm $term, array $row, float|int $weight = 1): float
    {
        if ($term->exact || ! ($keywords = $this->normalizeTerm($term->term, $row['siteId']))) {
            return 0;
        }

        if (! $term->subLeft) {
            $keywords = ' '.$keywords;
        }

        if (! $term->subRight) {
            $keywords .= ' ';
        }

        $haystack = $row['keywords'];
        $wordCount = count(array_filter(explode(' ', (string) $haystack)));

        // `array_filter()` drops `0` words, so a row made only of them has no word count to divide by
        if (! $wordCount) {
            return 0;
        }

        $score = Str::substrCount($haystack, $keywords);

        if ($score) {
            if (trim($keywords) === trim((string) $haystack)) {
                $mod = 100;
            } elseif ($term->subLeft || $term->subRight) {
                $mod = 10;
            } else {
                $mod = 50;
            }

            if ($row['attribute'] === 'title') {
                $mod *= 100;
            }

            $score = ($score / $wordCount) * $mod * $weight;
        }

        return $score;
    }

    /**
     * @param  list<SearchQueryTerm>  $terms
     * @param  list<list<SearchQueryTerm>>  $groups
     * @param  int|int[]|null  $siteId
     * @param  MemoizableArray<FieldInterface>|null  $customFields
     * @return array{sql: string, bindings: list<int|float|string|bool|null>}|false
     */
    private function getWhereClause(array $terms, array $groups, array|int|null $siteId, ?MemoizableArray $customFields): array|false
    {
        $where = [];

        if ($terms !== []) {
            $condition = $this->processTokens($terms, true, $siteId, $customFields);

            if ($condition === false) {
                return false;
            }

            $where[] = $condition;
        }

        foreach ($groups as $group) {
            $condition = $this->processTokens($group, false, $siteId, $customFields);

            if ($condition === false) {
                return false;
            }

            $where[] = $condition;
        }

        $where = $this->combineSqlConditions($where, ' AND ');

        return $where ?? false;
    }

    /**
     * @param  list<SearchQueryTerm>  $tokens
     * @param  int|int[]|null  $siteId
     * @param  MemoizableArray<FieldInterface>|null  $customFields
     * @return array{sql: string, bindings: list<int|float|string|bool|null>}|false
     */
    private function processTokens(array $tokens, bool $inclusive, array|int|null $siteId, ?MemoizableArray $customFields): array|false
    {
        $glue = $inclusive ? ' AND ' : ' OR ';
        $where = [];
        $words = [];

        foreach ($tokens as $obj) {
            [$sql, $keywords] = $this->getSqlFromTerm($obj, $siteId, $customFields);

            if ($sql === false && $inclusive) {
                return false;
            }

            if ($sql) {
                $where[] = $sql;
            } elseif ($keywords !== null && $keywords !== '') {
                if ($inclusive && $this->isMysql) {
                    $keywords = '+'.$keywords;
                }

                $words[] = $keywords;
            }
        }

        if ($words !== []) {
            $where[] = $this->sqlFullText($words, true, $glue);
        }

        $where = $this->combineSqlConditions($where, $glue);

        if ($where === null) {
            return false;
        }

        if (! $inclusive) {
            $where['sql'] = "({$where['sql']})";
        }

        return $where;
    }

    /**
     * @param  int|int[]|null  $siteId
     * @param  MemoizableArray<FieldInterface>|null  $customFields
     * @return array{0: array{sql: string, bindings: list<int|float|string|bool|null>}|false|null, 1: string|null}
     */
    private function getSqlFromTerm(SearchQueryTerm $term, array|int|null $siteId, ?MemoizableArray $customFields): array
    {
        $sql = null;
        $keywords = null;

        if ($term->attribute !== null) {
            $fields = $this->getFieldsFromAttribute($term->attribute, $customFields);

            if ($fields !== []) {
                $subSelect = $this->sqlFieldInstances($fields);
            } else {
                $subSelect = $this->sqlWhere('attribute', '=', strtolower($term->attribute));
            }
        } else {
            $subSelect = null;
        }

        if ($term->term !== null) {
            $keywords = $this->normalizeTerm($term->term, $siteId);

            if ($keywords !== '' || ($term->term === '' && $term->subLeft)) {
                $pgsqlPhrase = $this->isPgsql && $term->phrase;
                if ($pgsqlPhrase && $term->exact && ! $term->subLeft && ! $term->subRight) {
                    $sql = $this->sqlPhraseExactMatch($keywords);
                } elseif (! $pgsqlPhrase && $this->doFullTextSearch($keywords, $term)) {
                    if ($term->subRight) {
                        if ($this->isMysql) {
                            $keywords .= '*';
                        } else {
                            $keywords .= ':*';
                        }
                    }

                    if ($this->isMysql && str_contains($keywords, ' ')) {
                        if (Str::take($keywords, 1) === '*') {
                            $keywords = Str::insert($keywords, '"', 1);
                        } else {
                            $keywords = '"'.$keywords;
                        }

                        if (Str::take($keywords, -1) === '*') {
                            $keywords = Str::insert($keywords, '"', Str::length($keywords) - 1);
                        } else {
                            $keywords .= '"';
                        }
                    }

                    if ($term->exclude) {
                        $keywords = '-'.$keywords;
                    }

                    if ($subSelect !== null) {
                        $sql = $this->sqlFullText($keywords);
                    }
                } else {
                    if ($term->exact) {
                        $operator = $term->exclude ? 'NOT LIKE' : 'LIKE';
                        $keywords = ($term->subLeft ? '%' : ' ').$keywords.($term->subRight ? '%' : ' ');
                    } else {
                        $operator = $term->exclude ? 'NOT LIKE' : 'LIKE';
                        $keywords = ($term->subLeft ? '%' : '% ').$keywords.($term->subRight ? '%' : ' %');
                    }

                    $sql = $this->sqlWhere('keywords', $operator, $keywords);
                }
            }
        } elseif ($term->subLeft) {
            $sql = $this->sqlWhere('keywords', '!=', '');
        }

        if ($subSelect !== null && $sql !== null) {
            $subSelectCondition = $this->combineSqlConditions([$subSelect, $sql], ' AND ');

            if ($subSelectCondition === null) {
                return [false, null];
            }

            $sql = $this->sqlSubSelect($subSelectCondition, $siteId);

            $keywords = null;
        }

        return [$sql, $keywords];
    }

    /** @param  int|int[]|null  $siteId */
    private function normalizeTerm(string $term, array|int|null $siteId = null): string
    {
        static $terms = [];

        $language = $siteId && ! is_array($siteId)
            ? Sites::getSiteById($siteId)?->getLanguage()
            : null;
        $language ??= app()->getLocale();

        return $terms[$language][$term] ??= SearchHelper::normalizeKeywords($term, [], true, $language);
    }

    /**
     * Returns the field instances a search term attribute refers to.
     *
     * @param  MemoizableArray<FieldInterface>|null  $customFields
     * @return list<FieldInterface>
     */
    private function getFieldsFromAttribute(string $attribute, ?MemoizableArray $customFields): array
    {
        if ($customFields !== null) {
            return array_values($customFields->where('handle', $attribute)->all());
        }

        // A field can be added to a layout more than once, with a different handle each time,
        // so look for every instance with this handle.
        return app(Fields::class)->getAllLayouts()
            ->flatMap(fn (FieldLayout $layout): array => $layout->getCustomFields())
            ->filter(fn (FieldInterface $field): bool => $field->handle === $attribute)
            ->values()
            ->all();
    }

    /**
     * Returns a condition matching keywords indexed for the given field instances.
     *
     * Rows indexed before keywords were split by layout element are matched by field ID instead.
     *
     * @param  list<FieldInterface>  $fields
     * @return array{sql: string, bindings: list<int|float|string|bool|null>}
     */
    private function sqlFieldInstances(array $fields): array
    {
        $layoutElementUids = array_values(array_unique(array_filter(
            array_map(fn (FieldInterface $field): ?string => $field->layoutElement?->uid, $fields),
        )));
        $fieldIds = array_values(array_unique(array_map(fn (FieldInterface $field): int|string|null => $field->id, $fields)));

        $conditions = array_map(fn (string $uid): array => $this->sqlWhere('layoutElementUid', '=', $uid), $layoutElementUids);

        $legacyFieldIds = $this->combineSqlConditions(
            array_map(fn (int $fieldId): array => $this->sqlWhere('fieldId', '=', $fieldId), $fieldIds),
            ' OR ',
        );

        if ($legacyFieldIds !== null) {
            $conditions[] = [
                'sql' => sprintf('(%s AND (%s))', $this->sqlWhere('layoutElementUid', '=', '0')['sql'], $legacyFieldIds['sql']),
                'bindings' => ['0', ...$legacyFieldIds['bindings']],
            ];
        }

        $condition = $this->combineSqlConditions($conditions, ' OR ');

        return [
            'sql' => "({$condition['sql']})",
            'bindings' => $condition['bindings'],
        ];
    }

    /** @return array{sql: string, bindings: list<int|float|string|bool|null>} */
    private function sqlWhere(string $key, string $oper, string|int $val): array
    {
        $key = DB::connection()->getQueryGrammar()->wrap($key);

        return [
            'sql' => sprintf('(%s %s ?)', $key, $oper),
            'bindings' => [$val],
        ];
    }

    /** @return array{sql: string, bindings: list<int|float|string|bool|null>} */
    private function sqlFullText(mixed $val, bool $bool = true, string $glue = ' AND '): array
    {
        $grammar = DB::connection()->getQueryGrammar();

        if ($this->isMysql) {
            return [
                'sql' => sprintf('MATCH(%s) AGAINST(?%s)', $grammar->wrap('keywords'), ($bool ? ' IN BOOLEAN MODE' : '')),
                'bindings' => [is_array($val) ? implode(' ', $val) : $val],
            ];
        }

        if ($glue === ' AND ') {
            $glue = ' & ';
        } else {
            $glue = ' | ';
        }

        if (is_array($val)) {
            foreach ($val as $key => $value) {
                if (str_contains((string) $value, ' ')) {
                    $temp = explode(' ', (string) $value);
                    $temp = implode(' & ', $temp);
                    $val[$key] = $temp;
                }
            }
        } else {
            if (str_contains((string) $val, ' ')) {
                $val = str_replace(' ', ' & ', $val);
            }
        }

        return [
            'sql' => sprintf('%s @@ ?::tsquery', $grammar->wrap('keywords_vector')),
            'bindings' => [is_array($val) ? implode($glue, $val) : $val],
        ];
    }

    /**
     * @param  array{sql: string, bindings: list<int|float|string|bool|null>}  $where
     * @param  int|int[]|null  $siteId
     * @return array{sql: string, bindings: list<int|float|string|bool|null>}|false
     */
    private function sqlSubSelect(array $where, array|int|null $siteId): array|false
    {
        $elementIds = DB::table(Table::SEARCHINDEX)
            ->whereRaw($where['sql'], $where['bindings'])
            ->when(
                $siteId !== null,
                fn (Builder $query) => $query->whereIn('siteId', Arr::wrap($siteId)),
            )
            ->pluck('elementId');

        if ($elementIds->isNotEmpty()) {
            $ids = $elementIds
                ->map(fn (int|string $id): int => (int) $id)
                ->all();
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));

            return [
                'sql' => sprintf('%s IN (%s)', DB::connection()->getQueryGrammar()->wrap('elementId'), $placeholders),
                'bindings' => $ids,
            ];
        }

        return false;
    }

    private function doFullTextSearch(string $keywords, SearchQueryTerm $term): bool
    {
        return
            ($this->isMysql || $this->isPgsql) &&
            $this->useFullText &&
            $keywords !== '' &&
            ! $term->subLeft &&
            ! $term->exact &&
            ! $term->exclude &&
            $this->isSupportedFullTextWord($keywords) &&
            ! str_contains($keywords, ' ');
    }

    /** @return array{sql: string, bindings: list<int|float|string|bool|null>} */
    private function sqlPhraseExactMatch(string $val): array
    {
        $ftVal = implode(' & ', explode(' ', $val));
        $grammar = DB::connection()->getQueryGrammar();

        return [
            'sql' => sprintf('%s @@ ?::tsquery AND %s LIKE ?', $grammar->wrap('keywords_vector'), $grammar->wrap('keywords')),
            'bindings' => [$ftVal, " $val "],
        ];
    }

    /**
     * @param  array<int, array{sql: string, bindings: list<int|float|string|bool|null>}>  $conditions
     * @return array{sql: string, bindings: list<int|float|string|bool|null>}|null
     */
    private function combineSqlConditions(array $conditions, string $glue): ?array
    {
        if ($conditions === []) {
            return null;
        }

        return [
            'sql' => implode($glue, array_column($conditions, 'sql')),
            'bindings' => array_merge(...array_column($conditions, 'bindings')),
        ];
    }

    private function truncateSearchIndexKeywords(string $keywords, int $maxSize): string
    {
        $cleanKeywordsLength = strlen($keywords);

        /** @noinspection CallableParameterUseCaseInTypeContextInspection */
        $maxSize = (int) ceil($maxSize * 0.95);

        if ($cleanKeywordsLength > $maxSize) {
            $keywords = mb_strcut($keywords, 0, $maxSize);

            if (! str_ends_with($keywords, ' ')) {
                $position = strrpos($keywords, ' ');

                if ($position) {
                    $keywords = substr($keywords, 0, $position + 1);
                }
            }
        }

        return $keywords;
    }

    private function isSupportedFullTextWord(string $keyword): bool
    {
        if (! $this->isMysql) {
            return true;
        }

        if ($this->minFullTextWordLength && strlen($keyword) < $this->minFullTextWordLength) {
            return false;
        }

        if (! isset($this->mysqlStopWords)) {
            $this->mysqlStopWords = [];
            $stopWords = [
                'able', 'about', 'above', 'according', 'accordingly', 'across', 'actually', 'after', 'afterwards', 'again', 'against', 'all', 'allow',
                'allows', 'almost', 'alone', 'along', 'already', 'also', 'although', 'always', 'am', 'among', 'amongst', 'an', 'and', 'another',
                'any', 'anybody', 'anyhow', 'anyone', 'anything', 'anyway', 'anyways', 'anywhere', 'apart', 'appear', 'appreciate', 'appropriate',
                'are', 'around', 'as', 'aside', 'ask', 'asking', 'associated', 'at', 'available', 'away', 'awfully', 'be', 'became', 'because',
                'become', 'becomes', 'becoming', 'been', 'before', 'beforehand', 'behind', 'being', 'believe', 'below', 'beside', 'besides', 'best',
                'better', 'between', 'beyond', 'both', 'brief', 'but', 'by', 'came', 'can', 'cannot', 'cant', 'cause', 'causes', 'certain',
                'certainly', 'changes', 'clearly', 'co', 'com', 'come', 'comes', 'concerning', 'consequently', 'consider', 'considering', 'contain',
                'containing', 'contains', 'corresponding', 'could', 'course', 'currently', 'definitely', 'described', 'despite', 'did', 'different',
                'do', 'does', 'doing', 'done', 'down', 'downwards', 'during', 'each', 'edu', 'eg', 'eight', 'either', 'else', 'elsewhere', 'enough',
                'entirely', 'especially', 'et', 'etc', 'even', 'ever', 'every', 'everybody', 'everyone', 'everything', 'everywhere', 'ex', 'exactly',
                'example', 'except', 'far', 'few', 'fifth', 'first', 'five', 'followed', 'following', 'follows', 'for', 'former', 'formerly', 'forth',
                'four', 'from', 'further', 'furthermore', 'get', 'gets', 'getting', 'given', 'gives', 'go', 'goes', 'going', 'gone', 'got', 'gotten',
                'greetings', 'had', 'happens', 'hardly', 'has', 'have', 'having', 'he', 'hello', 'help', 'hence', 'her', 'here', 'hereafter',
                'hereby', 'herein', 'hereupon', 'hers', 'herself', 'hi', 'him', 'himself', 'his', 'hither', 'hopefully', 'how', 'howbeit', 'however',
                'ie', 'if', 'ignored', 'immediate', 'in', 'inasmuch', 'inc', 'indeed', 'indicate', 'indicated', 'indicates', 'inner', 'insofar',
                'instead', 'into', 'inward', 'is', 'it', 'its', 'itself', 'just', 'keep', 'keeps', 'kept', 'know', 'known', 'knows', 'last', 'lately',
                'later', 'latter', 'latterly', 'least', 'less', 'lest', 'let', 'like', 'liked', 'likely', 'little', 'look', 'looking', 'looks', 'ltd',
                'mainly', 'many', 'may', 'maybe', 'me', 'mean', 'meanwhile', 'merely', 'might', 'more', 'moreover', 'most', 'mostly', 'much', 'must',
                'my', 'myself', 'name', 'namely', 'nd', 'near', 'nearly', 'necessary', 'need', 'needs', 'neither', 'never', 'nevertheless', 'new',
                'next', 'nine', 'no', 'nobody', 'non', 'none', 'noone', 'nor', 'normally', 'not', 'nothing', 'novel', 'now', 'nowhere', 'obviously',
                'of', 'off', 'often', 'oh', 'ok', 'okay', 'old', 'on', 'once', 'one', 'ones', 'only', 'onto', 'or', 'other', 'others', 'otherwise',
                'ought', 'our', 'ours', 'ourselves', 'out', 'outside', 'over', 'overall', 'own', 'particular', 'particularly', 'per', 'perhaps',
                'placed', 'please', 'plus', 'possible', 'presumably', 'probably', 'provides', 'que', 'quite', 'qv', 'rather', 'rd', 're', 'really',
                'reasonably', 'regarding', 'regardless', 'regards', 'relatively', 'respectively', 'right', 'said', 'same', 'saw', 'say', 'saying',
                'says', 'second', 'secondly', 'see', 'seeing', 'seem', 'seemed', 'seeming', 'seems', 'seen', 'self', 'selves', 'sensible', 'sent',
                'serious', 'seriously', 'seven', 'several', 'shall', 'she', 'should', 'since', 'six', 'so', 'some', 'somebody', 'somehow', 'someone',
                'something', 'sometime', 'sometimes', 'somewhat', 'somewhere', 'soon', 'sorry', 'specified', 'specify', 'specifying', 'still', 'sub',
                'such', 'sup', 'sure', 'take', 'taken', 'tell', 'tends', 'th', 'than', 'thank', 'thanks', 'thanx', 'that', 'thats', 'the', 'their',
                'theirs', 'them', 'themselves', 'then', 'thence', 'there', 'thereafter', 'thereby', 'therefore', 'therein', 'theres', 'thereupon',
                'these', 'they', 'think', 'third', 'this', 'thorough', 'thoroughly', 'those', 'though', 'three', 'through', 'throughout', 'thru',
                'thus', 'to', 'together', 'too', 'took', 'toward', 'towards', 'tried', 'tries', 'truly', 'try', 'trying', 'twice', 'two', 'un',
                'under', 'unfortunately', 'unless', 'unlikely', 'until', 'unto', 'up', 'upon', 'us', 'use', 'used', 'useful', 'uses', 'using',
                'usually', 'value', 'various', 'very', 'via', 'viz', 'vs', 'want', 'wants', 'was', 'way', 'we', 'welcome', 'well', 'went', 'were',
                'what', 'whatever', 'when', 'whence', 'whenever', 'where', 'whereafter', 'whereas', 'whereby', 'wherein', 'whereupon', 'wherever',
                'whether', 'which', 'while', 'whither', 'who', 'whoever', 'whole', 'whom', 'whose', 'why', 'will', 'willing', 'wish', 'with',
                'within', 'without', 'wonder', 'would', 'yes', 'yet', 'you', 'your', 'yours', 'yourself', 'yourselves', 'zero',
            ];
            foreach ($stopWords as $word) {
                if (! $this->minFullTextWordLength || strlen($word) >= $this->minFullTextWordLength) {
                    $this->mysqlStopWords[$word] = true;
                }
            }
        }

        return ! isset($this->mysqlStopWords[$keyword]);
    }
}
