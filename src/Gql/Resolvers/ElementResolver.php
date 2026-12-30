<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers;

use BadMethodCallException;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCollection;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Gql\ArgumentManager;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentFieldInterface;
use CraftCms\Cms\Gql\ElementQueryConditionBuilder;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Fields;
use GraphQL\Type\Definition\ResolveInfo;

/**
 * @since 6.0.0
 */
abstract class ElementResolver extends Resolver
{
    /** @param array<string, mixed> $arguments */
    public static function resolveOne(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $query = self::prepareElementQuery($source, $arguments, $context, $resolveInfo);
        $value = $query instanceof ElementQueryInterface ? $query->one() : $query->first();

        return GqlHelper::applyDirectives($source, $resolveInfo, $value);
    }

    /** @param array<string, mixed> $arguments */
    public static function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $query = self::prepareElementQuery($source, $arguments, $context, $resolveInfo);
        $value = $query instanceof ElementQueryInterface ? $query->all() : $query;

        return GqlHelper::applyDirectives($source, $resolveInfo, $value);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{argumentManager?: ArgumentManager, conditionBuilder?: ElementQueryConditionBuilder}|null  $context
     */
    public static function resolveCount(mixed $source, array $arguments, ?array $context, ResolveInfo $resolveInfo): mixed
    {
        return self::prepareElementQuery($source, $arguments, $context, $resolveInfo)->count();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{argumentManager?: ArgumentManager, conditionBuilder?: ElementQueryConditionBuilder}|null  $context
     * @return ElementQuery<ElementInterface>|ElementCollection<int, ElementInterface>
     */
    protected static function prepareElementQuery(mixed $source, array $arguments, ?array $context, ResolveInfo $resolveInfo): ElementQueryInterface|ElementCollection
    {
        /** @var ArgumentManager $argumentManager */
        $argumentManager = empty($context['argumentManager']) ? new ArgumentManager : $context['argumentManager'];
        $arguments = $argumentManager->prepareArguments($arguments);

        $fieldName = GqlHelper::getFieldNameWithAlias($resolveInfo, $source, $context);

        // Pull out the parsed orderBy before passing arguments to the resolver
        $orderBy = Arr::pull($arguments, 'orderBy');

        // combine `search` and `searchTermOptions` if both are set
        $searchTermOptions = Arr::pull($arguments, 'searchTermOptions');
        if ($searchTermOptions && isset($arguments['search'])) {
            $searchTermOptions['query'] = $arguments['search'];
            $arguments['search'] = $searchTermOptions;
        }

        /** @var ElementQuery<ElementInterface>|ElementCollection<int, ElementInterface> $query */
        $query = static::prepareQuery($source, $arguments, $fieldName);

        // If that's already preloaded, then, uhh, skip the preloading?
        if (! $query instanceof ElementQueryInterface) {
            return $query;
        }

        // Apply parsed orderBy pairs (e.g. [['slug', 'asc'], ['title', 'desc']])
        if (is_array($orderBy)) {
            foreach ($orderBy as [$column, $direction]) {
                $query->orderBy($column, $direction);
            }
        }

        $parentField = null;

        if ($source instanceof ElementInterface) {
            $fieldContext = $source->getFieldContext();
            $field = Fields::getFieldByHandle($fieldName, $fieldContext);

            // This will happen if something is either dynamically added or is inside an block element that didn't support eager-loading
            // and broke the eager-loading chain. In this case Craft has to provide the relevant context so the condition knows where it's at.
            if (($fieldContext !== 'global' && $field instanceof GqlInlineFragmentFieldInterface) || $field instanceof EagerLoadingFieldInterface) {
                $parentField = $field;
            }
        }

        /** @var ElementQueryConditionBuilder $conditionBuilder */
        $conditionBuilder = empty($context['conditionBuilder']) ? new ElementQueryConditionBuilder : $context['conditionBuilder'];
        $conditionBuilder->setResolveInfo($resolveInfo);
        $conditionBuilder->setArgumentManager($argumentManager);

        $conditions = $conditionBuilder->extractQueryConditions($parentField);

        foreach ($conditions as $method => $parameters) {
            if (method_exists($query, $method)) {
                $query = $query->{$method}($parameters);
            }
        }

        // Apply max result config
        $maxGraphqlResults = Cms::config()->gql->maxResults;

        // Reset negative limit to zero
        if ((int) $query->getLimit() < 0) {
            $query->limit(0);
        }

        if ($maxGraphqlResults > 0) {
            $queryLimit = $query->getLimit() === null ? $maxGraphqlResults : min($maxGraphqlResults, $query->getLimit());
            $query->limit($queryLimit);
        }

        return $query;
    }

    /**
     * @param  mixed  $source  The source. Null if top-level field being resolved.
     * @param  array<string, mixed>  $arguments  Arguments to apply to the query.
     * @param  string|null  $fieldName  Field name to resolve on the source, if not a top-level resolution.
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
     * @param  array<string, mixed>  $arguments  Arguments to apply to the query.
     */
    public static function prepareRootQuery(array $arguments): mixed
    {
        return static::prepareQuery(null, $arguments);
    }

    /**
     * Applies arguments to an element query, by calling the param method or setting the custom field each one names.
     *
     * Arguments can only name params, so they can't call query builder or execution methods such as `whereRaw()`,
     * `delete()` or `pluck()`, wherever they came from. They can't set `with` either, whose eager-loading plans take
     * criteria for other queries. Arguments without a value that don't name a param are ignored.
     *
     * @param  array<array-key, mixed>  $arguments
     *
     * @throws GqlException if an argument with a value doesn't name a param
     *
     * @since 6.0.0
     */
    protected static function applyArguments(ElementQueryInterface $query, array $arguments): void
    {
        foreach ($arguments as $key => $value) {
            $key = (string) $key;

            // `with()` is a param, but GraphQL doesn't expose it. Method names are case-insensitive, so `WITH` would
            // call it too.
            if (! $query instanceof ElementQuery || ! $query->isParam($key) || strcasecmp($key, 'with') === 0) {
                if ($value !== null) {
                    throw new GqlException("Illegal argument `{$key}`.");
                }

                continue;
            }

            try {
                $query->{$key}($value);
            } catch (BadMethodCallException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }
    }
}
