<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\base;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use craft\errors\GqlException;
use craft\helpers\ArrayHelper;
use craft\helpers\Component;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use GraphQL\Type\Definition\InputObjectType;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.6.0
 */
abstract class RelationArgumentHandler extends ArgumentHandler
{
    private array $_memoizedValues = [];

    /**
     * Get the IDs of elements returned by configuring the provided element query with given criteria.
     *
     * @param class-string<ElementInterface> $elementType
     * @return int[][]
     */
    protected function getIds(string $elementType, array $criteriaList = []): array
    {
        $resolverClass = $this->elementResolverClass();
        $criteriaType = $resolverClass !== null ? $this->criteriaType() : null;
        $idSets = [];

        foreach ($criteriaList as $criteria) {
            // Drop any query builder keys (`where`, `join`, `select`, etc.) before configuring the
            // query, so relation arguments can’t set raw SQL on it. The element query resolver in
            // `craft\gql\types\elements\Element` cleanses its arguments the same way.
            // `orderBy` is a supported argument here (e.g. with `limit`), so it’s kept if it’s safe.
            // An explicit `null` is kept too, since it turns off the default order.
            $hasOrderBy = array_key_exists('orderBy', $criteria);
            $orderBy = $criteria['orderBy'] ?? null;
            $criteria = Component::cleanseConfig(ElementHelper::cleanseQueryCriteria($criteria));

            if ($orderBy !== null && $orderBy !== '') {
                if (
                    !is_string($orderBy) ||
                    (
                        !in_array(strtolower(trim($orderBy)), ['rand()', 'random()'], true) &&
                        !Db::isSafeOrderBy($orderBy)
                    )
                ) {
                    throw new GqlException('Illegal value for `orderBy` argument.');
                }
            }

            if ($hasOrderBy) {
                $criteria['orderBy'] = $orderBy;
            }

            // Only pass resolvers the arguments the relation’s input type defines, as they might call a method for each
            // criteria key
            if ($criteriaType !== null) {
                $criteria = array_intersect_key($criteria, $criteriaType->getFields());
            }

            // Run the criteria through the resolver if there is one, so they only match what the schema can read.
            // Otherwise configure the query, which only sets its properties.
            if ($resolverClass !== null) {
                $elementQuery = $resolverClass::prepareRootQuery($criteria);
                $idSets[] = $elementQuery instanceof ElementQuery ? $elementQuery->ids() : [];
                continue;
            }

            /** @var ElementQuery<array-key, ElementInterface> $elementQuery */
            $elementQuery = Craft::configure(Craft::$app->getElements()->createElementQuery($elementType), $criteria);
            $idSets[] = $elementQuery->ids();
        }

        return $idSets;
    }

    /**
     * Returns the GraphQL input type that defines the criteria this argument accepts.
     *
     * If this returns a type, only the criteria it defines are passed to [[elementResolverClass()]]. Handlers that
     * override [[elementResolverClass()]] should override this as well, as resolvers that don’t apply their arguments
     * with [[ElementResolver::applyArguments()]] call a query method for each one.
     *
     * @since 5.12.9
     */
    protected function criteriaType(): ?InputObjectType
    {
        return null;
    }

    /**
     * Returns the [[ElementResolver]] class whose top-level query each relation criterion
     * should run through, so criteria only match elements the active schema can read.
     *
     * Handlers that don’t override this (the default) query the element type without the
     * schema’s restrictions, for backwards compatibility.
     *
     * @return class-string<ElementResolver>|null
     * @since 5.12.7
     */
    protected function elementResolverClass(): ?string
    {
        return null;
    }

    public function handleArgumentCollection(array $argumentList = []): array
    {
        if (!array_key_exists($this->argumentName, $argumentList)) {
            return $argumentList;
        }

        $argumentValue = $argumentList[$this->argumentName];

        // Extract relatedViaField and relatedViaSite values
        $relationParams = [];
        foreach ($argumentValue as &$value) {
            $relationParams[] = array_filter([
                'field' => ArrayHelper::remove($value, 'relatedViaField'),
                'sourceSite' => ArrayHelper::remove($value, 'relatedViaSite'),
            ]);
        }

        $hash = md5(serialize($argumentValue));

        // See if we have done something exactly like this already.
        if (!array_key_exists($hash, $this->_memoizedValues)) {
            $this->_memoizedValues[$hash] = $this->handleArgument($argumentValue);
        }

        $idSets = $this->_memoizedValues[$hash];

        // Enforce no matches, if no matches. Doh.
        if (empty($idSets)) {
            $idSets = [[0]];
        }

        $relatedTo = $this->prepareRelatedTo($argumentList['relatedTo'] ?? []);

        if ($relatedTo === []) {
            $relatedTo = ['and'];
        }

        foreach ($idSets as $i => $idSet) {
            $relatedTo[] = ['element' => $idSet] + ($relationParams[$i] ?? []);
        }

        $argumentList['relatedTo'] = $relatedTo;
        unset($argumentList[$this->argumentName]);

        return $argumentList;
    }

    protected function handleArgument($argumentValue): mixed
    {
        // Recursively parse nested arguments.
        if (ArrayHelper::isAssociative($argumentValue)) {
            $argumentValue = $this->argumentManager->prepareArguments($argumentValue);
        } elseif (is_array($argumentValue)) {
            // Entirely possible that this a list of relation arguments.
            foreach ($argumentValue as &$nestedArgumentValue) {
                if (ArrayHelper::isAssociative($nestedArgumentValue)) {
                    $nestedArgumentValue = $this->argumentManager->prepareArguments($nestedArgumentValue);
                }
            }
        }

        return $argumentValue;
    }

    /**
     * Prepare the `relatedTo` argument.
     *
     * @param array<int, mixed> $relatedTo
     */
    protected function prepareRelatedTo(array $relatedTo): array
    {
        // Convert numeric arrays to ['and', ['element' => [...]]]

        if ($relatedTo === []) {
            return [];
        }

        // If it begins with an "and" or an "or", just drop it, but keep note of it.
        $firstOperand = StringHelper::toLowerCase($relatedTo[0]);
        if ($firstOperand === 'or' || $firstOperand === 'and') {
            array_shift($relatedTo);
        }

        if (ArrayHelper::isNumeric($relatedTo)) {
            // If it was "and", split out all the ids to their own condition
            if ($firstOperand === 'and') {
                $output = ['and'];

                foreach ($relatedTo as $relatedId) {
                    $output[] = ['element' => $relatedId];
                }

                return $output;
            }

            $relatedTo = ['and', ['element' => $relatedTo]];
        } else {
            array_unshift($relatedTo, 'and');
        }

        return $relatedTo;
    }
}
