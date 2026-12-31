<?php

declare(strict_types=1);

namespace craft\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use Mcp\Server\Exception\ToolCallException;

/**
 * @since 5.12.0
 */
class ElementQueryCriteria
{
    public const DefaultLimit = 100;

    public const MaxLimit = 500;

    public const IntegerOrIntegersSchema = [
        'anyOf' => [
            ['type' => 'integer'],
            ['type' => 'array', 'items' => ['type' => 'integer']],
        ],
    ];

    public const StringOrStringsSchema = [
        'anyOf' => [
            ['type' => 'string'],
            ['type' => 'array', 'items' => ['type' => 'string']],
        ],
    ];

    public const SchemaProperties = [
        'id' => [
            ...self::IntegerOrIntegersSchema,
            'description' => 'Element ID or IDs.',
        ],
        'uid' => [
            ...self::StringOrStringsSchema,
            'description' => 'Element UID or UIDs.',
        ],
        'site' => [
            ...self::StringOrStringsSchema,
            'description' => 'Site handle or handles.',
        ],
        'siteId' => [
            ...self::IntegerOrIntegersSchema,
            'description' => 'Site ID or IDs.',
        ],
        'status' => [
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'array', 'items' => ['type' => 'string']],
                ['type' => 'null'],
            ],
            'description' => 'Element status criteria. Use null to include all statuses.',
        ],
        'search' => [
            'type' => 'string',
            'description' => 'Native Craft element search query.',
        ],
        'trashed' => [
            'type' => ['boolean', 'null'],
            'description' => 'true returns deleted elements, false returns active elements, and null includes both. Use status: null when listing deleted elements.',
        ],
        'relatedTo' => [
            'type' => 'array',
            'items' => [
                'anyOf' => [
                    ['type' => 'integer'],
                    ['type' => 'string'],
                    ['type' => 'array', 'items' => ['type' => ['integer', 'string']]],
                    ['type' => 'object'],
                ],
            ],
            'description' => 'Native Craft relation criteria: element IDs, an optional leading "and" or "or", or objects with element, sourceElement, targetElement, field, and sourceSite keys.',
        ],
        'with' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => 'Eager-loading handles or paths.',
        ],
        'archived' => [
            'type' => 'boolean',
            'description' => 'Whether archived elements may be returned.',
        ],
        'orderBy' => [
            'type' => 'string',
            'description' => 'Native Craft element order expression.',
        ],
        'offset' => [
            'type' => 'integer',
            'minimum' => 0,
            'default' => 0,
            'description' => 'Number of elements to skip.',
        ],
        'limit' => [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => self::MaxLimit,
            'default' => self::DefaultLimit,
            'description' => 'Maximum number of elements to return.',
        ],
    ];

    public const EntrySchemaProperties = [
        'slug' => [...self::StringOrStringsSchema, 'description' => 'Entry slug criteria.'],
        'section' => [...self::StringOrStringsSchema, 'description' => 'Section handle or handles.'],
        'sectionId' => [...self::IntegerOrIntegersSchema, 'description' => 'Section ID or IDs.'],
        'type' => [...self::StringOrStringsSchema, 'description' => 'Entry type handle or handles.'],
        'typeId' => [...self::IntegerOrIntegersSchema, 'description' => 'Entry type ID or IDs.'],
        'authorId' => [...self::IntegerOrIntegersSchema, 'description' => 'Author user ID or IDs.'],
    ];

    public const AssetSchemaProperties = [
        'volume' => [...self::StringOrStringsSchema, 'description' => 'Asset volume handle or handles.'],
        'volumeId' => [...self::IntegerOrIntegersSchema, 'description' => 'Asset volume ID or IDs.'],
        'folderId' => [...self::IntegerOrIntegersSchema, 'description' => 'Asset folder ID or IDs.'],
        'filename' => [...self::StringOrStringsSchema, 'description' => 'Asset filename criteria.'],
        'kind' => [...self::StringOrStringsSchema, 'description' => 'Asset file-kind criteria.'],
    ];

    public const UserSchemaProperties = [
        'group' => [...self::StringOrStringsSchema, 'description' => 'User group handle or handles.'],
        'groupId' => [...self::IntegerOrIntegersSchema, 'description' => 'User group ID or IDs.'],
        'username' => [...self::StringOrStringsSchema, 'description' => 'Username criteria.'],
        'email' => [...self::StringOrStringsSchema, 'description' => 'User email criteria.'],
        'firstName' => ['type' => 'string', 'description' => 'First name criteria.'],
        'lastName' => ['type' => 'string', 'description' => 'Last name criteria.'],
        'fullName' => ['type' => 'string', 'description' => 'Full name criteria.'],
        'admin' => ['type' => 'boolean', 'description' => 'Whether to return admin users.'],
        'hasPhoto' => ['type' => 'boolean', 'description' => 'Whether to return users with a photo.'],
        'lastLoginDate' => ['type' => 'string', 'description' => 'Last login date criteria.'],
    ];

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return list<array{name: string, type: string, description: string}>
     */
    public function describe(array $properties): array
    {
        $description = [];

        foreach ($properties as $name => $schema) {
            $description[] = [
                'name' => $name,
                'type' => $this->type($schema),
                'description' => $schema['description'] ?? '',
            ];
        }

        return $description;
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed> Normalized criteria applied to the query.
     */
    public function apply(ElementQueryInterface $query, array $criteria): array
    {
        $orderBy = $criteria['orderBy'] ?? null;
        $with = $criteria['with'] ?? null;

        // Drop query builder properties such as `select` and `where`, and `on X`/`as X` keys
        $criteria = ComponentHelper::cleanseConfig(ElementHelper::cleanseQueryCriteria($criteria));
        $limit = $this->limit($criteria['limit'] ?? self::DefaultLimit);
        $offset = $this->offset($criteria['offset'] ?? 0);

        // Drop the query’s other properties and setters that aren’t criteria, such as `elementType` and
        // `queryCacheDuration`. Names that are neither, such as `section` and custom field handles, are kept.
        if ($query instanceof ElementQuery) {
            $criteriaAttributes = array_flip($query->criteriaAttributes());
            $criteria = array_filter(
                $criteria,
                fn (int|string $name): bool => isset($criteriaAttributes[$name]) || (
                    !property_exists($query, (string)$name) &&
                    !method_exists($query, "set$name")
                ),
                ARRAY_FILTER_USE_KEY,
            );
        }

        $criteria['limit'] = $limit;
        $criteria['offset'] = $offset;

        if ($orderBy !== null) {
            if (!Db::isSafeOrderBy($orderBy)) {
                throw new ToolCallException('Element query criteria.orderBy must be a comma-separated list of column names, each optionally followed by asc or desc.');
            }

            $criteria['orderBy'] = $orderBy;
        }

        // Eager-loading handles can't contain SQL, but nested criteria could
        if (is_array($with) && array_is_list($with) && array_filter($with, is_string(...)) === $with) {
            $criteria['with'] = $with;
        }

        Craft::configure($query, $criteria);

        return $criteria;
    }

    /**
     * Reads a page and determines continuation before callers filter records by permission.
     *
     * @param  array<string, mixed>  $criteria
     * @return array{elements: array<ElementInterface|array<string, mixed>>, limit: int, offset: int, nextOffset: int|null}
     */
    public function page(ElementQueryInterface $query, array $criteria): array
    {
        $criteria = $this->apply($query, $criteria);
        $limit = $criteria['limit'];
        $offset = $criteria['offset'];
        $elements = $query->limit($limit + 1)->all();

        return [
            'elements' => array_slice($elements, 0, $limit),
            'limit' => $limit,
            'offset' => $offset,
            'nextOffset' => count($elements) > $limit ? $offset + $limit : null,
        ];
    }

    private function limit(mixed $limit): int
    {
        if (!is_int($limit)) {
            throw new ToolCallException('Element query criteria.limit must be an integer.');
        }

        return max(1, min($limit, self::MaxLimit));
    }

    private function offset(mixed $offset): int
    {
        if (!is_int($offset)) {
            throw new ToolCallException('Element query criteria.offset must be an integer.');
        }

        return max(0, $offset);
    }

    /** @param array<string, mixed> $schema */
    private function type(array $schema): string
    {
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            return implode('|', array_map($this->type(...), $schema['anyOf']));
        }

        $type = $schema['type'] ?? 'mixed';

        if (is_array($type)) {
            return implode('|', $type);
        }

        if ($type === 'array' && isset($schema['items']) && is_array($schema['items'])) {
            return $this->type($schema['items']) . '[]';
        }

        return is_string($type) ? $type : 'mixed';
    }
}
