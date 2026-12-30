<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Schema;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Json;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\FieldLayout\Contracts\FieldLayoutProviderInterface;
use CraftCms\Cms\FieldLayout\FieldLayout;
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
     * Stands in for a nested element value’s omitted `sortOrder` while the value is normalized.
     * {@see markOmittedSortOrders()}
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

            $key = $this->nestedElementsKey($field);

            // The GraphQL API rejects new Matrix entries when `sortOrder` is omitted, but MCP adds them after the
            // existing ones, so the normalizer gets a placeholder until prepareNestedElementsValue() fills it in.
            if ($key !== null) {
                $value = $this->markOmittedSortOrders($field, $key, $value);
            }

            try {
                $values[$handle] = $this->normalizeGqlValue($field->getContentGqlMutationArgumentType(), $value);
            } catch (UserError $exception) {
                throw new ToolCallException(sprintf('%s: %s', $handle, $exception->getMessage()), previous: $exception);
            }

            if ($key !== null) {
                $values[$handle] = $this->prepareNestedElementsValue($field, $key, $element, $values[$handle], (string) $handle);
            }
        }

        return $this->prepareLinkValues($layout, $element, $values);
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
     * Returns the key a field’s GraphQL input holds its nested elements under, such as `entries` for Matrix, when the
     * input takes them as `sortOrder` plus that key, the delta format {@see prepareNestedElementsValue()} handles.
     */
    private function nestedElementsKey(FieldInterface $field): ?string
    {
        if (! $field instanceof ElementContainerFieldInterface || ! $this->usesInferredSchema($field)) {
            return null;
        }

        // A field whose input type can’t be built gets no safeguards, like {@see fieldSchema()} gives it any value.
        try {
            $definition = $field->getContentGqlMutationArgumentType();
            $type = Type::getNullableType(is_array($definition) ? $definition['type'] : $definition);
            $fields = $type instanceof InputObjectType ? $type->getFields() : [];
        } catch (Throwable) {
            return null;
        }

        $keys = array_values(array_diff(array_keys($fields), ['sortOrder']));

        return isset($fields['sortOrder']) && count($keys) === 1 && Type::getNullableType($fields[$keys[0]]->getType()) instanceof ListOfType
            ? $keys[0]
            : null;
    }

    /**
     * Applies {@see prepareLinkValue()} to the Link fields among an element’s field values, including those in Content
     * Blocks.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function prepareLinkValues(?FieldLayout $layout, ElementInterface $element, array $values): array
    {
        foreach ($values as $handle => $value) {
            $field = $layout?->getFieldByHandle((string) $handle);

            if ($field instanceof Link) {
                $values[$handle] = $this->prepareLinkValue($field, $element, $value);
            } elseif ($field instanceof ContentBlock && is_array($value['fields'] ?? null)) {
                $values[$handle]['fields'] = $this->prepareLinkValues($field->getFieldLayout(), $element->getFieldValue($field->handle), $value['fields']);
            }
        }

        return $values;
    }

    /**
     * Keeps the advanced attributes that a link value leaves out, so that changing a link’s URL or label doesn’t clear
     * attributes such as `target` that were set in the control panel. A string, which Link fields in the “URL only”
     * GraphQL mode take, only changes the URL.
     */
    private function prepareLinkValue(Link $field, ElementInterface $element, mixed $value): mixed
    {
        $current = $element->getFieldValue($field->handle);

        if (! $current instanceof LinkData) {
            return $value;
        }

        if (is_string($value)) {
            $link = $field->normalizeValue($value, $element);

            // serialize() keeps element reference tags, which getValue() renders as URLs
            return $link instanceof LinkData ? Arr::only($link->serialize(), ['type', 'value']) + $current->serialize() : $value;
        }

        return is_array($value) ? $value + Arr::except($current->serialize(), ['type', 'value', 'label']) : $value;
    }

    /**
     * Returns the field layout providers of a field’s nested elements, such as Matrix entry types, by the handles its
     * GraphQL input names them by.
     *
     * @return array<string, FieldLayoutProviderInterface>
     */
    private function layoutProvidersByHandle(ElementContainerFieldInterface $field): array
    {
        $providers = [];

        foreach ($field->getFieldLayoutProviders() as $provider) {
            $handle = $provider->handle ?? null;

            if (is_string($handle)) {
                $providers[$handle] = $provider;
            }
        }

        return $providers;
    }

    /**
     * Sets a placeholder `sortOrder` on a nested element value given without one, such as a Matrix value, and on the
     * nested element values within it, so the GraphQL normalizer accepts their new elements, and
     * {@see prepareNestedElementsValue()} knows it was omitted.
     *
     * @param  string  $key  The key that holds the elements, such as `entries`.
     */
    private function markOmittedSortOrders(FieldInterface $field, string $key, mixed $value): mixed
    {
        if (! is_array($value) || ! $field instanceof ElementContainerFieldInterface) {
            return $value;
        }

        $value['sortOrder'] ??= self::OmittedSortOrder;

        $layoutProviders = $this->layoutProvidersByHandle($field);

        foreach (is_array($value[$key] ?? null) ? $value[$key] : [] as $index => $element) {
            $type = is_array($element) ? array_key_first($element) : null;
            $layout = $type !== null ? ($layoutProviders[$type] ?? null)?->getFieldLayout() : null;

            if (! $layout || ! is_array($element[$type])) {
                continue;
            }

            foreach ($element[$type] as $handle => $nestedValue) {
                $nestedField = $layout->getFieldByHandle((string) $handle);

                if ($nestedField && ($nestedKey = $this->nestedElementsKey($nestedField)) !== null) {
                    $value[$key][$index][$type][$handle] = $this->markOmittedSortOrders($nestedField, $nestedKey, $nestedValue);
                }
            }
        }

        return $value;
    }

    /**
     * Makes a normalized nested element value, such as a Matrix value, add and delete only the elements it names,
     * within nested values too.
     *
     * Fields that take `sortOrder` plus a set of elements keyed by ID, such as Matrix, keep only the elements
     * `sortOrder` lists, default it to the existing elements, and skip IDs that aren’t in the field, so elements left
     * out of it would be deleted, and new elements dropped, without an error. MCP deletes elements only when `delete`
     * lists them, and rejects a `sortOrder` that leaves out existing or new elements. When `sortOrder` is omitted,
     * existing elements are kept in their order, and new elements are added after them, in the order they’re given.
     *
     * @param  string  $key  The key that holds the elements, such as `entries`.
     * @param  ElementInterface|null  $owner  The element that owns the elements, or `null` for a new nested element.
     * @param  string  $path  The field’s path in error messages, such as `blocks[12].innerBlocks`.
     */
    private function prepareNestedElementsValue(FieldInterface $field, string $key, ?ElementInterface $owner, mixed $value, string $path): mixed
    {
        if (! is_array($value) || ! $field instanceof ElementContainerFieldInterface) {
            return $value;
        }

        // The field’s own query for an owner’s elements, without a value, finds the elements it has now.
        $query = $owner?->id ? $field->normalizeValue(null, $owner) : null;
        /** @var array<int, ElementInterface> $existing */
        $existing = $query instanceof ElementQueryInterface
            ? $query->drafts(null)->status(null)->limit(null)->get()->keyBy('id')->all()
            : [];
        $existingIds = array_map(strval(...), array_keys($existing));
        $uidsById = array_map(static fn (ElementInterface $element): string => (string) $element->uid, $existing);

        // Elements can be given by UUID, with or without a `uid:` prefix, so existing ones are resolved to their IDs
        // to check them the same way.
        $idsByUid = array_map(strval(...), array_flip($uidsById));
        $resolve = static fn (mixed $id): string => $idsByUid[Str::chopStart((string) $id, 'uid:')] ?? (string) $id;

        $delete = array_map($resolve, (array) Arr::pull($value, 'delete'));
        $elements = is_array($value[$key] ?? null) ? $value[$key] : [];
        $givenSortOrder = Arr::pull($value, 'sortOrder');
        $givenSortOrder = $givenSortOrder === self::OmittedSortOrder ? null : $givenSortOrder;
        $usesUids = array_any(
            [...array_keys($elements), ...(array) $givenSortOrder],
            static fn (mixed $id): bool => is_string($id) && (str_starts_with($id, 'uid:') || Str::isUuid($id)),
        );

        $elements = array_combine(array_map($resolve, array_keys($elements)), array_values($elements));
        $sortOrder = $givenSortOrder === null ? null : array_values(array_map($resolve, (array) $givenSortOrder));
        $newIds = array_values(array_diff(array_keys($elements), $existingIds));

        $this->assertNone($path, array_diff($delete, $existingIds), "`delete` lists %s, which aren’t $key in this field.");

        if ($sortOrder === null) {
            // The field would read a value without `sortOrder` or elements as a list of elements, and delete them all.
            $sortOrder = array_values([...array_diff($existingIds, $delete), ...$newIds]);
        } else {
            $this->assertNone($path, array_diff($sortOrder, $existingIds, $newIds), "`sortOrder` lists %s, which aren’t $key in this field or new $key in `$key`.");
            $this->assertNone($path, array_diff($newIds, $sortOrder), "Add %s to `sortOrder`, which lists the $key to keep in order, or omit `sortOrder` to add new $key after the existing ones.");
            $this->assertNone($path, array_intersect($sortOrder, $delete), '%s can’t be listed in both `sortOrder` and `delete`.');
            $this->assertNone($path, array_diff($existingIds, $sortOrder, $delete), "`sortOrder` leaves out existing $key %s. Add them to `sortOrder` to keep them, or to `delete` to delete them.");
        }

        $layoutProviders = $this->layoutProvidersByHandle($field);

        foreach ($elements as $id => $element) {
            $nestedOwner = $existing[$id] ?? null;
            $layout = $nestedOwner?->getFieldLayout() ?? ($layoutProviders[$element['type'] ?? null] ?? null)?->getFieldLayout();

            foreach ($element['fields'] ?? [] as $handle => $nestedValue) {
                $nestedField = $layout?->getFieldByHandle((string) $handle);

                if ($nestedField && ($nestedKey = $this->nestedElementsKey($nestedField)) !== null) {
                    $elements[$id]['fields'][$handle] = $this->prepareNestedElementsValue($nestedField, $nestedKey, $nestedOwner, $nestedValue, "{$path}[$id].$handle");
                }
            }

            if ($nestedOwner && is_array($element['fields'] ?? null)) {
                $elements[$id]['fields'] = $this->prepareLinkValues($layout, $nestedOwner, $elements[$id]['fields']);
            }
        }

        // The field reads every identity as a UUID when the first is one, so existing elements go back to their UUIDs
        // when new elements are given by UUID.
        if ($usesUids) {
            $identity = static fn (string $id): string => $uidsById[$id] ?? Str::chopStart($id, 'uid:');
            $elements = array_combine(array_map($identity, array_keys($elements)), array_values($elements));
            $sortOrder = array_map($identity, $sortOrder);
        }

        return [...$value, $key => $elements, 'sortOrder' => $sortOrder];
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
     * Describes the `delete` property that {@see prepareNestedElementsValue()} accepts, within nested fields too.
     *
     * @param  string  $key  The key that holds the elements, such as `entries`.
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function nestedElementsSchema(ElementContainerFieldInterface $field, string $key, array $schema): array
    {
        if (! isset($schema['properties']['sortOrder'])) {
            return $schema;
        }

        $schema['properties']['sortOrder']['description'] = "The $key the field should contain, in order: IDs of existing $key, and the IDs of new $key, or `new:1`, `new:2`, etc. for new $key without an ID, numbered in the order they appear in `$key`. It must list every existing one that isn’t in `delete`. If omitted, existing $key are kept in their order, except those in `delete`, and new $key are added after them, in the order they appear in `$key`.";
        $schema['properties']['delete'] = [
            'type' => ['array', 'null'],
            'items' => $schema['properties']['sortOrder']['items'] ?? new stdClass,
            'description' => "The IDs of existing $key to delete from this field.",
        ];

        $typeSchemas = $schema['properties'][$key]['items']['properties'] ?? [];

        foreach ($this->layoutProvidersByHandle($field) as $typeHandle => $provider) {
            foreach ($provider->getFieldLayout()->getCustomFields() as $nestedField) {
                // A field nested within itself is described as any object, without properties.
                if (
                    $nestedField instanceof ElementContainerFieldInterface &&
                    isset($typeSchemas[$typeHandle]['properties'][$nestedField->handle]) &&
                    ($nestedKey = $this->nestedElementsKey($nestedField)) !== null
                ) {
                    $typeSchemas[$typeHandle]['properties'][$nestedField->handle] = $this->nestedElementsSchema(
                        $nestedField,
                        $nestedKey,
                        $typeSchemas[$typeHandle]['properties'][$nestedField->handle],
                    );
                }
            }
        }

        if ($typeSchemas !== []) {
            $schema['properties'][$key]['items']['properties'] = $typeSchemas;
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

        // Unlike the GraphQL API, MCP deletes nested elements only when they’re listed in `delete`.
        // {@see prepareNestedElementsValue()}
        if ($field instanceof ElementContainerFieldInterface && ($key = $this->nestedElementsKey($field)) !== null) {
            $schema = $this->nestedElementsSchema($field, $key, $schema);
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
