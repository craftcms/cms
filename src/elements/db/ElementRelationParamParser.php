<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\db;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\fields\BaseRelationField;
use craft\fields\Matrix;
use craft\helpers\StringHelper;
use craft\models\Site;
use Illuminate\Support\Collection;
use yii\base\BaseObject;
use yii\base\InvalidArgumentException;

/**
 * Parses a relatedTo param on an ElementQuery.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class ElementRelationParamParser extends BaseObject
{
    public const DIR_FORWARD = 0;
    public const DIR_REVERSE = 1;

    private static int $_relateSourceNestedElementsCount = 0;

    private static int $_relateTargetNestedElementsCount = 0;

    private static int $_relateSourcesCount = 0;

    private static int $_relateTargetsCount = 0;

    /**
     * @var FieldInterface[]|null The custom fields that are game for the query.
     */
    public ?array $fields = null;

    /**
     * Normalizes a `relatedTo` param for [[parse()]].
     *
     * @param array|string|int|ElementInterface $relatedToParam
     * @param int|string|int[]|null $siteId
     * @throws InvalidArgumentException if any of the relation criteria contain an invalid site handle
     * @since 3.6.11
     */
    public static function normalizeRelatedToParam(mixed $relatedToParam, array|int|string|null $siteId = null): array
    {
        // Ensure it's an array
        if (!is_array($relatedToParam)) {
            if (is_string($relatedToParam)) {
                $relatedToParam = StringHelper::split($relatedToParam);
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
            fn ($relatedToParam): array => static::normalizeRelatedToCriteria($relatedToParam, $siteId)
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
                $relatedToParam[] = static::normalizeRelatedToCriteria($orElements, $siteId);
            }
        }

        array_unshift($relatedToParam, $glue);
        return $relatedToParam;
    }

    /**
     * Normalizes an individual `relatedTo` criteria.
     *
     * @param int|string|int[]|null $siteId
     * @throws InvalidArgumentException if the criteria contains an invalid site handle
     * @since 3.6.11
     */
    public static function normalizeRelatedToCriteria(mixed $relCriteria, array|int|string|null $siteId = null): array
    {
        if (
            !is_array($relCriteria) ||
            (!isset($relCriteria['element']) && !isset($relCriteria['sourceElement']) && !isset($relCriteria['targetElement']))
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

                $siteModel = Craft::$app->getSites()->getSiteByHandle($site);
                if (!$siteModel) {
                    // Invalid handle
                    throw new InvalidArgumentException("Invalid site: $site");
                }
                return $siteModel->id;
            }, is_array($relCriteria['sourceSite']) ? $relCriteria['sourceSite'] : [$relCriteria['sourceSite']]);

            $relCriteria['sourceSite'] = is_array($relCriteria['sourceSite']) ? $sourceSiteIds : $sourceSiteIds[0];
        }

        // Normalize the elements
        foreach (['element', 'sourceElement', 'targetElement'] as $elementParam) {
            if (isset($relCriteria[$elementParam])) {
                $elements = &$relCriteria[$elementParam];

                if (!is_array($elements)) {
                    if (is_string($elements)) {
                        $elements = StringHelper::split($elements);
                    } elseif ($elements instanceof Collection) {
                        $elements = $elements->all();
                    } else {
                        $elements = [$elements];
                    }
                }

                if (
                    isset($elements[0]) &&
                    is_string($elements[0]) &&
                    in_array($elements[0], ['and', 'or'], true)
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
     * @param int|string|int[]|null $siteId
     */
    public function parse(mixed $relatedToParam, array|int|string|null $siteId = null): array|false
    {
        $relatedToParam = static::normalizeRelatedToParam($relatedToParam, $siteId);
        $glue = array_shift($relatedToParam);

        if ($relatedToParam === []) {
            return false;
        }

        $conditions = [];

        foreach ($relatedToParam as $relCriteria) {
            $condition = $this->_subparse($relCriteria);

            if ($condition) {
                $conditions[] = $condition;
            } elseif ($glue === 'or') {
                continue;
            } else {
                return false;
            }
        }

        return $this->_combineConditions($conditions, $glue);
    }

    /**
     * @param array<int, mixed> $conditions
     */
    private function _combineConditions(array $conditions, string $glue): array|false
    {
        if ($conditions === []) {
            return false;
        }

        if (count($conditions) === 1) {
            return $conditions[0];
        }

        if ($glue === 'or') {
            $subQueries = array_column($conditions, 'elements.id');
            if (count($subQueries) === count($conditions)) {
                $ids = array_shift($subQueries);
                foreach ($subQueries as $subQuery) {
                    $ids->union($subQuery, true);
                }

                // MySQL can use a semijoin when the union is in a derived table rather than directly in the IN clause.
                return ['elements.id' => (new Query())->from(['related' => $ids])];
            }
        }

        array_unshift($conditions, $glue);

        return $conditions;
    }

    /**
     * Parses a part of a relatedTo element query param and returns the condition or `false` if there's an issue.
     */
    private function _subparse(mixed $relCriteria): mixed
    {
        // Get the element IDs, wherever they are
        $relElementIds = [];
        $relSourceElementIds = [];
        $glue = 'or';

        $elementParams = ['element', 'sourceElement', 'targetElement'];

        foreach ($elementParams as $elementParam) {
            if (isset($relCriteria[$elementParam])) {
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
        }

        if ($relElementIds === []) {
            return false;
        }

        // Going both ways?
        if ($elementParam === 'element') {
            array_unshift($relElementIds, $glue);

            return $this->parse([
                'or',
                [
                    'sourceElement' => $relElementIds,
                    'field' => $relCriteria['field'],
                    'sourceSite' => $relCriteria['sourceSite'],
                ],
                [
                    'targetElement' => $relSourceElementIds,
                    'field' => $relCriteria['field'],
                    'sourceSite' => $relCriteria['sourceSite'],
                ],
            ]);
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
                $newRelatedToParam[] = [$elementParam => [$elementId]];
            }

            return $this->parse($newRelatedToParam);
        }

        $conditions = [];
        $relationFieldIds = [];

        if ($relCriteria['field']) {
            // Loop through all of the fields in this rel criteria, create the Matrix-specific
            // conditions right away and save the normal field IDs for later
            $fields = $relCriteria['field'];
            if (!is_array($fields)) {
                $fields = is_string($fields) ? StringHelper::split($fields) : [$fields];
            }

            // We only care about the fields provided by the element query if the target elements were specified,
            // and the element query is fetching the source elements where the provided field(s) actually exist.
            $useElementQueryFields = $dir === self::DIR_REVERSE;

            foreach ($fields as $field) {
                if (($fieldModel = $this->_getField($field, $fieldHandleParts, $useElementQueryFields)) === null) {
                    Craft::warning('Attempting to load relations for an invalid field: ' . $field);

                    return false;
                }

                if ($fieldModel instanceof BaseRelationField) {
                    // We'll deal with normal relation fields all together
                    $relationFieldIds[] = $fieldModel->id;
                } elseif ($fieldModel instanceof Matrix) {
                    $nestedFieldIds = [];

                    // Searching by a specific nested field?
                    if (isset($fieldHandleParts[1])) {
                        // There could be more than one field with this handle, so we must loop through all
                        // the field layouts on this field
                        foreach ($fieldModel->getEntryTypes() as $entryType) {
                            $nestedField = $entryType->getFieldLayout()->getFieldByHandle($fieldHandleParts[1]);
                            if ($nestedField) {
                                $nestedFieldIds[] = $nestedField->id;
                            }
                        }

                        if ($nestedFieldIds === []) {
                            continue;
                        }
                    }

                    if ($dir === self::DIR_FORWARD) {
                        self::$_relateSourcesCount++;
                        self::$_relateTargetNestedElementsCount++;

                        $sourcesAlias = 'sources' . self::$_relateSourcesCount;
                        $targetNestedElementsAlias = 'target_nestedelements' . self::$_relateTargetNestedElementsCount;
                        $targetContainerElementsAlias = 'target_containerelements' . self::$_relateTargetNestedElementsCount;

                        $subQuery = (new Query())
                            ->select(["$sourcesAlias.targetId"])
                            ->from([$sourcesAlias => Table::RELATIONS])
                            ->innerJoin([$targetNestedElementsAlias => Table::ENTRIES], "[[$targetNestedElementsAlias.id]] = [[$sourcesAlias.sourceId]]")
                            ->innerJoin([$targetContainerElementsAlias => Table::ELEMENTS], "[[$targetContainerElementsAlias.id]] = [[$targetNestedElementsAlias.id]]")
                            ->where([
                                "$targetNestedElementsAlias.primaryOwnerId" => $relElementIds,
                                "$targetNestedElementsAlias.fieldId" => $fieldModel->id,
                                "$targetContainerElementsAlias.enabled" => true,
                                "$targetContainerElementsAlias.dateDeleted" => null,
                            ]);

                        if ($relCriteria['sourceSite']) {
                            $subQuery->andWhere([
                                'or',
                                ["$sourcesAlias.sourceSiteId" => null],
                                ["$sourcesAlias.sourceSiteId" => $relCriteria['sourceSite']],
                            ]);
                        }

                        if ($nestedFieldIds !== []) {
                            $subQuery->andWhere(["$sourcesAlias.fieldId" => $nestedFieldIds]);
                        }
                    } else {
                        self::$_relateSourceNestedElementsCount++;
                        $sourceNestedElementsAlias = 'source_nestedelements' . self::$_relateSourceNestedElementsCount;
                        $sourceContainerElementsAlias = 'source_containerelements' . self::$_relateSourceNestedElementsCount;
                        $nestedElementTargetsAlias = 'nestedelement_targets' . self::$_relateSourceNestedElementsCount;

                        $subQuery = (new Query())
                            ->select(["$sourceNestedElementsAlias.primaryOwnerId"])
                            ->from([$sourceNestedElementsAlias => Table::ENTRIES])
                            ->innerJoin([$sourceContainerElementsAlias => Table::ELEMENTS], "[[$sourceContainerElementsAlias.id]] = [[$sourceNestedElementsAlias.id]]")
                            ->innerJoin([$nestedElementTargetsAlias => Table::RELATIONS], "[[$nestedElementTargetsAlias.sourceId]] = [[$sourceNestedElementsAlias.id]]")
                            ->where([
                                "$sourceContainerElementsAlias.enabled" => true,
                                "$sourceContainerElementsAlias.dateDeleted" => null,
                                "$nestedElementTargetsAlias.targetId" => $relElementIds,
                                "$sourceNestedElementsAlias.fieldId" => $fieldModel->id,
                            ]);

                        if ($relCriteria['sourceSite']) {
                            $subQuery->andWhere([
                                'or',
                                ["$nestedElementTargetsAlias.sourceSiteId" => null],
                                ["$nestedElementTargetsAlias.sourceSiteId" => $relCriteria['sourceSite']],
                            ]);
                        }

                        if ($nestedFieldIds !== []) {
                            $subQuery->andWhere(["$nestedElementTargetsAlias.fieldId" => $nestedFieldIds]);
                        }
                    }

                    $conditions[] = ['elements.id' => $subQuery];
                    unset($subQuery);
                } else {
                    Craft::warning('Attempting to load relations for a non-relational field: ' . $fieldModel->handle);

                    return false;
                }
            }
        }

        // If there were no fields, or there are some non-Matrix fields, add the
        // normal relation condition. (Basically, run this code if the rel criteria wasn't exclusively for
        // Matrix fields.)
        if (empty($relCriteria['field']) || $relationFieldIds !== []) {
            if ($dir === self::DIR_FORWARD) {
                self::$_relateSourcesCount++;
                $relTableAlias = 'sources' . self::$_relateSourcesCount;
                $relConditionColumn = 'sourceId';
                $relElementColumn = 'targetId';
            } else {
                self::$_relateTargetsCount++;
                $relTableAlias = 'targets' . self::$_relateTargetsCount;
                $relConditionColumn = 'targetId';
                $relElementColumn = 'sourceId';
            }

            $subQuery = (new Query())
                ->select(["$relTableAlias.$relElementColumn"])
                ->from([$relTableAlias => Table::RELATIONS])
                ->where(["$relTableAlias.$relConditionColumn" => $relElementIds]);

            if ($relCriteria['sourceSite']) {
                $subQuery->andWhere([
                    'or',
                    ["$relTableAlias.sourceSiteId" => null],
                    ["$relTableAlias.sourceSiteId" => $relCriteria['sourceSite']],
                ]);
            }

            if ($relationFieldIds !== []) {
                $subQuery->andWhere(["$relTableAlias.fieldId" => $relationFieldIds]);
            }

            $conditions[] = ['elements.id' => $subQuery];
        }

        return $this->_combineConditions($conditions, 'or');
    }

    /**
     * Returns a field model based on its handle or ID.
     */
    private function _getField(mixed $field, ?array &$fieldHandleParts, bool $useElementQueryFields): ?FieldInterface
    {
        if (is_numeric($field)) {
            $fieldHandleParts = null;
            return Craft::$app->getFields()->getFieldById($field);
        }

        $fieldHandleParts = explode('.', $field);
        $fieldHandle = $fieldHandleParts[0];

        if ($useElementQueryFields) {
            return $this->fields[$fieldHandle] ?? null;
        }

        return Craft::$app->getFields()->getFieldByHandle($fieldHandle);
    }
}
