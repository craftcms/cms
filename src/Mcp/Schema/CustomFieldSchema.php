<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Schema;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Json;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Gql\GqlInputSchema;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Str;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\NonNull;
use GraphQL\Type\Definition\Type;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Exception\ToolCallException;
use stdClass;
use Throwable;

/**
 * @since 6.0.0
 */
readonly class CustomFieldSchema
{
    /**
     * Stands in for a Matrix value’s omitted `sortOrder` while the value is normalized. {@see markOmittedSortOrders()}
     */
    private const string OmittedSortOrder = '__omitted__';

    public function __construct(
        private SchemaValidator $schemaValidator,
    ) {}

    /** @return array<string, mixed> */
    public function forElement(ElementInterface $element): array
    {
        $layout = $element->getFieldLayout();

        if (! $layout) {
            return $this->objectSchema([]);
        }

        $properties = [];
        $required = [];
        // The fields the user can see and edit in the element’s form, as its layout’s conditions allow.
        foreach ($layout->getEditableCustomFieldElements($element) as $layoutField) {
            $field = $layoutField->getField();
            $handle = $field->handle;

            if (! $handle) {
                continue;
            }

            $properties[$handle] = $this->fieldSchema($field, $layoutField->required);

            if ($layoutField->required) {
                $required[] = $handle;
            }
        }

        return $this->objectSchema($properties, $required);
    }

    /**
     * Validates custom field values against the schema {@see forElement()} describes, and converts them into the
     * format the fields accept.
     *
     * Schemas inferred from a field's GraphQL mutation argument type describe GraphQL input, such as Matrix entries
     * keyed by entry type handle, so their values go through the same normalizers the GraphQL API applies.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     *
     * @throws ToolCallException if the values don’t match the schema.
     */
    public function prepareValues(ElementInterface $element, array $values): array
    {
        if ($values === []) {
            return $values;
        }

        $this->assertValid($element, $values);
        $layout = $element->getFieldLayout();

        if (! $layout) {
            return $values;
        }

        foreach ($values as $handle => $value) {
            $field = $layout->getFieldByHandle((string) $handle);

            if (! $field) {
                continue;
            }

            if (! $this->usesInferredSchema($field)) {
                // Date and time schemas accept any string, so a value those fields can’t parse is rejected rather than
                // clearing the field. Other fields can read a value as empty on purpose, such as a blank option.
                if (($field instanceof Date || $field instanceof Time) && $value !== null && $value !== '' && $field->normalizeValue($value, $element) === null) {
                    throw new ToolCallException(sprintf('%s: The value couldn’t be parsed.', $handle));
                }

                continue;
            }

            // The GraphQL API rejects new Matrix entries when `sortOrder` is omitted, but MCP adds them after the
            // existing ones, so the normalizer gets a placeholder until prepareMatrixValue() fills it in.
            if ($field instanceof Matrix) {
                $value = $this->markOmittedSortOrders($field, $value);
            }

            try {
                $values[$handle] = $this->normalizeGqlValue($field->getContentGqlMutationArgumentType(), $value);
            } catch (UserError $exception) {
                throw new ToolCallException(sprintf('%s: %s', $handle, $exception->getMessage()), previous: $exception);
            }

            if ($field instanceof Matrix) {
                $values[$handle] = $this->prepareMatrixValue($field, $element, $values[$handle], (string) $handle);
            }
        }

        return $values;
    }

    /**
     * Required fields aren’t enforced, so values can update some fields; saving the element validates the rest.
     *
     * @param  array<string, mixed>  $values
     */
    private function assertValid(ElementInterface $element, array $values): void
    {
        $schema = Arr::except($this->forElement($element), 'required');
        $errors = $this->schemaValidator->validateAgainstJsonSchema($this->validationData($values, $schema), $schema);

        if ($errors === []) {
            return;
        }

        $messages = array_map(
            static fn (array $error): string => (in_array($error['pointer'], ['', '/'], true) ? '' : "{$error['pointer']}: ").rtrim($error['message'], '.'),
            array_slice($errors, 0, 3),
        );

        throw new ToolCallException(sprintf(
            'Invalid fields: %s. Call elements_field_schema for the accepted fields.',
            implode('; ', $messages),
        ));
    }

    /**
     * Converts associative and empty arrays the schema describes as objects into objects, as JSON decoding loses the
     * distinction between `{}` and `[]`.
     *
     * @param  array<string, mixed>  $schema
     */
    private function validationData(mixed $value, array $schema): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value) && ($value !== [] || ! in_array('object', (array) ($schema['type'] ?? []), true))) {
            return array_map(fn (mixed $item): mixed => $this->validationData($item, (array) ($schema['items'] ?? [])), $value);
        }

        $object = new stdClass;

        foreach ($value as $key => $item) {
            $object->{$key} = $this->validationData($item, (array) ($schema['properties'][$key] ?? []));
        }

        return $object;
    }

    /**
     * Sets a placeholder `sortOrder` on a Matrix value given without one, and on the Matrix values nested within it, so
     * the GraphQL normalizer accepts their new entries, and {@see prepareMatrixValue()} knows it was omitted.
     */
    private function markOmittedSortOrders(Matrix $field, mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value['sortOrder'] ??= self::OmittedSortOrder;

        $entryTypes = Arr::keyBy($field->getEntryTypes(), 'handle');

        foreach (is_array($value['entries'] ?? null) ? $value['entries'] : [] as $index => $entry) {
            $type = is_array($entry) ? array_key_first($entry) : null;
            $layout = $type !== null ? ($entryTypes[$type] ?? null)?->getFieldLayout() : null;

            if (! $layout || ! is_array($entry[$type])) {
                continue;
            }

            foreach ($entry[$type] as $handle => $nestedValue) {
                $nestedField = $layout->getFieldByHandle((string) $handle);

                if ($nestedField instanceof Matrix) {
                    $value['entries'][$index][$type][$handle] = $this->markOmittedSortOrders($nestedField, $nestedValue);
                }
            }
        }

        return $value;
    }

    /**
     * Makes a normalized Matrix value add and delete only the entries it names, within nested Matrix values too.
     *
     * Matrix fields keep only the entries `sortOrder` lists, default it to the existing entries, and skip IDs that
     * aren’t in the field, so entries left out of it would be deleted, and new entries dropped, without an error. MCP
     * deletes entries only when `delete` lists them, and rejects a `sortOrder` that leaves out existing or new
     * entries. When `sortOrder` is omitted, existing entries are kept in their order, and new entries are added after
     * them, in the order they appear in `entries`.
     *
     * @param  ElementInterface|null  $owner  The element that owns the entries, or `null` for a new nested entry.
     * @param  string  $path  The field’s path in error messages, such as `blocks[12].innerBlocks`.
     */
    private function prepareMatrixValue(Matrix $field, ?ElementInterface $owner, mixed $value, string $path): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        /** @var array<int, Entry> $existing */
        $existing = $owner?->id
            ? Entry::find()->fieldId($field->id)->owner($owner)->drafts(null)->status(null)->get()->keyBy('id')->all()
            : [];
        $existingIds = array_map(strval(...), array_keys($existing));
        $uidsById = array_map(static fn (Entry $entry): string => (string) $entry->uid, $existing);

        // Entries can be given by UUID, with or without a `uid:` prefix, so existing ones are resolved to their IDs to
        // check them the same way.
        $idsByUid = array_map(strval(...), array_flip($uidsById));
        $resolve = static fn (mixed $key): string => $idsByUid[Str::chopStart((string) $key, 'uid:')] ?? (string) $key;

        $delete = array_map($resolve, (array) Arr::pull($value, 'delete'));
        $entries = is_array($value['entries'] ?? null) ? $value['entries'] : [];
        $givenSortOrder = Arr::pull($value, 'sortOrder');
        $givenSortOrder = $givenSortOrder === self::OmittedSortOrder ? null : $givenSortOrder;
        $usesUids = array_any(
            [...array_keys($entries), ...(array) $givenSortOrder],
            static fn (mixed $key): bool => is_string($key) && (str_starts_with($key, 'uid:') || Str::isUuid($key)),
        );

        $entries = array_combine(array_map($resolve, array_keys($entries)), array_values($entries));
        $sortOrder = $givenSortOrder === null ? null : array_values(array_map($resolve, (array) $givenSortOrder));
        $newIds = array_values(array_diff(array_keys($entries), $existingIds));

        $this->assertNone($path, array_diff($delete, $existingIds), '`delete` lists %s, which aren’t entries in this field.');

        if ($sortOrder === null) {
            // The field would read a value without `sortOrder` or `entries` as a list of entries, and delete them all.
            $sortOrder = array_values([...array_diff($existingIds, $delete), ...$newIds]);
        } else {
            $this->assertNone($path, array_diff($sortOrder, $existingIds, $newIds), '`sortOrder` lists %s, which aren’t entries in this field or new entries in `entries`.');
            $this->assertNone($path, array_diff($newIds, $sortOrder), 'Add %s to `sortOrder`, which lists the entries to keep in order, or omit `sortOrder` to add new entries after the existing ones.');
            $this->assertNone($path, array_intersect($sortOrder, $delete), '%s can’t be listed in both `sortOrder` and `delete`.');
            $this->assertNone($path, array_diff($existingIds, $sortOrder, $delete), '`sortOrder` leaves out existing entries %s. Add them to `sortOrder` to keep them, or to `delete` to delete them.');
        }

        $entryTypes = Arr::keyBy($field->getEntryTypes(), 'handle');

        foreach ($entries as $key => $entry) {
            $nestedOwner = $existing[$key] ?? null;
            $layout = $nestedOwner?->getFieldLayout() ?? ($entryTypes[$entry['type'] ?? null] ?? null)?->getFieldLayout();

            foreach ($entry['fields'] ?? [] as $handle => $nestedValue) {
                $nestedField = $layout?->getFieldByHandle((string) $handle);

                if ($nestedField instanceof Matrix) {
                    $entries[$key]['fields'][$handle] = $this->prepareMatrixValue($nestedField, $nestedOwner, $nestedValue, "{$path}[$key].$handle");
                }
            }
        }

        // The field reads every identity as a UUID when the first is one, so existing entries go back to their UUIDs
        // when new entries are given by UUID.
        if ($usesUids) {
            $identity = static fn (string $key): string => $uidsById[$key] ?? Str::chopStart($key, 'uid:');
            $entries = array_combine(array_map($identity, array_keys($entries)), array_values($entries));
            $sortOrder = array_map($identity, $sortOrder);
        }

        return [...$value, 'entries' => $entries, 'sortOrder' => $sortOrder];
    }

    /**
     * @param  array<array-key, string>  $ids
     *
     * @throws ToolCallException if any IDs are given.
     */
    private function assertNone(string $path, array $ids, string $message): void
    {
        if ($ids !== []) {
            throw new ToolCallException(sprintf("%s: $message", $path, implode(', ', $ids)));
        }
    }

    /**
     * Describes the `delete` property that {@see prepareMatrixValue()} accepts, within nested Matrix fields too.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function matrixSchema(Matrix $field, array $schema): array
    {
        if (! isset($schema['properties']['sortOrder'])) {
            return $schema;
        }

        $schema['properties']['sortOrder']['description'] = 'The entries the field should contain, in order: IDs of existing entries, and the IDs of new entries, or `new:1`, `new:2`, etc. for new entries without an ID, numbered in the order they appear in `entries`. It must list every existing entry that isn’t in `delete`. If omitted, existing entries are kept in their order, except those in `delete`, and new entries are added after them, in the order they appear in `entries`.';
        $schema['properties']['delete'] = [
            'type' => ['array', 'null'],
            'items' => $schema['properties']['sortOrder']['items'] ?? new stdClass,
            'description' => 'The IDs of existing entries to delete from this field.',
        ];

        $entryTypeSchemas = $schema['properties']['entries']['items']['properties'] ?? [];

        foreach ($field->getEntryTypes() as $entryType) {
            foreach ($entryType->getFieldLayout()->getCustomFields() as $nestedField) {
                // A field nested within itself is described as any object, without properties.
                if ($nestedField instanceof Matrix && isset($entryTypeSchemas[$entryType->handle]['properties'][$nestedField->handle])) {
                    $entryTypeSchemas[$entryType->handle]['properties'][$nestedField->handle] = $this->matrixSchema(
                        $nestedField,
                        $entryTypeSchemas[$entryType->handle]['properties'][$nestedField->handle],
                    );
                }
            }
        }

        if ($entryTypeSchemas !== []) {
            $schema['properties']['entries']['items']['properties'] = $entryTypeSchemas;
        }

        return $schema;
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function objectSchema(array $properties, array $required = []): array
    {
        return array_filter([
            'type' => 'object',
            'description' => 'Custom field values keyed by field handle.',
            'properties' => $properties ?: null,
            'required' => $required ?: null,
            'additionalProperties' => false,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    private function fieldSchema(FieldInterface $field, bool $required): array
    {
        // A field whose schema can’t be built accepts anything, rather than breaking the element’s schema.
        try {
            $schema = match (true) {
                $field instanceof InputSchemaFieldInterface => $field->getInputSchema(),
                $field instanceof Json => [],
                default => GqlInputSchema::fromType($field->getContentGqlMutationArgumentType()),
            };
        } catch (Throwable) {
            $schema = [];
        }

        // Unlike the GraphQL API, MCP deletes entries only when they’re listed in `delete`. {@see prepareMatrixValue()}
        if ($field instanceof Matrix) {
            $schema = $this->matrixSchema($field, $schema);
        }

        $schema = $required ? GqlInputSchema::withoutNull($schema) : GqlInputSchema::withNull($schema);
        $schema['title'] = $field->name;

        // The instructions are added to the schema’s own description, which can say what format a value takes.
        if ($field->instructions !== null && $field->instructions !== '') {
            $schema['description'] = isset($schema['description']) && $schema['description'] !== ''
                ? "{$schema['description']}\n\n{$field->instructions}"
                : $field->instructions;
        }

        return array_filter($schema, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function usesInferredSchema(FieldInterface $field): bool
    {
        return ! $field instanceof InputSchemaFieldInterface && ! $field instanceof Json;
    }

    /**
     * Applies the `normalizeValue` callbacks of a GraphQL input type and the input types and fields nested within it.
     *
     * @param  Type|array<string, mixed>  $definition
     */
    private function normalizeGqlValue(Type|array $definition, mixed $value): mixed
    {
        $type = is_array($definition) ? $definition['type'] : $definition;
        $normalizer = is_array($definition) ? $definition['normalizeValue'] ?? null : null;

        if ($type instanceof NonNull) {
            $value = $this->normalizeGqlValue($type->getWrappedType(), $value);
        } elseif ($type instanceof ListOfType && is_array($value)) {
            $value = array_map(fn (mixed $item): mixed => $this->normalizeGqlValue($type->getWrappedType(), $item), $value);
        } elseif ($type instanceof InputObjectType && is_array($value)) {
            foreach ($value as $name => $fieldValue) {
                if ($type->hasField((string) $name)) {
                    $field = $type->getField((string) $name);
                    // Field definitions can have their own `normalizeValue` callbacks, such as Time fields'.
                    $value[$name] = $this->normalizeGqlValue(['type' => $field->getType()] + $field->config, $fieldValue);
                }
            }

            $normalizer = $type->config['normalizeValue'] ?? null;
        }

        return is_callable($normalizer) ? $normalizer($value) : $value;
    }
}
