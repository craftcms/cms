<?php

declare(strict_types=1);

namespace craft\mcp\serializers;

use Closure;
use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\base\McpOutputFieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\mcp\Authorization;
use craft\mcp\elements\ElementAdapterRegistry;
use craft\mcp\events\ElementSerializing;
use craft\mcp\McpActor;
use craft\mcp\McpOutputContext;
use Illuminate\Support\Arr;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * @since 5.12.0
 */
class ElementSerializer extends \yii\base\Component
{
    public const EVENT_SERIALIZING = 'serializing';

    public const FieldsSchema = [
        'type' => ['array', 'null'],
        'items' => ['type' => 'string'],
        'description' => 'Custom-field handles. [] returns metadata; null returns all non-nested fields. Dot paths, such as "blocks.innerBlocks", also include nested fields of nested elements as summaries ({type, id, status}, plus title and entryType when they have them).',
    ];

    private const MaxNestedElements = 100;

    private const NestedOmit = 'omit';
    private const NestedExpand = 'expand';
    private const NestedSummarize = 'summarize';

    /**
     * Nested elements that can still be serialized within the current top-level element.
     */
    private ?int $remaining = null;

    public function __construct(
        private readonly McpActor $actor,
        array $config = [],
        private ?ElementAdapterRegistry $adapters = null,
    ) {
        parent::__construct($config);
    }

    /**
     * Returns the `fields` argument of a tool whose `fields` parameter defaults to `[]`.
     *
     * The MCP SDK passes a parameter’s default value in place of an explicit `null`, so this checks the request for
     * one, which requests all non-nested fields.
     *
     * @param list<string>|null $fields
     * @return list<string>|null
     * @internal
     */
    public static function fieldsArgument(RequestContext $context, ?array $fields): ?array
    {
        $request = $context->getRequest();
        assert($request instanceof CallToolRequest);

        return array_key_exists('fields', $request->arguments) && $request->arguments['fields'] === null ? null : $fields;
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @param  list<string>|null  $fields
     * @param  Closure(ElementInterface, list<string>, bool): ?array<string, mixed>|null  $serializeNested
     * @param list<string> $nestedPaths
     * @return array<string, mixed>
     */
    public function serialize(
        ElementInterface $element,
        ?array $data = null,
        bool $public = false,
        bool $filterNulls = true,
        ?array $fields = null,
        ?Closure $serializeNested = null,
        array $nestedPaths = [],
    ): array {
        return $this->withBudget(fn (): array => $this->serializeInternal($element, $data, $public, $filterNulls, $fields, $serializeNested, $nestedPaths));
    }

    /**
     * Serializes the nested elements within a value, such as an element type’s native nested field.
     *
     * Elements are summarized as `{type, id, status}` plus their title and entry type, or fully serialized if their element type
     * can’t be fetched through MCP. Elements the user can’t view are omitted.
     *
     * @param list<string> $paths
     * @param Closure(ElementInterface, list<string>, bool): ?array<string, mixed>|null $serializeNested
     */
    public function serializeNestedValue(
        mixed $value,
        array $paths = [],
        bool $public = false,
        ?Closure $serializeNested = null,
    ): mixed {
        $serializeNested ??= $this->defaultNestedSerializer($public);

        return $this->withBudget(fn (): mixed => $this->resolveNested($value, self::NestedSummarize, $paths, $serializeNested));
    }

    /**
     * Returns a summary of an element, with its title and entry type when it has them, so nested elements can be told
     * apart without reading each one.
     *
     * @return array{type: class-string<ElementInterface>, id: int|null, status: string|null, title?: string, entryType?: string}
     */
    public function summarize(ElementInterface $element): array
    {
        return [
            'type' => $element::class,
            'id' => $element->getId(),
            'status' => $element->getStatus(),
            ...Arr::whereNotNull([
                'title' => $element::hasTitles() ? $element->title : null,
                'entryType' => $element instanceof Entry ? $element->getType()->handle : null,
            ]),
        ];
    }

    private function serializeInternal(
        ElementInterface $element,
        ?array $data,
        bool $public,
        bool $filterNulls,
        ?array $fields,
        ?Closure $serializeNested,
        array $nestedPaths,
    ): array {
        if ($data === null && $element instanceof \craft\elements\User) {
            $data = ['type' => $element::class, ...$element->toArray([
                'id', 'uid', 'username', 'email', 'firstName', 'lastName', 'fullName',
                'admin', 'active', 'pending', 'locked', 'suspended', 'status',
                'photoId', 'affiliatedSiteId', 'lastLoginDate', 'dateCreated', 'dateUpdated',
            ])];
        }

        $data ??= ['type' => $element::class, ...$element->toArray($element->attributes())];

        // Public server clients are anonymous, so they don't get control panel URLs
        if ($public) {
            unset($data['cpEditUrl']);
        }

        // MCP clients have no page to resolve a root-relative URL against, such as the URL of an asset in a volume whose
        // URL is `/uploads`
        if (is_string($data['url'] ?? null)) {
            $data['url'] = UrlHelper::absoluteUrl($data['url'], $element->getSite()->getBaseUrl());
        }

        $serializeNested ??= $this->defaultNestedSerializer($public);
        $requested = $fields !== null ? $this->parsePaths($fields) : null;
        $nested = $this->parsePaths($nestedPaths);

        $layout = $element->getFieldLayout();
        // The fields the user can see in the element’s form, as its layout’s conditions allow.
        $customFields = $public ? $layout?->getCustomFields() : $layout?->getVisibleCustomFields($element);

        foreach ($customFields ?? [] as $field) {
            $handle = $field->handle;

            if ($requested !== null && !isset($requested[$handle])) {
                continue;
            }

            $value = $element->getFieldValue($handle);

            // Nested elements are expanded for requested fields, summarized for requested dot paths, and omitted otherwise
            $mode = match (true) {
                $requested !== null => self::NestedExpand,
                isset($nested[$handle]) => self::NestedSummarize,
                default => self::NestedOmit,
            };

            if ($field instanceof McpOutputFieldInterface) {
                $value = $field->getMcpValue($value, $element, new McpOutputContext(
                    public: $public,
                    requested: $mode !== self::NestedOmit,
                ));
            } elseif (!$field instanceof ElementContainerFieldInterface || !$this->isNestedValue($value)) {
                // Container fields like CKEditor can hold nested elements without their value being elements
                $data += [$handle => $field->serializeValue($value, $element)];
                continue;
            }

            if ($mode === self::NestedOmit && $this->isNestedValue($value)) {
                continue;
            }

            $hidden = false;
            $resolved = $this->resolveNested($value, $mode, $requested[$handle] ?? $nested[$handle] ?? [], $serializeNested, $hidden);
            $data += [$handle => $hidden ? null : $resolved];
        }

        // Users’ addresses are a native field, so they’re only included when requested, directly or via a dot path
        $addressPaths = $requested !== null ? ($requested['addresses'] ?? null) : ($nested['addresses'] ?? null);

        if (!$public && $element instanceof \craft\elements\User && $addressPaths !== null && !array_key_exists('addresses', $data)) {
            $data['addresses'] = $this->resolveNested($element->getAddresses(), self::NestedSummarize, $addressPaths, $serializeNested);
        }

        $event = new ElementSerializing([
            'element' => $element,
            'serializedData' => $data,
            'public' => $public,
        ]);

        $this->trigger(self::EVENT_SERIALIZING, $event);

        return $filterNulls ? Arr::whereNotNull($event->serializedData) : $event->serializedData;
    }

    /**
     * Runs a callback with a nested element budget shared by everything it serializes.
     */
    private function withBudget(callable $callback): mixed
    {
        if ($this->remaining !== null) {
            return $callback();
        }

        $this->remaining = self::MaxNestedElements;

        try {
            return $callback();
        } finally {
            $this->remaining = null;
        }
    }

    /**
     * Returns the default callback for serializing a nested element the user can view.
     */
    private function defaultNestedSerializer(bool $public): Closure
    {
        return function (ElementInterface $nested, array $paths = [], bool $summary = false) use ($public): ?array {
            if ($public || !Authorization::allows($this->actor->user(), 'view', $nested)) {
                return null;
            }

            if (!$summary) {
                return $this->serialize($nested, nestedPaths: $paths);
            }

            // A summary partway along a dot path, such as the columns in "sections.columns.blocks", also includes its
            // non-nested fields and the next level, so a whole tree can be read in one call.
            return $paths === [] ? $this->summarize($nested) : $this->serialize($nested, data: $this->summarize($nested), nestedPaths: $paths);
        };
    }

    /**
     * Groups dot paths by their first handle, mapping each handle to its child paths.
     */
    private function parsePaths(array $paths): array
    {
        $parsed = [];

        foreach ($paths as $path) {
            [$handle, $child] = array_pad(explode('.', $path, 2), 2, null);
            $parsed[$handle] ??= [];

            if ($child !== null && $child !== '') {
                $parsed[$handle][] = $child;
            }
        }

        return $parsed;
    }

    /**
     * Returns whether a field value holds nested elements.
     */
    private function isNestedValue(mixed $value): bool
    {
        return $value instanceof ElementInterface ||
            $value instanceof ElementQueryInterface ||
            $value instanceof ElementCollection;
    }

    /**
     * Resolves nested elements within a value, including within arrays.
     *
     * Elements that resolve to `null` (because they aren’t visible) are removed from lists,
     * along with any array within a list that contains one, so nothing reveals where they were.
     */
    private function resolveNested(mixed $value, string $mode, array $paths, Closure $serializeNested, bool &$hidden = false): mixed
    {
        if ($this->isNestedValue($value)) {
            $resolved = $this->nestedValue($value, $mode === self::NestedSummarize, $paths, $serializeNested);
            $hidden = $resolved === null && $value instanceof ElementInterface;

            return $resolved;
        }

        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        // A list of only arrays and elements keeps its visible items; any other array, such as ['marker', $element],
        // is removed along with its hidden elements
        $isCollection = $isList && !array_filter($value, fn (mixed $item): bool => !is_array($item) && !$this->isNestedValue($item));
        $resolved = [];

        foreach ($value as $key => $item) {
            $itemHidden = false;
            $result = null;

            if ($mode === self::NestedOmit && $this->isNestedValue($item)) {
                // Omitted elements are still checked, so hidden ones remove the arrays that contain them too
                $itemHidden = $item instanceof ElementInterface && $serializeNested($item, [], true) === null;

                if (!$itemHidden) {
                    continue;
                }
            } else {
                $result = $this->resolveNested($item, $mode, $paths, $serializeNested, $itemHidden);
            }

            if ($itemHidden) {
                // Drop it from a collection, or mark this array as hidden so its parent list drops it
                if (!$isCollection) {
                    $hidden = true;
                }

                continue;
            }

            $resolved[$key] = $result;
        }

        return $isList ? array_values($resolved) : $resolved;
    }

    /**
     * Serializes nested elements, summarizing those that can be fetched through MCP when requested.
     */
    private function nestedValue(mixed $value, bool $summarize, array $paths, Closure $serializeNested): ?array
    {
        $single = $value instanceof ElementInterface;
        $elements = match (true) {
            $single => [$value],
            $value instanceof ElementQueryInterface => (clone $value)->limit($this->remaining + 1)->all(),
            $value instanceof ElementCollection => $value->take($this->remaining + 1)->all(),
            default => [],
        };

        if (count($elements) > $this->remaining) {
            throw new ToolCallException('Too many nested elements to expand. Query the nested elements separately with pagination.');
        }

        $this->remaining -= count($elements);
        $data = [];

        foreach ($elements as $element) {
            $summary = $summarize && $element instanceof ElementInterface && $this->adapters()->supports($element::class);
            $serialized = $serializeNested($element, $paths, $summary);

            if ($serialized !== null) {
                $data[] = $serialized;
            }
        }

        return $single ? ($data[0] ?? null) : $data;
    }

    private function adapters(): ElementAdapterRegistry
    {
        return $this->adapters ??= Craft::$app->get('mcp')->getElementAdapterRegistry();
    }
}
