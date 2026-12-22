<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use craft\mcp\attributes\RequiresPermission;
use craft\mcp\ChangeWarnings;
use craft\mcp\ElementLifecycle;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\ElementResourceLinks;
use craft\mcp\elements\ElementAdapter;
use craft\mcp\elements\ElementAdapterRegistry;
use craft\mcp\McpActor;
use craft\mcp\schema\ConfigurationSchema;
use craft\mcp\schema\CustomFieldSchema;
use craft\mcp\serializers\ElementSerializer;
use craft\services\Elements as ElementService;
use craft\services\Users;
use Illuminate\Support\Arr;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * Lists, reads, and manages elements of every type registered with {@see ElementAdapterRegistry}.
 *
 * Tool input schemas stay compact. Each element type's full criteria and attribute schemas are served by
 * `elements_schema` and the `craft://element-types/{type}` resource, and inputs are validated against them.
 *
 * @since 5.12.0
 */
readonly class Elements
{
    private const TypeSchema = [
        'type' => 'string',
        'minLength' => 1,
        'description' => 'Type handle or class from craft://element-types.',
    ];

    private const CriteriaSchema = [
        'type' => 'object',
        'description' => 'Element query criteria, such as {"sectionId": 1, "limit": 20}. Custom fields can be queried by handle. Call elements_schema for the criteria the type supports.',
        'additionalProperties' => true,
    ];

    private const AttributesSchema = [
        'type' => 'object',
        'description' => 'Built-in element attributes. Call elements_schema for the attributes the type accepts.',
        'additionalProperties' => true,
    ];

    private const FieldValuesSchema = [
        'type' => 'object',
        'description' => 'Custom field values keyed by field handle. Values must match the schema from elements_field_schema.',
        'additionalProperties' => true,
    ];

    private const ContextSchema = [
        'type' => 'object',
        'description' => 'For a new element, the values that select its field layout, such as {"sectionId": 1} for entries. Call elements_schema for the context the type accepts.',
        'additionalProperties' => true,
    ];

    public function __construct(
        private McpActor $actor,
        private ElementAdapterRegistry $adapters,
        private CustomFieldSchema $customFieldSchema,
        private ElementService $elements,
        private ElementLifecycle $lifecycle,
        private ElementQueryCriteria $elementQueryCriteria,
        private ElementResourceLinks $resourceLinks,
        private SchemaValidator $schemaValidator,
        private ChangeWarnings $warnings,
        private Users $users,
        private ElementSerializer $elementSerializer,
    ) {
    }

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'elements_schema',
        description: 'Describes an element type for the elements_* tools: the criteria, create and update attributes, field-schema context, and duplication modes it accepts. Also available as the craft://element-types/{type} resource.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    public function schema(
        #[Schema(definition: self::TypeSchema)]
        string $type,
    ): array {
        return $this->adapter($type)->schema();
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @param  list<string>|null  $fields
     */
    #[McpTool(
        name: 'elements_list',
        description: 'Lists elements of one type, such as entries, assets, users, or addresses.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function list(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::CriteriaSchema)]
        array $criteria = [],
        #[Schema(definition: ElementSerializer::FieldsSchema)]
        ?array $fields = [],
    ): CallToolResult {
        $actor = $this->actor->user();
        $adapter = $this->adapter($type);
        $this->assertValid($criteria, $adapter->schema()['criteria'], 'criteria', $type);
        $fields = ElementSerializer::fieldsArgument($context, $fields);

        // List an owner's nested entries in their field order, as the control panel shows them. Entry queries join the
        // owners table only when they're filtered by a nonempty owner.
        if (
            !isset($criteria['orderBy']) &&
            $adapter::elementType() === Entry::class &&
            array_filter(Arr::only($criteria, ['ownerId', 'owner', 'primaryOwnerId', 'primaryOwner']))
        ) {
            $criteria['orderBy'] = 'elements_owners.sortOrder, elements.id';
        }

        $query = $adapter->listQuery($actor);
        $page = $this->elementQueryCriteria->page($query, $criteria);

        $elements = array_values(array_filter($page['elements'], static fn (ElementInterface $element): bool => $adapter->canView($actor, $element)));

        return $this->resourceLinks->result([
            'type' => $type,
            'count' => count($elements),
            'limit' => $page['limit'],
            'offset' => $page['offset'],
            'nextOffset' => $page['nextOffset'],
            'elements' => array_map(static fn (ElementInterface $element): array => $adapter->serialize($element, $fields, summary: true), $elements),
        ], $elements);
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in.
     * @param  list<string>|null  $fields
     * @return array{element: array<string, mixed>}
     */
    #[McpTool(
        name: 'elements_get',
        description: 'Gets an element by ID or UID. For entries, a saved draft’s own ID or UID loads that draft.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function get(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        #[Schema(definition: ElementSerializer::FieldsSchema)]
        ?array $fields = null,
    ): array {
        $adapter = $this->adapter($type);
        $element = $adapter->find($id, $uid, $siteId);

        if (!$element || !$adapter->canView($this->actor->user(), $element)) {
            throw $this->notFound($adapter);
        }

        return ['element' => $adapter->serialize($element, $fields)];
    }

    /**
     * Returns the writable custom-field schema for an existing element, or for a new element described by the context.
     *
     * @param  int|null  $id  Existing element ID.
     * @param  string|null  $uid  Existing element UID.
     * @param  int|null  $siteId  Site ID to load an existing element in.
     * @param  array<string, mixed>  $context
     * @return array{schema: array<string, mixed>}
     */
    #[McpTool(
        name: 'elements_field_schema',
        description: 'Gets the writable custom-field JSON Schema for an existing element or entry draft, or for a new element described by context.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function fieldSchema(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        #[Schema(definition: self::ContextSchema)]
        array $context = [],
    ): array {
        $actor = $this->actor->user();
        $adapter = $this->adapter($type);
        $contextSchema = $adapter->schema()['fieldSchemaContext'] ?? null;

        if ($contextSchema === null && $context !== []) {
            throw new ToolCallException(sprintf('%s do not accept a field-schema context.', ucfirst($adapter::elementType()::pluralLowerDisplayName())));
        }

        if ($contextSchema !== null) {
            $this->assertValid($context, $contextSchema, 'context', $type);
        }

        $element = null;

        if ($id !== null || $uid !== null) {
            $element = $adapter->find($id, $uid, $siteId) ?? throw $this->notFound($adapter);
        }

        return ['schema' => $this->customFieldSchema->forElement($adapter->fieldSchemaElement($element, $context, $actor))];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     * @param  bool  $asUnpublishedDraft  Whether to save the new element as an unpublished draft instead of live content. Supported for entries.
     * @param  string|null  $draftName  Name of the unpublished draft. Requires asUnpublishedDraft.
     * @param  string|null  $draftNotes  Notes for the unpublished draft. Requires asUnpublishedDraft.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'elements_create',
        description: 'Creates an element. Call elements_field_schema to discover custom fields. For entries, set asUnpublishedDraft to create an unpublished draft that is not live until it is applied with drafts_apply. For assets, use assets_create instead.',
    )]
    public function create(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::AttributesSchema)]
        array $attributes = [],
        #[Schema(definition: self::FieldValuesSchema)]
        array $fields = [],
        bool $asUnpublishedDraft = false,
        ?string $draftName = null,
        ?string $draftNotes = null,
    ): array {
        $actor = $this->actor->user();
        $adapter = $this->adapter($type);
        $attributesSchema = $adapter->schema()['createAttributes'] ?? null;

        if ($attributesSchema !== null) {
            $this->assertValid($attributes, $attributesSchema, 'attributes', $type);
        }

        if ($asUnpublishedDraft) {
            return $this->withNestedSummaries($adapter, $adapter->createUnpublishedDraft($attributes, $fields, $actor, $draftName, $draftNotes), $fields);
        }

        if ($draftName !== null || $draftNotes !== null) {
            throw new ToolCallException('draftName and draftNotes require asUnpublishedDraft.');
        }

        return $this->withNestedSummaries($adapter, $adapter->create($attributes, $fields, $actor), $fields);
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in.
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'elements_update',
        description: 'Updates an element. Call elements_field_schema to discover custom fields. For entries, a saved draft’s own ID or UID updates only that draft and leaves its canonical entry unchanged.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    public function update(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        #[Schema(definition: self::AttributesSchema)]
        array $attributes = [],
        #[Schema(definition: self::FieldValuesSchema)]
        array $fields = [],
    ): array {
        $actor = $this->actor->user();
        $adapter = $this->adapter($type);
        $this->assertValid($attributes, $adapter->schema()['updateAttributes'], 'attributes', $type);

        $element = $adapter->find($id, $uid, $siteId) ?? throw $this->notFound($adapter);

        // A draft that shares a nested element can't authorize changing it in a live owner
        if ($element instanceof NestedElementInterface && !$this->elements->canSaveWithOwners($element, $actor)) {
            throw new ToolCallException(sprintf('You are not authorized to save this %s.', $element::lowerDisplayName()));
        }

        return $this->withNestedSummaries($adapter, $adapter->update($element, $attributes, $fields, $actor), $fields);
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'elements_delete',
        description: 'Deletes an element. Soft-deleted elements can be restored with elements_restore unless hardDelete is true. When something will be affected, such as entries that relate to the element or that a user authors, nothing is deleted: the result lists the blockers the control panel would show and an acknowledgement. Show the blockers to the user, and delete only if they confirm, passing the acknowledgement.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    public function delete(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        bool $hardDelete = false,
        #[Schema(description: 'Users only. The ID of the user to transfer the deleted user’s entries to, instead of leaving the entries without them as an author.')]
        ?int $transferContentTo = null,
        #[Schema(description: 'The ID of another element of the same type to replace references to the deleted element with. It resolves every blocker that has replaceable: true, such as the one for elements that relate to the deleted element in their relation and Link fields. It must be an element you can edit, and can’t be combined with hardDelete. The references are replaced in queued jobs.')]
        ?int $replaceRelationsWith = null,
        #[Schema(definition: ConfigurationSchema::Acknowledgement)]
        ?string $acknowledgement = null,
    ): array {
        $adapter = $this->adapter($type);
        $element = $adapter->find($id, $uid, $siteId);

        if (!$element || !$adapter->canDelete($this->actor->user(), $element)) {
            throw $this->notFound($adapter);
        }

        if ($element->getIsDraft()) {
            throw new ToolCallException('Use drafts_delete to delete a draft.');
        }

        // A canonical nested element is part of its primary owner's content, which a draft can't authorize changing
        if (
            $element instanceof NestedElementInterface &&
            $element->getPrimaryOwnerId() &&
            $element->getIsCanonical() &&
            !$this->elements->canSaveCanonical($element, $this->actor->user())
        ) {
            throw $this->notFound($adapter);
        }

        if ($transferContentTo !== null) {
            if (!$element instanceof User) {
                throw new ToolCallException('transferContentTo only applies to users.');
            }

            $inheritor = $this->users->getUserById($transferContentTo);

            if ($inheritor === null || $inheritor->id === $element->id) {
                throw new ToolCallException("transferContentTo: No other user exists with the ID $transferContentTo.");
            }

            $element->inheritorOnDelete = $inheritor;
        }

        $replacement = null;

        if ($replaceRelationsWith !== null) {
            // Hard deletes remove the relations before the queued job could replace them
            if ($hardDelete) {
                throw new ToolCallException('replaceRelationsWith can’t be combined with hardDelete.');
            }

            $replacement = $replaceRelationsWith !== $element->id ? $adapter->find($replaceRelationsWith, null, null) : null;

            if ($replacement === null || !$adapter->canView($this->actor->user(), $replacement)) {
                throw new ToolCallException('replaceRelationsWith: No other ' . $element::lowerDisplayName() . " exists with the ID $replaceRelationsWith.");
            }

            // The control panel only offers replacements the user can edit
            if (!$this->elements->canSave($replacement, $this->actor->user())) {
                throw new ToolCallException('replaceRelationsWith: You can’t edit the ' . $element::lowerDisplayName() . " with the ID $replaceRelationsWith.");
            }
        }

        $blockers = $this->warnings->elementBlockers($element, $hardDelete, $transferContentTo !== null, $replaceRelationsWith !== null);
        $expected = $this->warnings->acknowledgement($blockers, [$element::class, $element->id, $hardDelete]);

        if ($expected !== null && $acknowledgement !== $expected) {
            return ['deleted' => false, 'blockers' => $blockers, 'acknowledgement' => $expected];
        }

        // References are found before the deletion, which removes relations from the relations table when it's permanent
        $replacements = $replacement !== null ? $this->warnings->replacementJobs($element, $hardDelete, $replacement) : [];

        if (!$this->elements->deleteElement($element, $hardDelete)) {
            throw new ToolCallException($element::displayName() . ' could not be deleted.');
        }

        foreach ($replacements as $job) {
            Queue::push($job);
        }

        return ['deleted' => true];
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in. It does not limit restoration.
     * @return array{restored: bool}
     */
    #[McpTool(
        name: 'elements_restore',
        description: 'Restores a deleted element across all supported sites. Returns restored: false without changes if it is already active. List deleted elements with criteria {"trashed": true, "status": null}.',
        annotations: new ToolAnnotations(destructiveHint: true, idempotentHint: true),
    )]
    public function restore(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
    ): array {
        $adapter = $this->adapter($type);
        $element = $this->lifecycle->find($adapter::elementType(), $id, $uid, $siteId, includeTrashed: true, ability: 'save');

        return $this->lifecycle->restore($element);
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in.
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     * @return array{valid: bool, scenario: string, errors: array<string, list<string>>}
     */
    #[McpTool(
        name: 'elements_validate',
        description: 'Validates an existing element or saved draft under live rules, optionally applying proposed attributes and fields in memory. Does not save. A valid result does not guarantee a later update succeeds.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function validate(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        #[Schema(definition: self::AttributesSchema)]
        array $attributes = [],
        #[Schema(definition: self::FieldValuesSchema)]
        array $fields = [],
    ): array {
        $adapter = $this->adapter($type);
        $this->assertValid($attributes, $adapter->schema()['updateAttributes'], 'attributes', $type);

        $element = $this->lifecycle->find($adapter::elementType(), $id, $uid, $siteId);

        if ($attributes !== [] || $fields !== []) {
            $adapter->prepareValidation($element, $attributes, $fields, $this->actor->user());
        }

        return $this->lifecycle->validate($element);
    }

    /**
     * @param  int|null  $siteId  Site ID to load the element in.
     * @param  string|null  $mode  Duplication mode. Call elements_schema for the modes the type supports.
     * @return array{element: array<string, mixed>}
     */
    #[McpTool(
        name: 'elements_duplicate',
        description: 'Duplicates an element as independent content, for types that support it. Call elements_schema for the type’s duplication modes.',
    )]
    public function duplicate(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
        ?string $mode = null,
    ): array {
        $adapter = $this->adapter($type);
        $element = $this->lifecycle->find($adapter::elementType(), $id, $uid, $siteId);

        return ['element' => $adapter->serialize($adapter->duplicate($element, $mode))];
    }

    /**
     * Creates a preview token like the control panel’s Share button does, for the element’s preview targets.
     *
     * @param  int|null  $siteId  Site ID to preview the element in.
     * @return array{targets: list<array{label: string, url: string}>, expires_at: string}
     */
    #[McpTool(
        name: 'elements_preview_url',
        description: 'Gets URLs that show an element as it is saved, like the control panel’s Share button, even if it’s disabled, scheduled, or in a disabled site. For entries, pass a saved draft’s or unpublished draft’s own ID or UID to preview the draft. Returns a URL for each of the element’s preview targets, starting with its own page. Anyone with a URL can view the element without signing in until expires_at, so only share it with people who should see the content.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function previewUrl(
        #[Schema(definition: self::TypeSchema)]
        string $type,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?int $siteId = null,
    ): array {
        $adapter = $this->adapter($type);
        // Unlike adapters’ find(), this finds disabled elements of types without drafts too
        $element = $this->lifecycle->find($adapter::elementType(), $id, $uid, $siteId);

        if (!$adapter->canView($this->actor->user(), $element)) {
            throw $this->notFound($adapter);
        }

        $targets = $element->getPreviewTargets();

        if ($targets === []) {
            throw new ToolCallException(sprintf('This %s has no URL to preview.', $element::lowerDisplayName()));
        }

        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $duration = $generalConfig->previewTokenDuration ?? $generalConfig->defaultTokenDuration;
        $token = Craft::$app->getTokens()->createPreviewToken([
            'preview/preview', [
                'elementType' => $element::class,
                'canonicalId' => $element->getCanonicalId(),
                'siteId' => $element->siteId,
                'draftId' => $element->draftId,
            ],
        ]);

        if ($token === false) {
            throw new ToolCallException('Could not create a preview token.');
        }

        $params = [$generalConfig->tokenParam => $token];

        // Like element editors, let the URLs reach a disabled site, or the front end while the system is offline
        if (!Craft::$app->getIsLive() || !$element->getSite()->enabled) {
            $params[$generalConfig->siteToken] = Craft::$app->getSecurity()->hashData(sprintf('%s:%s', $element->siteId, time()));
            $duration = min($duration, $generalConfig->defaultTokenDuration);
        }

        return [
            'targets' => array_map(static fn (array $target): array => [
                'label' => $target['label'],
                'url' => UrlHelper::urlWithParams($target['url'], $params),
            ], $targets),
            'expires_at' => DateTimeHelper::toIso8601(DateTimeHelper::currentUTCDateTime()->modify("+$duration seconds")),
        ];
    }

    /** @return array{count: int, types: list<array{type: string, name: string, elementType: string, schema: string}>} */
    #[McpResource(
        uri: 'craft://element-types',
        name: 'craft-element-types',
        title: 'Craft Element Types',
        description: 'A JSON list of the element types the elements_* tools support.',
        mimeType: 'application/json',
    )]
    #[RequiresPermission('accessCp')]
    public function typesResource(): array
    {
        $types = array_map(function (string $handle): array {
            $schema = $this->adapter($handle)->schema();

            return [
                'type' => $schema['type'],
                'name' => $schema['name'],
                'elementType' => $schema['elementType'],
                'schema' => "craft://element-types/{$handle}",
            ];
        }, $this->adapters->handles());

        return ['count' => count($types), 'types' => $types];
    }

    /** @return array<string, mixed> */
    #[McpResourceTemplate(
        uriTemplate: 'craft://element-types/{type}',
        name: 'craft-element-types-get',
        title: 'Craft Element Type',
        description: 'A JSON description of the criteria, attributes, field-schema context, and duplication modes an element type accepts in the elements_* tools.',
        mimeType: 'application/json',
    )]
    #[RequiresPermission('accessCp')]
    public function typeResource(string $type): array
    {
        $adapter = $this->adapters->find($type);

        if ($adapter === null) {
            throw new ResourceReadException(sprintf(
                'Unsupported element type [%s]. Supported types: %s.',
                $type,
                implode(', ', $this->adapters->handles()),
            ));
        }

        return $adapter->schema();
    }

    /**
     * Adds summaries of the nested elements in the fields that were saved to a save result, so clients get the IDs of
     * new nested elements, and of the copies a draft makes of the ones it changes, without reading the element again.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function withNestedSummaries(ElementAdapter $adapter, array $result, array $fields): array
    {
        $id = $result['element']['id'] ?? null;

        if ($fields === [] || !is_int($id)) {
            return $result;
        }

        $element = $adapter->find($id, null, $result['element']['siteId'] ?? null);

        if (!$element) {
            return $result;
        }

        $handles = array_map(strval(...), array_keys($fields));

        try {
            $serialized = $this->elementSerializer->serialize($element, data: [], nestedPaths: $handles);
        } catch (ToolCallException) {
            // Too many nested elements to summarize; the changes are saved, and clients can query them with pagination.
            return $result;
        }

        $result['element'] += Arr::only($serialized, $handles);

        return $result;
    }

    private function adapter(string $type): ElementAdapter
    {
        return $this->adapters->find($type) ?? throw new ToolCallException(sprintf(
            'Unsupported element type [%s]. Supported types: %s.',
            $type,
            implode(', ', $this->adapters->handles()),
        ));
    }

    private function notFound(ElementAdapter $adapter): ToolCallException
    {
        return new ToolCallException($adapter::elementType()::displayName() . ' not found.');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $schema
     */
    private function assertValid(array $values, array $schema, string $parameter, string $type): void
    {
        // An empty array would be validated as a list, not an object
        $errors = $this->schemaValidator->validateAgainstJsonSchema($values ?: (object) [], $schema);

        if ($errors === []) {
            return;
        }

        $messages = array_map(
            static fn (array $error): string => (in_array($error['pointer'], ['', '/'], true) ? '' : "{$error['pointer']}: ") . $error['message'],
            array_slice($errors, 0, 3),
        );

        throw new ToolCallException(sprintf(
            'Invalid %s for %s: %s. Call elements_schema for the accepted %s.',
            $parameter,
            $type,
            implode('; ', $messages),
            $parameter,
        ));
    }
}
