<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Queries\Concerns;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\ElementCapability;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Queries\Exceptions\QueryAbortedException;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Operator\Arithmetic\Add;
use Tpetry\QueryExpressions\Value\Number;

/**
 * @internal
 */
trait QueriesStructures
{
    /**
     * The params that need the query to join structure data, apart from `leaves`.
     */
    private const array STRUCTURE_PARAMS = [
        'hasDescendants',
        'ancestorOf',
        'descendantOf',
        'siblingOf',
        'prevSiblingOf',
        'nextSiblingOf',
        'positionedBefore',
        'positionedAfter',
        'level',
    ];

    /**
     * @var bool Whether the elements must be “leaves” in the structure.
     *
     * @used-by leaves()
     */
    public bool $leaves = false;

    /**
     * @var bool Whether element structure data should automatically be left-joined into the query.
     *
     * @used-by withStructure()
     */
    public bool $withStructure {
        get {
            $this->withStructure ??= $this->structureId && ! $this->trashed;

            return $this->withStructure;
        }
    }

    /**
     * @var mixed The structure ID that should be used to join in the structureelements table.
     *
     * @used-by structureId()
     */
    public mixed $structureId = null;

    /**
     * @var mixed The element’s level within the structure
     *
     * @used-by level()
     */
    public mixed $level = null;

    /**
     * @var bool|null Whether the resulting elements must have descendants.
     *
     * @used-by hasDescendants()
     */
    public ?bool $hasDescendants = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that results must be an ancestor of.
     *
     * @used-by ancestorOf()
     */
    public ElementInterface|int|false|null $ancestorOf = null;

    /**
     * @var int|null The maximum number of levels that results may be separated from [[ancestorOf]].
     *
     * @used-by ancestorDist()
     */
    public ?int $ancestorDist = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that results must be a descendant of.
     *
     * @used-by descendantOf()
     */
    public ElementInterface|int|false|null $descendantOf = null;

    /**
     * @var int|null The maximum number of levels that results may be separated from [[descendantOf]].
     *
     * @used-by descendantDist()
     */
    public ?int $descendantDist = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that the results must be a sibling of.
     *
     * @used-by siblingOf()
     */
    public ElementInterface|int|false|null $siblingOf = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that the result must be the previous sibling of.
     *
     * @used-by prevSiblingOf()
     */
    public ElementInterface|int|false|null $prevSiblingOf = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that the result must be the next sibling of.
     *
     * @used-by nextSiblingOf()
     */
    public ElementInterface|int|false|null $nextSiblingOf = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that the results must be positioned before.
     *
     * @used-by positionedBefore()
     */
    public ElementInterface|int|false|null $positionedBefore = null;

    /**
     * @var int|ElementInterface|false|null The element (or its ID) that the results must be positioned after.
     *
     * @used-by positionedAfter()
     */
    public ElementInterface|int|false|null $positionedAfter = null;

    protected function initQueriesStructures(): void
    {
        $this->afterQuery(static function (mixed $result, ElementQuery $elementQuery) {
            if (! $result instanceof Collection) {
                return $result;
            }

            if ($elementQuery->structureId) {
                return $result->map(function ($element) use ($elementQuery) {
                    if (is_array($element)) {
                        $element['structureId'] = $elementQuery->structureId;

                        return $element;
                    }

                    $element->structureId = $elementQuery->structureId;

                    return $element;
                });
            }

            return $result;
        });
    }

    /**
     * Explicitly determines whether the query should join in the structure data.
     */
    #[ElementQueryParam(ElementQueryParamType::Boolean, 'Explicitly determines whether the query should join in the structure data.', requires: ElementCapability::Structures)]
    public function withStructure(bool $value = true): static
    {
        $this->withStructure = $value;

        return $this;
    }

    /**
     * Determines which structure data should be joined into the query.
     *
     * @internal
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Determines which structure data should be joined into the query.', requires: ElementCapability::Structures)]
    public function structureId(?int $value = null): static
    {
        $this->structureId = $value;

        return $this;
    }

    /**
     * Narrows the query results based on the {elements}’ level within the structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | with a level of 1.
     * | `'not 1'` | not with a level of 1.
     * | `'>= 3'` | with a level greater than or equal to 3.
     * | `[1, 2]` | with a level of 1 or 2.
     * | `[null, 1]` | without a level, or a level of 1.
     * | `['not', 1, 2]` | not with level of 1 or 2.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} positioned at level 3 or above #}
     * {% set {elements-var} = {twig-method}
     *   .level('>= 3')
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} positioned at level 3 or above
     * ${elements-var} = {php-method}
     *     ->level('>= 3')
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results based on the {elements}’ level within the structure.', requires: ElementCapability::Structures)]
    public function level($value = null): static
    {
        $this->level = $value;

        return $this;
    }

    /**
     * Narrows the query results based on whether the {elements} have any descendants in their structure.
     *
     * (This has the opposite effect of calling [[leaves()]].)
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} that have descendants #}
     * {% set {elements-var} = {twig-method}
     *   .hasDescendants()
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} that have descendants
     * ${elements-var} = {php-method}
     *     ->hasDescendants()
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Boolean, 'Narrows the query results based on whether the {elements} have any descendants in their structure.', requires: ElementCapability::Structures)]
    public function hasDescendants(bool $value = true): static
    {
        $this->hasDescendants = $value;

        return $this;
    }

    /**
     * Narrows the query results based on whether the {elements} are “leaves” ({elements} with no descendants).
     *
     * (This has the opposite effect of calling [[hasDescendants()]].)
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} that have no descendants #}
     * {% set {elements-var} = {twig-method}
     *   .leaves()
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} that have no descendants
     * ${elements-var} = {php-method}
     *     ->leaves()
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Boolean, 'Narrows the query results based on whether the {elements} are “leaves” in their structure ({elements} with no descendants).', requires: ElementCapability::Structures)]
    public function leaves(bool $value = true): static
    {
        $this->leaves = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are ancestors of another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | above the {element} with an ID of 1.
     * | a [[{element-class}]] object | above the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} above this one #}
     * {% set {elements-var} = {twig-method}
     *   .ancestorOf({myElement})
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} above this one
     * ${elements-var} = {php-method}
     *     ->ancestorOf(${myElement})
     *     ->all();
     * ```
     *
     * ---
     *
     * ::: tip
     * This can be combined with [[ancestorDist()]] if you want to limit how far away the ancestor {elements} can be.
     * :::
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are ancestors of another {element} in its structure, provided by its ID.', requires: ElementCapability::Structures)]
    public function ancestorOf(ElementInterface|int|null $value): static
    {
        $this->ancestorOf = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are up to a certain distance away from the {element} specified by [[ancestorOf()]].
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} above this one #}
     * {% set {elements-var} = {twig-method}
     *   .ancestorOf({myElement})
     *   .ancestorDist(3)
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} above this one
     * ${elements-var} = {php-method}
     *     ->ancestorOf(${myElement})
     *     ->ancestorDist(3)
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are up to a certain distance away from the {element} in its structure specified by `ancestorOf`.', requires: ElementCapability::Structures)]
    public function ancestorDist(?int $value = null): static
    {
        $this->ancestorDist = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are descendants of another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | below the {element} with an ID of 1.
     * | a [[{element-class}]] object | below the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} below this one #}
     * {% set {elements-var} = {twig-method}
     *   .descendantOf({myElement})
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} below this one
     * ${elements-var} = {php-method}
     *     ->descendantOf(${myElement})
     *     ->all();
     * ```
     *
     * ---
     *
     * ::: tip
     * This can be combined with [[descendantDist()]] if you want to limit how far away the descendant {elements} can be.
     * :::
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are descendants of another {element} in its structure provided by its ID.', requires: ElementCapability::Structures)]
    public function descendantOf(ElementInterface|int|null $value): static
    {
        $this->descendantOf = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are up to a certain distance away from the {element} specified by [[descendantOf()]].
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} below this one #}
     * {% set {elements-var} = {twig-method}
     *   .descendantOf({myElement})
     *   .descendantDist(3)
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} below this one
     * ${elements-var} = {php-method}
     *     ->descendantOf(${myElement})
     *     ->descendantDist(3)
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are up to a certain distance away from the {element} in its structure specified by `descendantOf`.', requires: ElementCapability::Structures)]
    public function descendantDist(?int $value = null): static
    {
        $this->descendantDist = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are siblings of another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | beside the {element} with an ID of 1.
     * | a [[{element-class}]] object | beside the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} beside this one #}
     * {% set {elements-var} = {twig-method}
     *   .siblingOf({myElement})
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} beside this one
     * ${elements-var} = {php-method}
     *     ->siblingOf(${myElement})
     *     ->all();
     * ```
     */
    public function siblingOf(ElementInterface|int|null $value): static
    {
        $this->siblingOf = $value;

        return $this;
    }

    /**
     * Narrows the query results to only the {element} that comes immediately before another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches the {element}…
     * | - | -
     * | `1` | before the {element} with an ID of 1.
     * | a [[{element-class}]] object | before the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch the previous {element} #}
     * {% set {element-var} = {twig-method}
     *   .prevSiblingOf({myElement})
     *   .one() %}
     * ```
     *
     * ```php
     * // Fetch the previous {element}
     * ${element-var} = {php-method}
     *     ->prevSiblingOf(${myElement})
     *     ->one();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only the {element} that comes immediately before another {element} in its structure, provided by its ID.', requires: ElementCapability::Structures)]
    public function prevSiblingOf(ElementInterface|int|null $value): static
    {
        $this->prevSiblingOf = $value;

        return $this;
    }

    /**
     * Narrows the query results to only the {element} that comes immediately after another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches the {element}…
     * | - | -
     * | `1` | after the {element} with an ID of 1.
     * | a [[{element-class}]] object | after the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch the next {element} #}
     * {% set {element-var} = {twig-method}
     *   .nextSiblingOf({myElement})
     *   .one() %}
     * ```
     *
     * ```php
     * // Fetch the next {element}
     * ${element-var} = {php-method}
     *     ->nextSiblingOf(${myElement})
     *     ->one();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only the {element} that comes immediately after another {element} in its structure, provided by its ID.', requires: ElementCapability::Structures)]
    public function nextSiblingOf(ElementInterface|int|null $value): static
    {
        $this->nextSiblingOf = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are positioned before another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | before the {element} with an ID of 1.
     * | a [[{element-class}]] object | before the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} before this one #}
     * {% set {elements-var} = {twig-method}
     *   .positionedBefore({myElement})
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} before this one
     * ${elements-var} = {php-method}
     *     ->positionedBefore(${myElement})
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are positioned before another {element} in its structure, provided by its ID.', requires: ElementCapability::Structures)]
    public function positionedBefore(ElementInterface|int|null $value): static
    {
        $this->positionedBefore = $value;

        return $this;
    }

    /**
     * Narrows the query results to only {elements} that are positioned after another {element} in its structure.
     *
     * Possible values include:
     *
     * | Value | Fetches {elements}…
     * | - | -
     * | `1` | after the {element} with an ID of 1.
     * | a [[{element-class}]] object | after the {element} represented by the object.
     *
     * ---
     *
     * ```twig
     * {# Fetch {elements} after this one #}
     * {% set {elements-var} = {twig-method}
     *   .positionedAfter({myElement})
     *   .all() %}
     * ```
     *
     * ```php
     * // Fetch {elements} after this one
     * ${elements-var} = {php-method}
     *     ->positionedAfter(${myElement})
     *     ->all();
     * ```
     */
    #[ElementQueryParam(ElementQueryParamType::Int, 'Narrows the query results to only {elements} that are positioned after another {element} in its structure, provided by its ID.', requires: ElementCapability::Structures)]
    public function positionedAfter(ElementInterface|int|null $value): static
    {
        $this->positionedAfter = $value;

        return $this;
    }

    /**
     * Returns whether any params that need the query to join structure data are set.
     */
    private function usesStructureParams(): bool
    {
        return $this->leaves || array_any(self::STRUCTURE_PARAMS, fn (string $param): bool => ! in_array($this->{$param}, [null, false], true));
    }

    private function shouldJoinStructureData(): bool
    {
        return ! $this->revisions && $this->withStructure;
    }

    /** @param ElementQuery<*> $elementQuery */
    private function applyStructureParams(ElementQuery $elementQuery): void
    {
        if (! $elementQuery->shouldJoinStructureData()) {
            // `leaves` only narrows the results when structure data is joined
            foreach (self::STRUCTURE_PARAMS as $param) {
                if (! in_array($elementQuery->{$param}, [null, false], true)) {
                    throw new QueryAbortedException("Unable to apply the '$param' param because 'structureId' isn't set");
                }
            }

            return;
        }

        self::prepForStructureParams($elementQuery);

        if (isset($elementQuery->hasDescendants)) {
            self::applyHasDescendantsInternal($elementQuery, $elementQuery->hasDescendants);
        }

        if ($elementQuery->ancestorOf !== null) {
            $ancestorOf = $elementQuery->normalizeStructureParamValue('ancestorOf');

            $elementQuery
                ->where('structureelements.lft', '<', $ancestorOf->lft)
                ->where('structureelements.rgt', '>', $ancestorOf->rgt)
                ->where('structureelements.root', $ancestorOf->root)
                ->when(
                    $elementQuery->ancestorDist,
                    fn (ElementQuery $q): ElementQuery => $q->where('structureelements.level', '>=', $ancestorOf->level - $elementQuery->ancestorDist)
                );
        }

        if ($elementQuery->descendantOf !== null) {
            $descendantOf = $elementQuery->normalizeStructureParamValue('descendantOf');

            $elementQuery
                ->where('structureelements.lft', '>', $descendantOf->lft)
                ->where('structureelements.rgt', '<', $descendantOf->rgt)
                ->where('structureelements.root', $descendantOf->root)
                ->when(
                    $elementQuery->descendantDist,
                    fn (ElementQuery $q): ElementQuery => $q->where('structureelements.level', '<=', $descendantOf->level + $elementQuery->descendantDist)
                );
        }

        foreach (['siblingOf', 'prevSiblingOf', 'nextSiblingOf'] as $param) {
            if ($elementQuery->{$param} === null) {
                continue;
            }

            $siblingOf = $elementQuery->normalizeStructureParamValue($param);

            $elementQuery
                ->where('structureelements.level', $siblingOf->level)
                ->where('structureelements.root', $siblingOf->root)
                ->whereNot('structureelements.elementId', $siblingOf->id);

            if ($siblingOf->level !== 1) {
                $parent = $siblingOf->getParent();

                if (! $parent) {
                    throw new QueryAbortedException;
                }

                $elementQuery
                    ->where('structureelements.lft', '>', $parent->lft)
                    ->where('structureelements.rgt', '<', $parent->rgt);
            }

            switch ($param) {
                case 'prevSiblingOf':
                    $elementQuery->orderByDesc('structureelements.lft');
                    $elementQuery
                        ->where('structureelements.lft', '<', $siblingOf->lft)
                        ->orderByDesc('structureelements.lft')
                        ->limit(1);
                    break;
                case 'nextSiblingOf':
                    $elementQuery->orderBy('structureelements.lft');
                    $elementQuery
                        ->where('structureelements.lft', '>', $siblingOf->lft)
                        ->orderBy('structureelements.lft')
                        ->limit(1);
                    break;
            }
        }

        if ($elementQuery->positionedBefore !== null) {
            $positionedBefore = $elementQuery->normalizeStructureParamValue('positionedBefore');

            $elementQuery
                ->where('structureelements.lft', '<', $positionedBefore->lft)
                ->where('structureelements.root', $positionedBefore->root);
        }

        if ($elementQuery->positionedAfter !== null) {
            $positionedAfter = $elementQuery->normalizeStructureParamValue('positionedAfter');

            $elementQuery
                ->where('structureelements.lft', '>', $positionedAfter->rgt)
                ->where('structureelements.root', $positionedAfter->root);
        }

        if (isset($elementQuery->level)) {
            self::applyLevelInternal($elementQuery, $elementQuery->level);
        }

        if ($elementQuery->leaves) {
            $elementQuery->where('structureelements.rgt', new Add('structureelements.lft', new Number(1)));
        }
    }

    /**
     * Joins the structure data into the query, if it hasn't been already.
     *
     * @param  ElementQuery<*>  $elementQuery
     */
    private static function prepForStructureParams(ElementQuery $elementQuery): void
    {
        $joinTable = Table::STRUCTUREELEMENTS.' as structureelements';

        if ($elementQuery->query->joinsTable($joinTable)) {
            return;
        }

        // Only elements built from the default columns get the structure columns, so a custom select stays as written
        $selectsDefaultColumns = $elementQuery->selectsDefaultColumns ?? in_array('**', $elementQuery->query->columns ?? [], true);

        if ($selectsDefaultColumns) {
            $elementQuery->query->addSelect([
                'structureelements.root as root',
                'structureelements.lft as lft',
                'structureelements.rgt as rgt',
                'structureelements.level as level',
            ]);
        }

        if ($elementQuery->structureId) {
            $elementQuery->query->leftJoin($joinTable, fn (JoinClause $join) => $join
                ->on('structureelements.elementId', '=', 'elements.id')
                ->where('structureelements.structureId', $elementQuery->structureId));
        } else {
            $existsQuery = DB::table(Table::STRUCTURES)
                // Use index hints to specify index so Mysql does not select the less
                // performant one (dateDeleted).
                ->when(
                    DB::isMysql(),
                    fn (Builder $query) => $query->useIndex('primary'),
                )
                ->whereColumn('id', 'structureelements.structureId')
                ->whereNull('dateDeleted');

            $elementQuery->query
                ->when($selectsDefaultColumns, fn (Builder $query) => $query->addSelect('structureelements.structureId as structureId'))
                ->leftJoin($joinTable, fn (JoinClause $join) => $join
                    ->on('structureelements.elementId', '=', 'elements.id')
                    ->whereExists($existsQuery));
        }
    }

    /** @param ElementQuery<*> $elementQuery */
    public static function applyHasDescendants(BuilderContract $query, ?bool $value, ElementQuery $elementQuery): void
    {
        if (is_null($value)) {
            return;
        }

        self::prepForStructureParams($elementQuery);
        self::applyHasDescendantsInternal($query, $value);
    }

    private static function applyHasDescendantsInternal(BuilderContract $query, ?bool $value): void
    {
        $query->when(
            $value,
            fn (BuilderContract $q) => $q->where('structureelements.rgt', '>', new Add('structureelements.lft', new Number(1))),
            fn (BuilderContract $q) => $q->where('structureelements.rgt', '=', new Add('structureelements.lft', new Number(1))),
        );
    }

    /** @param ElementQuery<*> $elementQuery */
    public static function applyLevel(BuilderContract $query, mixed $value, ElementQuery $elementQuery): void
    {
        if (is_null($value)) {
            return;
        }

        self::prepForStructureParams($elementQuery);
        self::applyLevelInternal($query, $value);
    }

    private static function applyLevelInternal(BuilderContract $query, mixed $value): void
    {
        $allowNull = is_array($value) && in_array(null, $value, true);

        $query->when(
            value: $allowNull,
            callback: fn (BuilderContract $q) => $q->where(function (Builder $q) use ($value): void {
                $q->whereNumericParam('structureelements.level', array_filter($value, fn ($v): bool => $v !== null))
                    ->orWhereNull('structureelements.level');
            }),
            default: fn (BuilderContract $q) => $q->whereNumericParam('structureelements.level', $value),
        );
    }

    /**
     * Normalizes a structure param value to either an Element object or false.
     *
     * @param  string  $property  The parameter’s property name.
     * @return ElementInterface The normalized element
     *
     * @throws QueryAbortedException if the element can't be found
     */
    private function normalizeStructureParamValue(string $property): ElementInterface
    {
        $element = $this->{$property};

        if ($element === false) {
            throw new QueryAbortedException;
        }

        if ($element instanceof ElementInterface && ! $element->lft) {
            $element = $element->getCanonicalId();

            if ($element === null) {
                throw new QueryAbortedException;
            }
        }

        if (! $element instanceof ElementInterface) {
            $element = Elements::getElementById($element, $this->elementType, $this->siteId, [
                'structureId' => $this->structureId,
            ]);

            if ($element === null) {
                $this->{$property} = false;
                throw new QueryAbortedException;
            }
        }

        if (! $element->lft) {
            if ($element->getIsDerivative()) {
                $element = $element->getCanonical(true);
            }

            if (! $element->lft) {
                $this->{$property} = false;
                throw new QueryAbortedException;
            }
        }

        return $this->{$property} = $element;
    }
}
