<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\base;

use Craft;
use craft\base\EagerLoadingFieldInterface;
use craft\base\ElementInterface;
use craft\base\GqlInlineFragmentFieldInterface;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\errors\GqlException;
use craft\gql\ArgumentManager;
use craft\gql\ElementQueryConditionBuilder;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\Gql as GqlHelper;
use GraphQL\Type\Definition\ResolveInfo;
use ReflectionMethod;
use ReflectionNamedType;
use yii\base\Behavior;
use yii\base\UnknownMethodException;
use yii\db\Query as YiiQuery;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.0
 */
abstract class ElementResolver extends Resolver
{
    /**
     * Resolve an element query to a single result.
     */
    public static function resolveOne(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $query = self::prepareElementQuery($source, $arguments, $context, $resolveInfo);
        $value = $query instanceof ElementQuery ? $query->one() : $query->first();
        return GqlHelper::applyDirectives($source, $resolveInfo, $value);
    }

    public static function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $query = self::prepareElementQuery($source, $arguments, $context, $resolveInfo);
        $value = $query instanceof ElementQuery ? $query->all() : $query;
        return GqlHelper::applyDirectives($source, $resolveInfo, $value);
    }

    /**
     * Resolve an element query to a total count of elements.
     */
    public static function resolveCount(mixed $source, array $arguments, ?array $context, ResolveInfo $resolveInfo): mixed
    {
        $query = self::prepareElementQuery($source, $arguments, $context, $resolveInfo);
        return $query->count();
    }

    /**
     * Prepare an element query for given resolution argument set.
     *
     * @param array<string, mixed> $arguments
     * @return ElementQuery<array-key, ElementInterface>|ElementCollection
     */
    protected static function prepareElementQuery(mixed $source, array $arguments, ?array $context, ResolveInfo $resolveInfo): ElementQuery|ElementCollection
    {
        /** @var ArgumentManager $argumentManager */
        $argumentManager = empty($context['argumentManager']) ? Craft::createObject(['class' => ArgumentManager::class]) : $context['argumentManager'];
        $arguments = $argumentManager->prepareArguments($arguments);

        $fieldName = GqlHelper::getFieldNameWithAlias($resolveInfo, $source, $context);

        // combine `search` and `searchTermOptions` if both are set
        $searchTermOptions = ArrayHelper::remove($arguments, 'searchTermOptions');
        if ($searchTermOptions && isset($arguments['search'])) {
            $searchTermOptions['query'] = $arguments['search'];
            $arguments['search'] = $searchTermOptions;
        }

        /** @var ElementQuery<array-key, ElementInterface> $query */
        $query = static::prepareQuery($source, $arguments, $fieldName);

        // If that's already preloaded, then, uhh, skip the preloading?
        if (!$query instanceof ElementQuery) {
            return $query;
        }

        $parentField = null;

        if ($source instanceof ElementInterface) {
            $fieldContext = $source->getFieldContext();
            $field = Craft::$app->getFields()->getFieldByHandle($fieldName, $fieldContext);

            // This will happen if something is either dynamically added or is inside an block element that didn't support eager-loading
            // and broke the eager-loading chain. In this case Craft has to provide the relevant context so the condition knows where it's at.
            if (($fieldContext !== 'global' && $field instanceof GqlInlineFragmentFieldInterface) || $field instanceof EagerLoadingFieldInterface) {
                $parentField = $field;
            }
        }

        /** @var ElementQueryConditionBuilder $conditionBuilder */
        $conditionBuilder = empty($context['conditionBuilder']) ? Craft::createObject(['class' => ElementQueryConditionBuilder::class]) : $context['conditionBuilder'];
        $conditionBuilder->setResolveInfo($resolveInfo);
        $conditionBuilder->setArgumentManager($argumentManager);

        $conditions = $conditionBuilder->extractQueryConditions($parentField);

        foreach ($conditions as $method => $parameters) {
            if (method_exists($query, $method)) {
                $query = $query->{$method}($parameters);
            }
        }

        // Apply max result config
        $maxGraphqlResults = Craft::$app->getConfig()->getGeneral()->maxGraphqlResults;

        // Reset negative limit to zero
        if ((int)$query->limit < 0) {
            $query->limit(0);
        }

        if ($maxGraphqlResults > 0) {
            $queryLimit = is_null($query->limit) ? $maxGraphqlResults : min($maxGraphqlResults, $query->limit);
            $query->limit($queryLimit);
        }

        return $query;
    }

    /**
     * Prepare an element Query based on the source, arguments and the field name on the source.
     *
     * @param mixed $source The source. Null if top-level field being resolved.
     * @param array $arguments Arguments to apply to the query.
     * @param string|null $fieldName Field name to resolve on the source, if not a top-level resolution.
     */
    abstract protected static function prepareQuery(mixed $source, array $arguments, ?string $fieldName = null): mixed;

    /**
     * Prepares a top-level, schema-scoped element query for this resolver, as if it were the
     * root of a resolver chain.
     *
     * This gives code outside the resolver’s own class hierarchy (e.g. GQL element types
     * resolving `prev`/`next` fields) a public way to get a properly-scoped query, without
     * requiring `prepareQuery()` itself to be public.
     *
     * @param array $arguments Arguments to apply to the query.
     */
    public static function prepareRootQuery(array $arguments): mixed
    {
        return static::prepareQuery(null, $arguments);
    }

    /**
     * Applies arguments to an element query, by calling the param method or setting the custom field each one names.
     *
     * Arguments can only name params, so they can’t call query builder, execution or behavior methods such as
     * `andWhere()`, `count()` or `attachBehaviors()`, and `orderBy` can’t contain raw SQL, wherever the arguments
     * came from. Arguments without a value that don’t name a param are ignored.
     *
     * @param array<array-key,mixed> $arguments
     * @throws GqlException if an argument with a value doesn’t name a param, or `orderBy` isn’t safe
     * @since 5.12.9
     */
    protected static function applyArguments(ElementQueryInterface $query, array $arguments): void
    {
        foreach ($arguments as $key => $value) {
            $param = self::paramName($query, (string)$key);

            if ($param === null) {
                if ($value !== null) {
                    throw new GqlException("Illegal argument `$key`.");
                }
                continue;
            }

            if (
                $param === 'orderBy' &&
                $value !== null &&
                $value !== '' &&
                (
                    !is_string($value) ||
                    (!in_array(strtolower(trim($value)), ['rand()', 'random()'], true) && !Db::isSafeOrderBy($value))
                )
            ) {
                throw new GqlException('Illegal value for `orderBy` argument.');
            }

            try {
                $query->$param($value);
            } catch (UnknownMethodException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Returns the name of the param an argument sets on an element query, or `null` if it doesn’t name one.
     *
     * Names that aren’t methods of the query are passed to its behaviors, such as the custom field behavior.
     * Methods are params if they return the query, which leaves out execution and helper methods such as `ids()`
     * and `render()`, and if Yii’s query class doesn’t declare them, apart from `limit()`, `offset()` and `orderBy()`.
     * An argument passes its param one value, so methods that require more than one aren’t params either.
     * Method names are case-insensitive, so the declared name is returned.
     */
    private static function paramName(ElementQueryInterface $query, string $name): ?string
    {
        if ($name === '' || str_starts_with($name, '__')) {
            return null;
        }

        if (!method_exists($query, $name)) {
            // Behaviors’ own methods, such as `attach()`, aren’t params
            return method_exists(Behavior::class, $name) ? null : $name;
        }

        $method = new ReflectionMethod($query, $name);
        if (!$method->isPublic() || $method->isStatic()) {
            return null;
        }

        // Methods that can’t be called with a single value, such as `EntryQuery::nestedTraitSet()`
        if ($method->getNumberOfRequiredParameters() > 1) {
            return null;
        }

        $name = $method->getName();

        if (method_exists(YiiQuery::class, $name)) {
            return in_array($name, ['limit', 'offset', 'orderBy'], true) ? $name : null;
        }

        // Eager-loading params take criteria for other queries
        if (in_array($name, ['with', 'andWith', 'prepForEagerLoading'], true)) {
            return null;
        }

        $returnType = $method->getReturnType();
        if ($returnType === null) {
            return $name;
        }

        if (!$returnType instanceof ReflectionNamedType) {
            return null;
        }

        $typeName = $returnType->getName();
        if (
            in_array($typeName, ['static', 'self'], true) ||
            (is_a($typeName, ElementQueryInterface::class, true) && $query instanceof $typeName)
        ) {
            return $name;
        }

        return null;
    }
}
