<?php

declare(strict_types=1);

namespace craft\mcp\capabilities;

use Craft;
use craft\base\FieldInterface;
use craft\fields\BaseRelationField;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\helpers\Typecast;
use craft\mcp\attributes\RequiresAdmin;
use craft\mcp\attributes\RequiresAdminChanges;
use craft\mcp\schema\ConditionSchema;
use craft\mcp\SensitiveValues;
use craft\services\Fields as FieldService;
use Illuminate\Support\Arr;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpResourceTemplate;
use Mcp\Server\Capability\Attribute\Schema;
use Mcp\Server\Exception\ResourceReadException;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\RequestContext;

/**
 * @since 5.12.0
 */
class Fields
{
    public function __construct(
        private readonly FieldService $fields,
        private readonly SensitiveValues $sensitiveValues,
        private readonly ConditionSchema $conditions,
    ) {
    }

    /** @return array{count: int, fields: list<array<string, mixed>>} */
    #[RequiresAdmin]
    public function list(): array
    {
        $fields = collect($this->fields->getAllFields())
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

        if (!$field) {
            throw new ToolCallException('Field not found.');
        }

        return ['field' => $this->serialize($field)];
    }

    /**
     * @param  string  $type  Registered field class name, such as craft\fields\PlainText.
     * @param  array<string, mixed>  $settings  Type-specific field settings.
     * @return array{field: array<string, mixed>}
     */
    #[RequiresAdminChanges]
    public function create(
        string $type,
        string $name,
        string $handle,
        ?string $instructions = null,
        bool $searchable = true,
        #[Schema(enum: ['none', 'site', 'siteGroup', 'language', 'custom'])]
        string $translationMethod = 'none',
        ?string $translationKeyFormat = null,
        #[Schema(type: 'object', additionalProperties: true)]
        array $settings = [],
    ): array {
        if (!ComponentHelper::validateComponentClass($type, FieldInterface::class) || !$type::isSelectable()) {
            throw new ToolCallException('Field type is invalid or unavailable.');
        }

        $settings = $this->sensitiveValues->restore($settings, []);
        $field = $this->fields->createField([
            'type' => $type,
            'name' => $name,
            'handle' => $handle,
            'instructions' => $instructions,
            'searchable' => $searchable,
            'translationMethod' => $translationMethod,
            'translationKeyFormat' => $translationKeyFormat,
            'settings' => $settings,
        ]);

        $this->validateSources($field, $settings);
        $settings = $this->normalizeSelectionCondition($field, $settings);

        if ($field instanceof BaseRelationField && array_key_exists('selectionCondition', $settings)) {
            $field->setSelectionCondition($settings['selectionCondition']);
        }

        return ['field' => $this->save($field)];
    }

    /**
     * @param  string|null  $currentHandle  Existing field handle.
     * @param  string|null  $name  Field name.
     * @param  string|null  $handle  New field handle.
     * @param  string|null  $instructions  Field instructions.
     * @param  bool  $searchable  Whether the field contributes search keywords.
     * @param  string  $translationMethod  Field translation method.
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
        #[Schema(enum: ['none', 'site', 'siteGroup', 'language', 'custom'])]
        string $translationMethod = 'none',
        ?string $translationKeyFormat = null,
        #[Schema(type: 'object', additionalProperties: true)]
        array $settings = [],
    ): array {
        $field = $this->find($id, $uid, $currentHandle);

        if (!$field) {
            throw new ToolCallException('Field not found.');
        }

        $request = $context->getRequest();
        assert($request instanceof CallToolRequest);

        $attributes = array_intersect_key([
            'name' => $name,
            'handle' => $handle,
            'instructions' => $instructions,
            'searchable' => $searchable,
            'translationMethod' => $translationMethod,
            'translationKeyFormat' => $translationKeyFormat,
        ], $request->arguments);

        if (array_key_exists('settings', $request->arguments)) {
            $settings = $this->sensitiveValues->restore($settings, $field->getSettings());
            $this->validateSources($field, $settings);
            $settings = $this->normalizeSelectionCondition($field, $settings);
            $attributes = [...array_replace($field->getSettings(), $settings), ...$attributes];
        }

        // Settings may contain serialized values, such as enum cases as strings
        Typecast::properties($field::class, $attributes);
        Craft::configure($field, $attributes);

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

        if (!$field) {
            throw new ToolCallException('Field not found.');
        }

        if (!$this->fields->deleteField($field)) {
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
            StringHelper::isUUID($field) => $this->find(uid: $field),
            default => $this->find(handle: $field),
        };

        if (!$resolved) {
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
            $handle !== null => $this->fields->getFieldByHandle($handle),
            default => null,
        };
    }

    /**
     * Rejects relation field sources that the field type doesn’t offer.
     *
     * @param array<string, mixed> $settings
     */
    private function validateSources(FieldInterface $field, array $settings): void
    {
        if (!$field instanceof BaseRelationField) {
            return;
        }

        // The stdio server is long-running, so memoized sources may predate a recent change
        Craft::$app->getElementSources()->refreshSources();
        $valid = ['*', '', ...array_column($field->getSourceOptions(), 'value')];
        $errors = [];

        foreach (['sources', 'source'] as $setting) {
            $value = $settings[$setting] ?? null;

            foreach ((array)$value as $index => $source) {
                if (!in_array($source, $valid, true)) {
                    $path = is_array($value) ? "settings.{$setting}[$index]" : "settings.$setting";
                    $errors[] = "$path: Source “{$source}” doesn’t exist.";
                }
            }
        }

        if ($errors !== []) {
            throw new ToolCallException(implode("\n", $errors));
        }
    }

    /**
     * Normalizes a relation field’s selection condition, rejecting rules Craft would drop.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function normalizeSelectionCondition(FieldInterface $field, array $settings): array
    {
        if (!$field instanceof BaseRelationField || !isset($settings['selectionCondition'])) {
            return $settings;
        }

        $condition = $this->conditions->normalize($this->conditions->forRelationSelection($field), $settings['selectionCondition'], 'settings.selectionCondition');
        $settings['selectionCondition'] = $condition['conditionRules'] ? $condition : null;

        return $settings;
    }

    /** @return array<string, mixed> */
    private function save(FieldInterface $field): array
    {
        if (!$this->fields->saveField($field)) {
            throw new ToolCallException(implode("\n", $field->getErrorSummary(true)) ?: 'Field could not be saved.');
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
