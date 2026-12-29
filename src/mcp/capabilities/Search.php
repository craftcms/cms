<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\mcp\Authorization;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\ElementQueryFactory;
use craft\mcp\ElementResourceLinks;
use craft\mcp\McpActor;
use craft\mcp\serializers\ElementSerializer;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * @since 5.12.0
 */
readonly class Search
{
    private const DefaultLimit = 25;

    private const CriteriaSchema = [
        'type' => 'object',
        'properties' => [
            'site' => ElementQueryCriteria::SchemaProperties['site'],
            'siteId' => ElementQueryCriteria::SchemaProperties['siteId'],
            'status' => ElementQueryCriteria::SchemaProperties['status'],
            'relatedTo' => ElementQueryCriteria::SchemaProperties['relatedTo'],
            'with' => ElementQueryCriteria::SchemaProperties['with'],
            'archived' => ElementQueryCriteria::SchemaProperties['archived'],
            'orderBy' => ElementQueryCriteria::SchemaProperties['orderBy'],
            'offset' => ElementQueryCriteria::SchemaProperties['offset'],
            'limit' => [
                ...ElementQueryCriteria::SchemaProperties['limit'],
                'default' => self::DefaultLimit,
                'description' => 'Maximum results to return per element type.',
            ],
            'section' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Entry section handle or handles.'],
            'volume' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'Asset volume handle or handles.'],
            'folderId' => [...ElementQueryCriteria::IntegerOrIntegersSchema, 'description' => 'Asset folder ID or IDs.'],
            'group' => [...ElementQueryCriteria::StringOrStringsSchema, 'description' => 'User group handle or handles.'],
        ],
        'additionalProperties' => false,
    ];

    public function __construct(
        private ElementQueryFactory $elementQueries,
        private ElementQueryCriteria $elementQueryCriteria,
        private ElementSerializer $elementSerializer,
        private ElementResourceLinks $resourceLinks,
        private McpActor $actor,
    ) {
    }

    /**
     * @param  list<string>  $types  Registered element reference handles or PHP classes; see craft://element-types and info_get. Defaults to all registered types.
     * @param  array<string, mixed>  $criteria  Search criteria applied to each compatible element type.
     * @param  list<string>|null  $fields
     */
    #[McpTool(
        name: 'search_query',
        description: 'Searches across registered Craft CMS element types using Craft search syntax.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function query(
        RequestContext $context,
        string $query,
        #[Schema(items: ['type' => 'string'])]
        array $types = [],
        #[Schema(definition: self::CriteriaSchema)]
        array $criteria = [],
        #[Schema(definition: ElementSerializer::FieldsSchema)]
        ?array $fields = [],
    ): CallToolResult {
        $query = trim($query);

        if ($query === '') {
            throw new ToolCallException('Provide a non-empty search query.');
        }

        $actor = $this->actor->user();
        $fields = ElementSerializer::fieldsArgument($context, $fields);
        $requestedTypes = $types !== [];
        $types = $this->resolveTypes($types ?: $this->elementQueries->registeredTypes());
        $userType = current(array_filter($types, static fn (string $type): bool => is_a($type, User::class, true)));

        if ($userType && !$actor->can('viewUsers')) {
            if ($requestedTypes) {
                throw new ToolCallException('You are not authorized to search users.');
            }

            $types = array_values(array_diff($types, [$userType]));
        }

        if ($types === []) {
            throw new ToolCallException('No authorized element types to search.');
        }

        $results = [];
        $counts = [];
        $pagination = [];
        $typeNames = [];
        $linkedElements = [];

        foreach ($types as $type) {
            $typeName = $type::refHandle() ?? $type;
            $typeNames[] = $typeName;
            $typeCriteria = $this->criteriaForType($type, $criteria);
            $typeCriteria['search'] = $query;
            $typeCriteria['limit'] ??= self::DefaultLimit;
            $typeCriteria['orderBy'] ??= 'score desc';

            $elementQuery = $this->elementQueries->make($type);
            $page = $this->elementQueryCriteria->page($elementQuery, $typeCriteria);
            $pagination[$typeName] = [
                'limit' => $page['limit'],
                'offset' => $page['offset'],
                'nextOffset' => $page['nextOffset'],
            ];

            $elements = array_values(array_filter($page['elements'], static fn ($element): bool => $element instanceof ElementInterface && Authorization::allows($actor, 'view', $element)));

            $counts[$typeName] = count($elements);

            foreach ($elements as $element) {
                $linkedElements[] = $element;
                $results[] = [
                    'elementType' => $typeName,
                    'element' => $this->elementSerializer->serialize($element, fields: $fields),
                ];
            }
        }

        return $this->resourceLinks->result([
            'query' => $query,
            'types' => $typeNames,
            'count' => count($results),
            'counts' => $counts,
            'pagination' => $pagination,
            'results' => $results,
        ], $linkedElements);
    }

    /**
     * @param  list<string>  $types
     * @return list<class-string<ElementInterface>>
     */
    private function resolveTypes(array $types): array
    {
        $resolved = [];

        foreach ($types as $type) {
            $elementType = $this->elementQueries->resolve($type);
            $resolved[$elementType] = $elementType;
        }

        return array_values($resolved);
    }

    /**
     * @param  class-string<ElementInterface>  $type
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    private function criteriaForType(string $type, array $criteria): array
    {
        if (!is_a($type, Entry::class, true)) {
            unset($criteria['section']);
        }

        if (!is_a($type, Asset::class, true)) {
            unset($criteria['volume'], $criteria['folderId']);
        }

        if (!is_a($type, User::class, true)) {
            unset($criteria['group']);
        }

        return $criteria;
    }
}
