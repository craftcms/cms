<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Mcp\CapabilityContainer;
use CraftCms\Cms\Mcp\ChangeWarnings;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeInterface;
use CraftCms\Cms\Mcp\Configuration\ConfigurationTypeRegistry;
use CraftCms\Cms\Mcp\EditionFeatures;
use CraftCms\Cms\Mcp\Enums\ConfigurationOperation;
use CraftCms\Cms\Mcp\Enums\ConfigurationType;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\Mcp\Schema\ConfigurationSchema;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Capability\Discovery\SchemaValidator;
use Mcp\Capability\Registry\ElementReference;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;

/**
 * Manages configuration of every type registered with {@see ConfigurationTypeRegistry}.
 *
 * @since 6.0.0
 */
readonly class Configuration
{
    private const array TypeSchema = [
        'type' => 'string',
        'minLength' => 1,
        'description' => 'Configuration type from configuration_schema, such as sections or fields.',
    ];

    private const array ScopeSchema = [
        'type' => 'object',
        'description' => 'Values that select where records live, such as a store, for types whose configuration_schema has scope.',
        'additionalProperties' => true,
    ];

    private const array IdentifierSchema = [
        'type' => 'object',
        'description' => 'Exactly one lookup key from configuration_schema.',
        'additionalProperties' => true,
    ];

    private const array AttributesSchema = [
        'type' => 'object',
        'description' => 'Values accepted by configuration_schema for this type and operation.',
        'additionalProperties' => true,
    ];

    private const string RevisionNote = 'Pass the revision you last read or wrote as expectedRevision. If the record has changed since, nothing is changed; read it again and redo your change. Without expectedRevision, newer changes can be overwritten.';

    public function __construct(
        private McpActor $actor,
        private GeneralConfig $config,
        private ConfigurationSchema $schemas,
        private SchemaValidator $validator,
        private CapabilityContainer $container,
        private ConfigurationTypeRegistry $types,
        private ChangeWarnings $warnings,
    ) {}

    /** @return array<string, mixed> */
    #[McpTool(
        name: 'configuration_schema',
        description: 'Lists configuration types and available operations, or returns their detailed input schemas and effects. Omit type to discover types; supply type and operation for one schema.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function schema(
        #[Schema(definition: self::TypeSchema)]
        ?string $type = null,
        ?ConfigurationOperation $operation = null,
    ): array {
        $this->authorize();
        $operations = array_values(array_filter(ConfigurationOperation::cases(), fn (ConfigurationOperation $operation): bool => ! $operation->writes() || $this->config->allowAdminChanges));
        $operationsFor = static fn (ConfigurationTypeInterface $type): array => $type instanceof ConfigurationType
            ? array_values(array_filter(
                $operations,
                static fn (ConfigurationOperation $operation): bool => in_array($operation, $type->operations(), true),
            ))
            : $operations;

        if ($type === null) {
            if ($operation !== null) {
                throw new ToolCallException('Provide type when selecting an operation.');
            }

            return ['types' => array_map(function (ConfigurationTypeInterface $type) use ($operationsFor): array {
                $requiredEdition = $this->unavailableEdition($type);

                return $requiredEdition === null ? [
                    'type' => $type->handle(),
                    'operations' => array_map(static fn (ConfigurationOperation $operation): string => $operation->value, $operationsFor($type)),
                ] : [
                    'type' => $type->handle(),
                    'operations' => [],
                    'requiredEdition' => EditionFeatures::name($requiredEdition),
                ];
            }, $this->types->types())];
        }

        $type = $this->type($type);

        if ($operation !== null) {
            $this->authorize($operation->writes());
            $this->authorizeOperation($type, $operation);

            return $this->operationSchema($type, $operation);
        }

        return ['type' => $type->handle(), 'operations' => array_map(fn (ConfigurationOperation $operation): array => $this->operationSchema($type, $operation), $operationsFor($type))];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'configuration_list',
        description: 'Lists configuration records of one type.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function list(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::ScopeSchema)]
        array $scope = [],
    ): array {
        return $this->execute($context, $type, ConfigurationOperation::List, scope: $scope);
    }

    /**
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'configuration_get',
        description: 'Gets a configuration record by its supported identifier. Read configuration_schema for lookup keys.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresAdmin]
    public function get(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::IdentifierSchema)]
        array $identifier,
        #[Schema(definition: self::ScopeSchema)]
        array $scope = [],
    ): array {
        return $this->execute($context, $type, ConfigurationOperation::Get, $identifier, scope: $scope);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'configuration_create',
        description: 'Creates a configuration record. Read configuration_schema for accepted attributes, required values, and defaults.',
    )]
    #[RequiresAdminChanges]
    public function create(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::AttributesSchema)]
        array $attributes,
        #[Schema(definition: self::ScopeSchema)]
        array $scope = [],
    ): array {
        return $this->execute($context, $type, ConfigurationOperation::Create, attributes: $attributes, scope: $scope);
    }

    /**
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'configuration_update',
        description: 'Updates supplied configuration attributes, preserving omitted values. Read current values and configuration_schema first. Put lookup keys in identifier and new values in attributes.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresAdminChanges]
    public function update(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::IdentifierSchema)]
        array $identifier,
        #[Schema(definition: self::AttributesSchema)]
        array $attributes,
        #[Schema(definition: ConfigurationSchema::ExpectedRevision)]
        ?string $expectedRevision = null,
        #[Schema(definition: self::ScopeSchema)]
        array $scope = [],
    ): array {
        return $this->execute($context, $type, ConfigurationOperation::Update, $identifier, $attributes, scope: $scope, expectedRevision: $expectedRevision);
    }

    /**
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'configuration_delete',
        description: 'Deletes configuration using the selected type’s rules and content effects. Read configuration_schema for deletion effects and options. No configuration undo tool is provided. When something will be affected, such as entries moved to the trash or conditions left referring to what’s deleted, nothing is deleted: the result lists the blockers the control panel would show and an acknowledgement. Show the blockers to the user, and delete only if they confirm, passing the acknowledgement.',
        annotations: new ToolAnnotations(destructiveHint: true),
    )]
    #[RequiresAdminChanges]
    public function delete(
        RequestContext $context,
        #[Schema(definition: self::TypeSchema)]
        string $type,
        #[Schema(definition: self::IdentifierSchema)]
        array $identifier,
        #[Schema(type: 'object', additionalProperties: true)]
        array $options = [],
        #[Schema(definition: ConfigurationSchema::ExpectedRevision)]
        ?string $expectedRevision = null,
        #[Schema(definition: self::ScopeSchema)]
        array $scope = [],
        #[Schema(definition: ConfigurationSchema::Acknowledgement)]
        ?string $acknowledgement = null,
    ): array {
        return $this->execute($context, $type, ConfigurationOperation::Delete, $identifier, options: $options, scope: $scope, expectedRevision: $expectedRevision, acknowledgement: $acknowledgement);
    }

    /** @return array<string, mixed> */
    private function operationSchema(ConfigurationTypeInterface $type, ConfigurationOperation $operation): array
    {
        return [
            'type' => $type->handle(),
            'operation' => $operation->value,
            'inputSchema' => $this->schemas->for($type, $operation),
            'notes' => [...$type->notes(), ...match ($operation) {
                ConfigurationOperation::Update => ['Only supplied attributes are updated. Read current values before replacing complete lists or layouts.', self::RevisionNote],
                ConfigurationOperation::Delete => [self::RevisionNote],
                default => [],
            }],
            ...($operation === ConfigurationOperation::Delete ? ['effects' => $type->deletionEffects()] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private function execute(
        RequestContext $context,
        string $handle,
        ConfigurationOperation $operation,
        array $identifier = [],
        array $attributes = [],
        array $options = [],
        array $scope = [],
        ?string $expectedRevision = null,
        ?string $acknowledgement = null,
    ): array {
        $this->authorize($operation->writes());
        $type = $this->type($handle);
        $this->authorizeOperation($type, $operation);
        $values = ['type' => $handle];

        if ($scope !== [] || $type->scopeParameters() !== []) {
            $values['scope'] = (object) $scope;
        }

        if ($operation->needsIdentifier()) {
            $values['identifier'] = (object) $identifier;
        }

        if (in_array($operation, [ConfigurationOperation::Create, ConfigurationOperation::Update], true)) {
            $values['attributes'] = (object) $attributes;
        }

        if ($operation === ConfigurationOperation::Delete) {
            $values['options'] = (object) $options;

            if ($acknowledgement !== null) {
                $values['acknowledgement'] = $acknowledgement;
            }
        }

        if ($expectedRevision !== null) {
            $values['expectedRevision'] = $expectedRevision;
        }

        $errors = $this->validator->validateAgainstJsonSchema($values, $this->schemas->for($type, $operation));

        if ($errors !== []) {
            $messages = array_map(static fn (array $error): string => "{$error['pointer']}: ".rtrim($error['message'], '.'), array_slice($errors, 0, 3));

            throw new ToolCallException("Invalid $handle {$operation->value} input: ".implode('; ', $messages).'. Call configuration_schema for accepted values.');
        }

        if ($expectedRevision === null) {
            return $this->change($context, $type, $operation, $identifier, $attributes, $options, $scope, $acknowledgement);
        } else {
            // Hold the type's lock from this check until the change is saved, so nothing can change the record in between.
            $type->acquireLock();

            try {
                $current = $this->call($context, $type, ConfigurationOperation::Get, $this->schemas->arguments($type, ConfigurationOperation::Get, $identifier, [], [], $scope))[$type->itemKey()];

                if ($this->revision($type, $current) !== $expectedRevision) {
                    throw new ToolCallException("The $handle record has changed since revision $expectedRevision was read, so nothing was changed. Read it again with configuration_get, redo your change on the current values, and pass the new revision.");
                }

                // Compute the response's revision before another writer can change the record.
                return $this->change($context, $type, $operation, $identifier, $attributes, $options, $scope, $acknowledgement, $current);
            } finally {
                $type->releaseLock();
            }
        }
    }

    /**
     * Runs the operation, unless it's a delete with blockers that weren't acknowledged.
     *
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>|null  $current  The record as it was, if it's already been read
     * @return array<string, mixed>
     */
    private function change(
        RequestContext $context,
        ConfigurationTypeInterface $type,
        ConfigurationOperation $operation,
        array $identifier,
        array $attributes,
        array $options,
        array $scope,
        ?string $acknowledgement,
        ?array $current = null,
    ): array {
        // Deletes and layout changes are described from the record as it was
        if ($operation === ConfigurationOperation::Delete || ($operation === ConfigurationOperation::Update && array_intersect_key($type->fieldLayoutElementTypes(), $attributes) !== [])) {
            $current ??= $this->call($context, $type, ConfigurationOperation::Get, $this->schemas->arguments($type, ConfigurationOperation::Get, $identifier, [], [], $scope))[$type->itemKey()];
        }

        if ($operation === ConfigurationOperation::Delete) {
            $blockers = $this->warnings->configurationBlockers($type, $current);
            $expected = $this->warnings->acknowledgement($blockers, [$type->handle(), $current['uid'] ?? $current['id'] ?? $identifier]);

            if ($expected !== null && $acknowledgement !== $expected) {
                return ['type' => $type->handle(), 'deleted' => false, 'blockers' => $blockers, 'acknowledgement' => $expected];
            }
        }

        $warnings = $operation === ConfigurationOperation::Update ? $this->warnings->layoutWarnings($type, $current ?? [], $attributes) : [];
        $result = $this->respond($type, $operation, $this->call($context, $type, $operation, $this->schemas->arguments($type, $operation, $identifier, $attributes, $options, $scope)));

        // Warnings go before the item, so clients that truncate long results still see them
        return $warnings !== [] ? ['type' => $result['type'], 'warnings' => $warnings, ...$result] : $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function respond(ConfigurationTypeInterface $type, ConfigurationOperation $operation, array $result): array
    {
        $handle = $type->handle();

        return match ($operation) {
            ConfigurationOperation::List => ['type' => $handle, 'count' => $result['count'], 'items' => array_map(
                fn (array $item): array => [...$item, 'revision' => $this->revision($type, $item)],
                $result[$type->itemsKey()],
            )],
            ConfigurationOperation::Delete => ['type' => $handle, ...$result],
            default => ['type' => $handle, 'item' => $result[$type->itemKey()], 'revision' => $this->revision($type, $result[$type->itemKey()])],
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function call(RequestContext $context, ConfigurationTypeInterface $type, ConfigurationOperation $operation, array $arguments): array
    {
        $request = new CallToolRequest($type->handle().'.'.$operation->value, $arguments);
        $result = new ReferenceHandler($this->container)->handle(
            new ElementReference([$type->capability(), $operation->value]),
            [...$arguments, '_session' => $context->getSession(), '_request' => $request],
        );
        assert(is_array($result));

        return $result;
    }

    /**
     * An opaque revision of a record: a hash of its complete stored configuration, including nested settings and layouts.
     *
     * @param  array<string, mixed>  $item
     */
    private function revision(ConfigurationTypeInterface $type, array $item): string
    {
        return substr(hash('sha256', ProjectConfigHelper::encodeValueAsString($type->revisionData($item))), 0, 32);
    }

    /**
     * Returns a registered type, if the current Craft edition supports it.
     */
    private function type(string $handle): ConfigurationTypeInterface
    {
        $type = $this->types->find($handle)
            ?? throw new ToolCallException("Unknown configuration type: $handle. Call configuration_schema for available types.");
        $required = $this->unavailableEdition($type);

        if ($required !== null) {
            $required = EditionFeatures::name($required);
            $current = EditionFeatures::name(Edition::get());

            throw new ToolCallException("The $handle configuration type requires $required. This site runs $current.");
        }

        return $type;
    }

    /**
     * Returns the Craft edition a built-in type requires, if the current edition doesn’t support it.
     */
    private function unavailableEdition(ConfigurationTypeInterface $type): ?Edition
    {
        return $type instanceof ConfigurationType && ! $type->available() ? $type->requiredEdition() : null;
    }

    private function authorizeOperation(ConfigurationTypeInterface $type, ConfigurationOperation $operation): void
    {
        if ($type instanceof ConfigurationType && ! in_array($operation, $type->operations(), true)) {
            throw new ToolCallException("The {$type->handle()} configuration type doesn’t support {$operation->value}.");
        }
    }

    private function authorize(bool $write = false): void
    {
        if (! $this->actor->user()->isAdmin()) {
            throw new ToolCallException('Admin access is required for configuration.');
        }

        if ($write && ! $this->config->allowAdminChanges) {
            throw new ToolCallException('Admin changes are disabled.');
        }
    }
}
