<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Handlers;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Typecast;
use GraphQL\Type\Definition\InputObjectType;
use Override;

/**
 * @since 6.0.0
 */
abstract class RelationArgumentHandler extends ArgumentHandler
{
    /** @var array<string, list<list<int>>> */
    private array $_memoizedValues = [];

    /**
     * @param  class-string<ElementInterface>  $elementType
     * @param  array<array-key, array<string, mixed>>  $criteriaList
     * @return list<list<int>>
     */
    protected function getIds(string $elementType, array $criteriaList = []): array
    {
        $resolverClass = $this->elementResolverClass();
        $criteriaType = $resolverClass !== null ? $this->criteriaType() : null;
        $idSets = [];

        foreach ($criteriaList as $criteria) {
            // ArgumentManager parsed orderBy into [column, direction] pairs, which orderBy() can't take as one array
            $orderBy = Arr::pull($criteria, 'orderBy');

            // Drop any query builder keys (`where`, `join`, `orders`, etc.) before configuring the query,
            // so relation arguments can't set raw SQL on it. The eager loader cleanses its criteria the same way.
            $criteria = ElementHelper::cleanseQueryCriteria($criteria);

            // Only pass resolvers the arguments the relation's input type defines, as they might call a method for each
            // criteria key
            if ($criteriaType instanceof InputObjectType) {
                $criteria = array_intersect_key($criteria, $criteriaType->getFields());
            }

            // Run the criteria through the resolver if there is one, so they only match what the schema can read.
            // Otherwise configure the query, which only sets query params.
            if ($resolverClass !== null) {
                $elementQuery = $resolverClass::prepareRootQuery($criteria);

                if (! $elementQuery instanceof ElementQuery) {
                    $idSets[] = [];

                    continue;
                }
            } else {
                /** @var ElementQuery<ElementInterface> $elementQuery */
                $elementQuery = Typecast::configure(Elements::createElementQuery($elementType), $criteria);
            }

            if (is_array($orderBy)) {
                foreach ($orderBy as [$column, $direction]) {
                    $elementQuery->orderBy($column, $direction);
                }
            }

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
     * @since 6.0.0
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
     */
    protected function elementResolverClass(): ?string
    {
        return null;
    }

    #[Override]
    public function handleArgumentCollection(array $argumentList = []): array
    {
        if (! array_key_exists($this->argumentName, $argumentList)) {
            return $argumentList;
        }

        $argumentValue = $argumentList[$this->argumentName];

        // Extract relatedViaField and relatedViaSite values
        $relationParams = [];
        foreach ($argumentValue as &$value) {
            $relationParams[] = array_filter([
                'field' => is_array($value) ? Arr::pull($value, 'relatedViaField') : null,
                'sourceSite' => is_array($value) ? Arr::pull($value, 'relatedViaSite') : null,
            ]);
        }

        $hash = md5(serialize($argumentValue));

        // See if we have done something exactly like this already.
        if (! array_key_exists($hash, $this->_memoizedValues)) {
            $this->_memoizedValues[$hash] = $this->handleArgument($argumentValue);
        }

        $idSets = $this->_memoizedValues[$hash];

        // Enforce no matches, if no matches. Doh.
        if (empty($idSets)) {
            $idSets = [[0]];
        }

        $relatedTo = $this->prepareRelatedTo($argumentList['relatedTo'] ?? []);

        if (empty($relatedTo)) {
            $relatedTo = ['and'];
        }

        foreach ($idSets as $i => $idSet) {
            $relatedTo[] = ['element' => $idSet] + ($relationParams[$i] ?? []);
        }

        $argumentList['relatedTo'] = $relatedTo;

        unset($argumentList[$this->argumentName]);

        return $argumentList;
    }

    protected function handleArgument(mixed $argumentValue): mixed
    {
        // Recursively parse nested arguments.
        if (is_array($argumentValue) && Arr::isAssoc($argumentValue)) {
            return $this->argumentManager->prepareArguments($argumentValue);
        }

        if (is_array($argumentValue)) {
            // Entirely possible that this a list of relation arguments.
            foreach ($argumentValue as &$nestedArgumentValue) {
                if (is_array($nestedArgumentValue) && Arr::isAssoc($nestedArgumentValue)) {
                    $nestedArgumentValue = $this->argumentManager->prepareArguments($nestedArgumentValue);
                }
            }
        }

        return $argumentValue;
    }

    /**
     * @param  array<array-key, mixed>  $relatedTo
     * @return array<array-key, mixed>
     */
    protected function prepareRelatedTo(array $relatedTo): array
    {
        // Convert numeric arrays to ['and', ['element' => [...]]]

        if (empty($relatedTo)) {
            return [];
        }

        // If it begins with an "and" or an "or", just drop it, but keep note of it.
        $firstOperand = is_string($relatedTo[0] ?? null) ? mb_strtolower($relatedTo[0]) : null;
        if ($firstOperand === 'or' || $firstOperand === 'and') {
            array_shift($relatedTo);
        }

        if (Arr::isNumeric($relatedTo)) {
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
