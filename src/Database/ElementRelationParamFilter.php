<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\RelationalFieldInterface;
use CraftCms\Cms\Field\Contracts\TracksReferencesFieldInterface;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * @since 6.0.0
 */
class ElementRelationParamFilter
{
    public const int DIR_FORWARD = 0;

    public const int DIR_REVERSE = 1;

    private static int $relateSourceNestedElementsCount = 0;

    private static int $relateTargetNestedElementsCount = 0;

    private static int $relateSourcesCount = 0;

    private static int $relateTargetsCount = 0;

    public function __construct(
        /**
         * @var FieldInterface[]|null The custom fields that are game for the query.
         */
        public ?array $fields = null,
    ) {}

    /**
     * Normalizes a `relatedTo` param for [[parse()]].
     *
     * @param  array<array-key, mixed>|string|int|ElementInterface  $relatedToParam
     * @param  int|string|int[]|null  $siteId
     * @return array<int, string|array<string, mixed>>
     *
     * @throws InvalidArgumentException if any of the relation criteria contain an invalid site handle
     */
    public static function normalizeRelatedToParam(mixed $relatedToParam, array|int|string|null $siteId = null): array
    {
        // Ensure it's an array
        if (! is_array($relatedToParam)) {
            if (is_string($relatedToParam)) {
                $relatedToParam = str($relatedToParam)->explode(',')->all();
            } elseif ($relatedToParam instanceof Collection) {
                $relatedToParam = $relatedToParam->all();
            } else {
                $relatedToParam = [$relatedToParam];
            }
        }

        if (
            isset($relatedToParam[0]) &&
            is_string($relatedToParam[0]) &&
            in_array($relatedToParam[0], ['and', 'or'], true)
        ) {
            $glue = array_shift($relatedToParam);
            if ($glue === 'and' && count($relatedToParam) < 2) {
                $glue = 'or';
            }
        } else {
            $glue = 'or';
        }

        if (isset($relatedToParam['element']) || isset($relatedToParam['sourceElement']) || isset($relatedToParam['targetElement'])) {
            $relatedToParam = [$relatedToParam];
        }

        $relatedToParam = Collection::make($relatedToParam)->map(
            fn ($relatedToParam): array => self::normalizeRelatedToCriteria($relatedToParam, $siteId),
        )->all();

        if ($glue === 'or') {
            // Group all of the OR elements, so we avoid adding massive JOINs to the query
            $orElements = [];

            foreach ($relatedToParam as $i => $relCriteria) {
                if (
                    isset($relCriteria['element']) &&
                    $relCriteria['element'][0] === 'or'
                    && $relCriteria['field'] === null &&
                    $relCriteria['sourceSite'] === $siteId
                ) {
                    array_push($orElements, ...array_slice($relCriteria['element'], 1));
                    unset($relatedToParam[$i]);
                }
            }

            if ($orElements !== []) {
                $relatedToParam[] = self::normalizeRelatedToCriteria($orElements, $siteId);
            }
        }

        array_unshift($relatedToParam, $glue);

        return $relatedToParam;
    }

    /**
     * Normalizes an individual `relatedTo` criteria.
     *
     * @param  int|string|int[]|null  $siteId
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException if the criteria contains an invalid site handle
     */
    public static function normalizeRelatedToCriteria(mixed $relCriteria, array|int|string|null $siteId = null): array
    {
        if (
            ! is_array($relCriteria) ||
            (! isset($relCriteria['element']) && ! isset($relCriteria['sourceElement']) && ! isset($relCriteria['targetElement']))
        ) {
            $relCriteria = ['element' => $relCriteria];
        }

        // Merge in default criteria params
        $relCriteria += [
            'field' => null,
            'sourceSite' => $siteId,
        ];

        // Normalize the sourceSite param (should be an ID or list of IDs)
        if ($relCriteria['sourceSite']) {
            $sourceSiteIds = array_map(function (mixed $site) {
                if ($site instanceof Site) {
                    return $site->id;
                }

                if (is_numeric($site)) {
                    return $site;
                }

                $siteModel = Sites::getSiteByHandle($site);
                if (! $siteModel) {
                    // Invalid handle
                    throw new InvalidArgumentException("Invalid site: $site");
                }

                return $siteModel->id;
            }, Arr::wrap($relCriteria['sourceSite']));

            $relCriteria['sourceSite'] = is_array($relCriteria['sourceSite']) ? $sourceSiteIds : $sourceSiteIds[0];
        }

        // Normalize the elements
        foreach (['element', 'sourceElement', 'targetElement'] as $elementParam) {
            if (isset($relCriteria[$elementParam])) {
                $elements = &$relCriteria[$elementParam];

                if (! is_array($elements)) {
                    if (is_string($elements)) {
                        $elements = str($elements)->explode(',');
                    }

                    if ($elements instanceof Collection) {
                        $elements = $elements->all();
                    } else {
                        $elements = [$elements];
                    }
                }

                if (
                    isset($elements[0]) &&
                    is_string($elements[0]) &&
                    in_array($elements[0], ['and', 'or'])
                ) {
                    $glue = array_shift($elements);
                    if ($glue === 'and' && count($elements) < 2) {
                        $glue = 'or';
                    }
                } else {
                    $glue = 'or';
                }

                array_unshift($elements, $glue);
                break;
            }
        }

        return $relCriteria;
    }

    /**
     * Parses a `relatedTo` element query param and returns the condition that should
     * be applied back on the element query, or `false` if there's an issue.
     *
     * @param  int|string|int[]|null  $siteId
     */
    public function apply(BuilderContract $query, mixed $relatedToParam, array|int|string|null $siteId = null, bool $matchNoneWhenInvalid = true): bool
    {
        return $this->applyNormalized($query, self::normalizeRelatedToParam($relatedToParam, $siteId), $matchNoneWhenInvalid);
    }

    /** @param array<int, string|array<string, mixed>> $relatedToParam */
    private function applyNormalized(BuilderContract $query, array $relatedToParam, bool $matchNoneWhenInvalid = true): bool
    {
        $glue = array_shift($relatedToParam);

        if ($relatedToParam === []) {
            return false;
        }

        $applied = false;
        $failed = false;

        $query->where(function (Builder $query) use ($relatedToParam, $glue, &$applied, &$failed): void {
            $alternatives = [];

            foreach ($relatedToParam as $relCriteria) {
                $condition = $query->forNestedWhere();
                $subQueries = [];
                if ($this->subparse($condition, $relCriteria, $subQueries)) {
                    $applied = true;
                } else {
                    $failed = true;
                }

                if ($glue === 'and') {
                    $this->applySubQueries($condition, $subQueries);
                } else {
                    array_push($alternatives, ...$subQueries);
                }

                $query->addNestedWhereQuery($condition, $glue);
            }

            $this->applySubQueries($query, $alternatives);
        });

        if (! $applied || ($glue === 'and' && $failed)) {
            if ($matchNoneWhenInvalid) {
                $query->whereRaw('0 = 1');
            }

            return false;
        }

        return true;
    }

    /** @param list<Builder> $subQueries */
    private function applySubQueries(Builder $query, array $subQueries): void
    {
        // SQLite limits compound selects to 500 terms.
        foreach (array_chunk($subQueries, 500) as $group) {
            $ids = array_shift($group);
            if ($group !== []) {
                foreach ($group as $subQuery) {
                    $ids->unionAll($subQuery);
                }

                // MySQL can use a semijoin when the union is in a derived table rather than directly in the IN clause.
                $ids = DB::query()->fromSub($ids, 'related');
            }

            $query->orWhereIn('elements.id', $ids);
        }
    }

    /**
     * Collects alternative ID queries in $subQueries and applies nested AND groups directly to $query.
     *
     * @param  list<Builder>  $subQueries
     */
    private function subparse(Builder $query, mixed $relCriteria, array &$subQueries): bool
    {
        // Get the element IDs, wherever they are
        $relElementIds = [];
        $relSourceElementIds = [];
        $glue = 'or';

        $elementParams = ['element', 'sourceElement', 'targetElement'];

        foreach ($elementParams as $elementParam) {
            if (! isset($relCriteria[$elementParam])) {
                continue;
            }

            $elements = $relCriteria[$elementParam];
            $glue = array_shift($elements);

            foreach ($elements as $element) {
                if (is_numeric($element)) {
                    $relElementIds[] = $element;
                    if ($elementParam === 'element') {
                        $relSourceElementIds[] = $element;
                    }
                } elseif ($element instanceof ElementInterface) {
                    if ($elementParam === 'targetElement') {
                        $relElementIds[] = $element->getCanonicalId();
                    } else {
                        $relElementIds[] = $element->id;
                        if ($elementParam === 'element') {
                            $relSourceElementIds[] = $element->getCanonicalId();
                        }
                    }
                } elseif ($element instanceof ElementQueryInterface) {
                    $ids = $element->ids();
                    array_push($relElementIds, ...$ids);
                    if ($elementParam === 'element') {
                        array_push($relSourceElementIds, ...$ids);
                    }
                }
            }

            break;
        }

        if ($relElementIds === []) {
            return false;
        }

        // Going both ways?
        if ($elementParam === 'element') {
            $directions = [];
            $source = $this->subparse($query, [
                'sourceElement' => [$glue, ...$relElementIds],
                'field' => $relCriteria['field'],
                'sourceSite' => $relCriteria['sourceSite'],
            ], $directions);
            $target = $this->subparse($query, [
                'targetElement' => ['or', ...$relSourceElementIds],
                'field' => $relCriteria['field'],
                'sourceSite' => $relCriteria['sourceSite'],
            ], $directions);

            if (! $source && ! $target) {
                $query->whereRaw('0 = 1');

                return false;
            }

            array_push($subQueries, ...$directions);

            return true;
        }

        // Figure out which direction we’re going
        if ($elementParam === 'sourceElement') {
            $dir = self::DIR_FORWARD;
        } else {
            $dir = self::DIR_REVERSE;
        }

        // Do we need to check for *all* of the element IDs?
        if ($glue === 'and') {
            // Spread it across multiple relation sub-params
            $newRelatedToParam = ['and'];

            foreach ($relElementIds as $elementId) {
                $newRelatedToParam[] = [...$relCriteria, $elementParam => ['or', $elementId]];
            }

            return $this->applyNormalized($query, $newRelatedToParam);
        }
        $relationFieldIds = [];
        $referenceFieldIds = [];
        $allFields = $relCriteria['field'] === '*';
        $applied = false;

        if ($relCriteria['field'] && ! $allFields) {
            // Loop through all of the fields in this rel criteria, create the Matrix-specific
            // conditions right away and save the normal field IDs for later
            $fields = $relCriteria['field'];
            if (! is_array($fields)) {
                $fields = is_string($fields) ? str($fields)->explode(',') : [$fields];
            }

            // We only care about the fields provided by the element query if the target elements were specified,
            // and the element query is fetching the source elements where the provided field(s) actually exist.
            $useElementQueryFields = $dir === self::DIR_REVERSE;

            foreach ($fields as $field) {
                if (($fieldModel = $this->getField($field, $fieldHandleParts, $useElementQueryFields)) === null) {
                    Log::warning('Attempting to load relations for an invalid field: '.$field);

                    return false;
                }

                if ($fieldModel instanceof RelationalFieldInterface || $fieldModel instanceof TracksReferencesFieldInterface) {
                    // We'll deal with relation fields, and other fields that store relations or references, all together.
                    // Some fields store both, such as Table fields with relation and Link columns.
                    if ($fieldModel instanceof RelationalFieldInterface) {
                        $relationFieldIds[] = $fieldModel->id;
                    }

                    if ($fieldModel instanceof TracksReferencesFieldInterface) {
                        $referenceFieldIds[] = $fieldModel->id;
                    }
                } elseif ($fieldModel instanceof Matrix) {
                    $nestedFieldIds = [];
                    $nestedReferenceFieldIds = [];

                    // Searching by a specific nested field?
                    if (isset($fieldHandleParts[1])) {
                        // There could be more than one field with this handle, so we must loop through all
                        // the field layouts on this field
                        foreach ($fieldModel->getEntryTypes() as $entryType) {
                            $nestedField = $entryType->getFieldLayout()->getFieldByHandle($fieldHandleParts[1]);
                            if (! $nestedField) {
                                continue;
                            }

                            // Reference-tracking fields store their targets in fieldreferences; some, such as
                            // Table fields, store relations too.
                            if ($nestedField instanceof TracksReferencesFieldInterface) {
                                $nestedReferenceFieldIds[] = $nestedField->id;
                            }

                            if (! $nestedField instanceof TracksReferencesFieldInterface || $nestedField instanceof RelationalFieldInterface) {
                                $nestedFieldIds[] = $nestedField->id;
                            }
                        }

                        if ($nestedFieldIds === [] && $nestedReferenceFieldIds === []) {
                            continue;
                        }
                    }

                    $nestedTables = [];

                    if (! isset($fieldHandleParts[1]) || $nestedFieldIds !== []) {
                        $nestedTables[] = [Table::RELATIONS, $nestedFieldIds];
                    }

                    if ($nestedReferenceFieldIds !== []) {
                        $nestedTables[] = [Table::FIELDREFERENCES, $nestedReferenceFieldIds];
                    }

                    foreach ($nestedTables as [$nestedTable, $nestedTableFieldIds]) {
                        if ($dir === self::DIR_FORWARD) {
                            self::$relateSourcesCount++;
                            self::$relateTargetNestedElementsCount++;

                            $sourcesAlias = 'sources'.self::$relateSourcesCount;
                            $targetNestedElementsAlias = 'target_nestedelements'.self::$relateTargetNestedElementsCount;
                            $targetContainerElementsAlias = 'target_containerelements'.self::$relateTargetNestedElementsCount;

                            $subQuery = DB::table($nestedTable, $sourcesAlias)
                                ->select("$sourcesAlias.targetId")
                                ->join(Table::ENTRIES." as $targetNestedElementsAlias", "$targetNestedElementsAlias.id", '=', "$sourcesAlias.sourceId")
                                ->join(Table::ELEMENTS." as $targetContainerElementsAlias", "$targetContainerElementsAlias.id", '=', "$targetNestedElementsAlias.id")
                                ->whereIn("$targetNestedElementsAlias.primaryOwnerId", $relElementIds)
                                ->where("$targetNestedElementsAlias.fieldId", $fieldModel->id)
                                ->where("$targetContainerElementsAlias.enabled", true)
                                ->whereNull("$targetContainerElementsAlias.dateDeleted");

                            if ($relCriteria['sourceSite']) {
                                $subQuery->where(function (Builder $query) use ($relCriteria, $sourcesAlias): void {
                                    $query->whereNull("$sourcesAlias.sourceSiteId")
                                        ->orWhereIn("$sourcesAlias.sourceSiteId", Arr::wrap($relCriteria['sourceSite']));
                                });
                            }

                            if (! empty($nestedTableFieldIds)) {
                                $subQuery->whereIn("$sourcesAlias.fieldId", $nestedTableFieldIds);
                            }
                        } else {
                            self::$relateSourceNestedElementsCount++;
                            $sourceNestedElementsAlias = 'source_nestedelements'.self::$relateSourceNestedElementsCount;
                            $sourceContainerElementsAlias = 'source_containerelements'.self::$relateSourceNestedElementsCount;
                            $nestedElementTargetsAlias = 'nestedelement_targets'.self::$relateSourceNestedElementsCount;

                            $subQuery = DB::table(Table::ENTRIES, $sourceNestedElementsAlias)
                                ->select("$sourceNestedElementsAlias.primaryOwnerId")
                                ->join(Table::ELEMENTS." as $sourceContainerElementsAlias", "$sourceContainerElementsAlias.id", '=', "$sourceNestedElementsAlias.id")
                                ->join($nestedTable." as $nestedElementTargetsAlias", "$nestedElementTargetsAlias.sourceId", '=', "$sourceNestedElementsAlias.id")
                                ->where("$sourceContainerElementsAlias.enabled", true)
                                ->whereNull("$sourceContainerElementsAlias.dateDeleted")
                                ->whereIn("$nestedElementTargetsAlias.targetId", $relElementIds)
                                ->where("$sourceNestedElementsAlias.fieldId", $fieldModel->id);

                            if ($relCriteria['sourceSite']) {
                                $subQuery->where(function (Builder $query) use ($relCriteria, $nestedElementTargetsAlias): void {
                                    $query->whereNull("$nestedElementTargetsAlias.sourceSiteId")
                                        ->orWhereIn("$nestedElementTargetsAlias.sourceSiteId", Arr::wrap($relCriteria['sourceSite']));
                                });
                            }

                            if (! empty($nestedTableFieldIds)) {
                                $subQuery->whereIn("$nestedElementTargetsAlias.fieldId", $nestedTableFieldIds);
                            }
                        }

                        $subQueries[] = $subQuery;
                        $applied = true;

                        unset($subQuery);
                    }
                } else {
                    Log::warning('Attempting to load relations for a non-relational field: '.$fieldModel->handle);

                    return false;
                }
            }
        }

        // If there were no fields, or there are some non-Matrix fields, add the
        // normal relation condition. (Basically, run this code if the rel criteria wasn't exclusively for
        // Matrix fields.) Field references are only checked for reference-tracking fields, or all fields (`*`).
        $tables = [];

        if (empty($relCriteria['field']) || $allFields || $relationFieldIds !== []) {
            $tables[] = [Table::RELATIONS, $relationFieldIds];
        }

        if ($allFields || $referenceFieldIds !== []) {
            $tables[] = [Table::FIELDREFERENCES, $referenceFieldIds];
        }

        foreach ($tables as [$table, $fieldIds]) {
            if ($dir === self::DIR_FORWARD) {
                self::$relateSourcesCount++;
                $relTableAlias = 'sources'.self::$relateSourcesCount;
                $relConditionColumn = 'sourceId';
                $relElementColumn = 'targetId';
            } else {
                self::$relateTargetsCount++;
                $relTableAlias = 'targets'.self::$relateTargetsCount;
                $relConditionColumn = 'targetId';
                $relElementColumn = 'sourceId';
            }

            $subQuery = DB::table($table, $relTableAlias)
                ->select("$relTableAlias.$relElementColumn")
                ->whereIn("$relTableAlias.$relConditionColumn", $relElementIds);

            if ($relCriteria['sourceSite']) {
                $subQuery->where(function (Builder $query) use ($relCriteria, $relTableAlias): void {
                    $query->whereNull("$relTableAlias.sourceSiteId")
                        ->orWhereIn("$relTableAlias.sourceSiteId", Arr::wrap($relCriteria['sourceSite']));
                });
            }

            if (! empty($fieldIds)) {
                $subQuery->whereIn("$relTableAlias.fieldId", $fieldIds);
            }

            $subQueries[] = $subQuery;
            $applied = true;
        }

        return $applied;
    }

    /**
     * Returns a field model based on its handle or ID.
     */
    /** @param list<string>|null $fieldHandleParts */
    private function getField(mixed $field, ?array &$fieldHandleParts, bool $useElementQueryFields): ?FieldInterface
    {
        if (is_numeric($field)) {
            $fieldHandleParts = null;

            return Fields::getFieldById($field);
        }

        $fieldHandleParts = explode('.', (string) $field);
        $fieldHandle = $fieldHandleParts[0];

        if ($useElementQueryFields) {
            return $this->fields[$fieldHandle] ?? null;
        }

        return Fields::getFieldByHandle($fieldHandle);
    }
}
