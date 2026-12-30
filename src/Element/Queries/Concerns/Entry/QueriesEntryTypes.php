<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns\Entry;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Query;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @internal
 */
trait QueriesEntryTypes
{
    /**
     * @var mixed The entry type ID(s) that the resulting entries must have.
     *            ---
     *            ```php{4}
     *            // fetch Article entries in the News section
     *            $entries = \CraftCms\Cms\Entry\Elements\Entry::find()
     *            ->section('news')
     *            ->type('article')
     *            ->all();
     *            ```
     *            ```twig{4}
     *            {# fetch entries in the News section #}
     *            {% set entries = entries()
     *            .section('news')
     *            .type('article')
     *            .all() %}
     *            ```
     *
     * @used-by EntryQuery::type()
     * @used-by typeId()
     */
    public mixed $typeId = null;

    protected function initQueriesEntryTypes(): void
    {
        $this->beforeQuery(static function (EntryQuery $entryQuery): void {
            $entryQuery->normalizeTypeId($entryQuery);

            if ($entryQuery->typeId === []) {
                throw new QueryAbortedException;
            }

            static::applyTypeId($entryQuery, $entryQuery->typeId);
        });
    }

    public static function applyTypeId(Builder $query, mixed $value): void
    {
        if ($value === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        if (! $value) {
            return;
        }

        $query->whereIn('entries.typeId', $value);
    }

    /**
     * Narrows the query results based on the entries’ entry types.
     *
     * Possible values include:
     *
     * | Value | Fetches entries…
     * | - | -
     * | `'foo'` | of a type with a handle of `foo`.
     * | `'not foo'` | not of a type with a handle of `foo`.
     * | `['foo', 'bar']` | of a type with a handle of `foo` or `bar`.
     * | `['not', 'foo', 'bar']` | not of a type with a handle of `foo` or `bar`.
     * | an [[EntryType|EntryType]] object | of a type represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch entries in the Foo section with a Bar entry type #}
     * {% set {elements-var} = {twig-method}
     *   .section('foo')
     *   .type('bar')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch entries in the Foo section with a Bar entry type
     * ${elements-var} = {php-method}
     *     ->section('foo')
     *     ->type('bar')
     *     ->all();
     * ```
     *
     *
     * @uses $typeId
     */
    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the entries’ entry type handles.')]
    public function type(mixed $value): static
    {
        if (Query::normalizeParam($value, function ($item): ?int {
            if (is_string($item)) {
                $item = EntryTypes::getEntryTypeByHandle($item);
            }

            return $item instanceof EntryType ? $item->id : null;
        })) {
            $this->typeId = $value;
        } else {
            $this->typeId = DB::table(Table::ENTRYTYPES)
                ->whereParam('handle', $value)
                ->pluck('id')
                ->all();
        }

        return $this;
    }

    /**
     * Narrows the query results based on the entries’ entry types, per the types’ IDs.
     *
     * Possible values include:
     *
     * | Value | Fetches entries…
     * | - | -
     * | `1` | of a type with an ID of 1.
     * | `'not 1'` | not of a type with an ID of 1.
     * | `[1, 2]` | of a type with an ID of 1 or 2.
     * | `['not', 1, 2]` | not of a type with an ID of 1 or 2.
     *
     * ---
     *
     * ```twig
     * {# Fetch entries of the entry type with an ID of 1 #}
     * {% set {elements-var} = {twig-method}
     *   .typeId(1)
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch entries of the entry type with an ID of 1
     * ${elements-var} = {php-method}
     *     ->typeId(1)
     *     ->all();
     * ```
     *
     *
     * @uses $typeId
     */
    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results based on the entries’ entry types, per the types’ IDs.')]
    public function typeId(mixed $value): static
    {
        $this->typeId = $value;

        return $this;
    }

    /** @param EntryQuery<Entry> $entryQuery */
    private function normalizeTypeId(EntryQuery $entryQuery): void
    {
        $entryQuery->typeId = match (true) {
            empty($entryQuery->typeId) => is_array($entryQuery->typeId) ? [] : null,
            is_numeric($entryQuery->typeId) => [$entryQuery->typeId],
            ! is_array($entryQuery->typeId) || ! Arr::isNumeric($entryQuery->typeId) => DB::table(Table::ENTRYTYPES)
                ->whereNumericParam('id', $entryQuery->typeId)
                ->pluck('id')
                ->all(),
            default => $entryQuery->typeId,
        };
    }
}
