<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Capabilities;

use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Fields as FieldService;
use CraftCms\Cms\Mcp\Attributes\RequiresAdmin;
use CraftCms\Cms\Mcp\Attributes\RequiresAdminChanges;
use CraftCms\Cms\Mcp\Schema\ConditionSchema;
use CraftCms\Cms\Mcp\SensitiveValues;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * @since 6.0.0
 */
readonly class Fields
{
    public function __construct(
        private FieldService $fields,
        private SensitiveValues $sensitiveValues,
        private ConditionSchema $conditions,
    ) {}

    /** @return array{count: int, fields: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $fields = $this->fields
            ->getAllFields()
            ->map($this->serialize(...))
            ->values();

        return [
            'count' => $fields->count(),
            'fields' => $fields->all(),
        ];
    }

    /** @return array{field: array<string, mixed>} */
    #[RequiresAdmin]
    public function get(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $handle = null,
    ): array {
        $field = $this->find($id, $uid, $handle);

        if (! $field) {
            throw new ToolCallException('Field not found.');
        }

        return ['field' => $this->serialize($field)];
    }

    /**
     * @param  string  $type  A field class from component_types_list with kind: field.
     * @param  bool|null  $sensitive  Whether the field holds personal or confidential data, which `craft:db:scrub` removes. Defaults to the field type's default, which is on for Email and Addresses fields.
     * @param  string|null  $exportMask  What exports write in place of a sensitive field's values: `remove` (default), `redact`, `hash` (keyed by the app key), or a value the field type adds, such as `keepRegion` for Addresses.
     * @param  array<string, mixed>  $settings  Settings matching component_types_get for the field type.
     * @return array{field: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function create(
        string $type,
        string $name,
        string $handle,
        ?string $instructions = null,
        bool $searchable = true,
        ?bool $sensitive = null,
        ?string $exportMask = null,
        TranslationMethod $translationMethod = TranslationMethod::None,
        ?string $translationKeyFormat = null,
        #[Schema(type: 'object', additionalProperties: true)]
        array $settings = [],
    ): array {
        if (! ComponentHelper::validateComponentClass($type, FieldInterface::class) || ! $type::isSelectable()) {
            throw new ToolCallException('Field type is invalid or unavailable.');
        }

        $settings = $this->sensitiveValues->restore(ProjectConfigHelper::unpackAssociativeArrays($settings), []);
        // Fields build their selection condition as they're created, so it's set once it's been checked
        $selectionCondition = is_a($type, BaseRelationField::class, true) ? Arr::pull($settings, 'selectionCondition') : null;

        $field = $this->fields->createField([
            'type' => $type,
            'name' => $name,
            'handle' => $handle,
            'instructions' => $instructions,
            'searchable' => $searchable,
            ...($sensitive === null ? [] : ['sensitive' => $sensitive]),
            ...($exportMask === null ? [] : ['exportMask' => $exportMask]),
            'translationMethod' => $translationMethod,
            'translationKeyFormat' => $translationKeyFormat,
            'settings' => $settings,
        ]);

        if ($field instanceof BaseRelationField) {
            $field->setSelectionCondition($this->selectionCondition($field, $selectionCondition));
        }

        return ['field' => $this->save($field)];
    }

    /**
     * @param  string|null  $currentHandle  Existing field handle.
     * @param  string|null  $name  Field name.
     * @param  string|null  $handle  New field handle.
     * @param  string|null  $instructions  Field instructions.
     * @param  bool  $searchable  Whether the field contributes search keywords.
     * @param  bool  $sensitive  Whether the field holds personal or confidential data, which `craft:db:scrub` removes.
     * @param  string  $exportMask  What exports write in place of a sensitive field's values: `remove`, `redact`, `hash` (keyed by the app key), or a value the field type adds, such as `keepRegion` for Addresses.
     * @param  TranslationMethod  $translationMethod  Field translation method.
     * @param  string|null  $translationKeyFormat  Custom translation key format.
     * @param  array<string, mixed>  $settings  Type-specific field settings to update.
     * @return array{field: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function update(
        RequestContext $context,
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $currentHandle = null,
        ?string $name = null,
        ?string $handle = null,
        ?string $instructions = null,
        bool $searchable = true,
        bool $sensitive = false,
        string $exportMask = 'remove',
        TranslationMethod $translationMethod = TranslationMethod::None,
        ?string $translationKeyFormat = null,
        #[Schema(type: 'object', additionalProperties: true)]
        array $settings = [],
    ): array {
        $field = $this->find($id, $uid, $currentHandle);

        if (! $field) {
            throw new ToolCallException('Field not found.');
        }

        $request = $context->getRequest();
        assert($request instanceof CallToolRequest);

        $attributes = array_intersect_key([
            'name' => $name,
            'handle' => $handle,
            'instructions' => $instructions,
            'searchable' => $searchable,
            'sensitive' => $sensitive,
            'exportMask' => $exportMask,
            'translationMethod' => $translationMethod,
            'translationKeyFormat' => $translationKeyFormat,
        ], $request->arguments);

        if (array_key_exists('settings', $request->arguments)) {
            $settings = $this->sensitiveValues->restore(ProjectConfigHelper::unpackAssociativeArrays($settings), $field->getSettings());

            if ($field instanceof BaseRelationField && array_key_exists('selectionCondition', $settings)) {
                $settings['selectionCondition'] = $this->selectionCondition($field, $settings['selectionCondition']);
            }

            $attributes = [...array_replace($field->getSettings(), $settings), ...$attributes];
        }

        Typecast::configure($field, $attributes);

        return ['field' => $this->save($field)];
    }

    /** @return array{deleted: true} */
    #[RequiresAdminChanges]
    public function delete(
        ?int $id = null,
        #[Schema(format: 'uuid')]
        ?string $uid = null,
        ?string $handle = null,
    ): array {
        $field = $this->find($id, $uid, $handle);

        if (! $field) {
            throw new ToolCallException('Field not found.');
        }

        if (! $this->fields->deleteField($field)) {
            throw new ToolCallException('Field could not be deleted.');
        }

        return ['deleted' => true];
    }

    /** @return array{count: int, fields: list<array<string, mixed>>} */
    #[McpResource(
        uri: 'craft://fields',
        name: 'craft-fields',
        title: 'Craft Fields',
        description: 'A JSON list of Craft CMS fields.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resource(): array
    {
        return $this->list();
    }

    /** @return array{field: array<string, mixed>} */
    #[McpResourceTemplate(
        uriTemplate: 'craft://fields/{field}',
        name: 'craft-fields-get',
        title: 'Craft Field',
        description: 'A JSON Craft CMS field record addressed by field ID, UID, or handle.',
        mimeType: 'application/json',
    )]
    #[RequiresAdmin]
    public function resourceByIdentifier(string $field): array
    {
        $resolved = match (true) {
            ctype_digit($field) => $this->find(id: (int) $field),
            Str::isUuid($field) => $this->find(uid: $field),
            default => $this->find(handle: $field),
        };

        if (! $resolved) {
            throw new ResourceReadException('Field not found.');
        }

        return ['field' => $this->serialize($resolved)];
    }

    private function find(?int $id = null, ?string $uid = null, ?string $handle = null): ?FieldInterface
    {
        if (count(Arr::whereNotNull([$id, $uid, $handle])) !== 1) {
            throw new ToolCallException('Provide exactly one of: id, uid, handle.');
        }

        return match (true) {
            $id !== null => $this->fields->getFieldById($id),
            $uid !== null => $this->fields->getFieldByUid($uid),
            $handle !== null => $this->fields->getFieldByHandle($handle, false),
            default => null,
        };
    }

    /**
     * Normalizes a relation field’s selection condition, rejecting rules Craft would drop.
     *
     * @return array<string, mixed>|null
     */
    private function selectionCondition(BaseRelationField $field, mixed $condition): ?array
    {
        if ($condition === null) {
            return null;
        }

        $config = $this->conditions->normalize($this->conditions->forRelationSelection($field), $condition, 'settings.selectionCondition');

        return $this->conditions->hasRules($config) ? $config : null;
    }

    /** @return array<string, mixed> */
    private function save(FieldInterface $field): array
    {
        if (! $this->fields->saveField($field)) {
            throw new ToolCallException(implode("\n", $field->errors()->all()) ?: 'Field could not be saved.');
        }

        return $this->serialize($field);
    }

    /** @return array<string, mixed> */
    private function serialize(FieldInterface $field): array
    {
        $config = $this->fields->createFieldConfig($field);

        if (isset($config['settings'])) {
            $config['settings'] = $this->sensitiveValues->redact(ProjectConfigHelper::unpackAssociativeArrays($config['settings']));
        }

        return [
            'id' => $field->getId(),
            'uid' => $field->uid,
            ...$config,
            'displayName' => $field::displayName(),
            'phpType' => $field::phpType(),
            'dbType' => $field::dbType(),
        ];
    }
}
