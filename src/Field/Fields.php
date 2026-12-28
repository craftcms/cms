<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Component\Contracts\Iconic;
use CraftCms\Cms\Component\Exceptions\MissingComponentException;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Database\Expressions\FixedOrderExpression;
use CraftCms\Cms\Database\Expressions\JsonExtract;
use CraftCms\Cms\Database\Migrator;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Data\FieldMergeResult;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Events\CompatibleFieldTypesResolving;
use CraftCms\Cms\Field\Events\FieldCachesInvalidated;
use CraftCms\Cms\Field\Events\FieldDeleted;
use CraftCms\Cms\Field\Events\FieldDeleting;
use CraftCms\Cms\Field\Events\FieldLayoutDeleted;
use CraftCms\Cms\Field\Events\FieldLayoutDeleting;
use CraftCms\Cms\Field\Events\FieldLayoutSaved;
use CraftCms\Cms\Field\Events\FieldLayoutSaving;
use CraftCms\Cms\Field\Events\FieldSaveApplying;
use CraftCms\Cms\Field\Events\FieldSaved;
use CraftCms\Cms\Field\Events\FieldSaving;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Missing as MissingLayoutElement;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Search\Jobs\UpdateSearchIndex;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\ProjectConfig as ProjectConfigFacade;
use CraftCms\Cms\Support\Facades\Updates;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\Support\Json as JsonHelper;
use CraftCms\Cms\Support\MemoizableArray;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PDO;
use Ramsey\Uuid\Uuid;
use Throwable;

use function CraftCms\Cms\t;

/**
 * @phpstan-type FieldConfig array{
 *     name:string|null,
 *     handle:string|null,
 *     instructions:string|null,
 *     tip?:string|null,
 *     warning?:string|null,
 *     searchable?:bool,
 *     translationMethod:string,
 *     translationKeyFormat:string|null,
 *     type:string,
 *     settings?:array<array-key, mixed>
 * }
 * @phpstan-type PaginationData array{
 *     total:int,
 *     per_page:int,
 *     current_page:int,
 *     last_page:int,
 *     next_page_url:string|null,
 *     prev_page_url:string|null,
 *     from:int|null,
 *     to:int|null
 * }
 * @phpstan-type FieldTableRow array{
 *     id:int|null,
 *     title:string,
 *     translatable:string|false,
 *     searchable:bool,
 *     url:string|null,
 *     handle:string|null,
 *     type:array{isMissing:bool, label:string|null, icon:array{name:string, family:string}|null},
 *     usages:string|null
 * }
 *
 * @since 6.0.0
 */
#[Singleton]
class Fields
{
    /**
     * @var string The active field context
     */
    public string $fieldContext = 'global';

    /**
     * @var MemoizableArray<FieldInterface>|null
     *
     * @see _fields()
     */
    private ?MemoizableArray $_fields = null;

    /**
     * @var MemoizableArray<FieldLayout>|null
     *
     * @see _layouts()
     */
    private ?MemoizableArray $_layouts = null;

    /**
     * The layouts made for element types that don’t have one saved, so each type’s is the same one every time it’s
     * asked for.
     *
     * @var array<class-string<ElementInterface>, FieldLayout>
     */
    private array $_defaultLayouts = [];

    /** @var array<string, FieldInterface> */
    private array $_savingFields = [];

    /**
     * @var array<string,bool>|null Memoized map of all known custom field handles.
     */
    private ?array $_allFieldHandles = null;

    /**
     * @var array<string,bool>|null Memoized map of all generated field handles.
     */
    private ?array $_allGeneratedFieldHandles = null;

    public function __construct(
        private readonly ElementCaches $elementCaches,
        private readonly FieldTypes $fieldTypes,
        private readonly NestedEntryFieldTypes $nestedEntryFieldTypes,
    ) {}

    // Handle Registry
    // -------------------------------------------------------------------------

    /**
     * Returns a map of all known custom field handles (including layout-overridden handles).
     *
     * @return array<string,bool>
     */
    public function allFieldHandles(): array
    {
        if ($this->_allFieldHandles !== null) {
            return $this->_allFieldHandles;
        }

        // Read from the stored rows rather than the fields and layouts they configure: building every one of those
        // costs far more than any page that checks whether a property is a field handle.
        $handles = [];
        $fieldUids = [];

        foreach ($this->_fields(false)->raw() as $row) {
            $handles[$row->handle] = true;
            $fieldUids[$row->uid] = true;
        }

        // The same pass finds the generated field handles, so save them too
        [$layoutFieldHandles, $this->_allGeneratedFieldHandles] = $this->_layoutHandles();

        foreach ($layoutFieldHandles as [$handle, $fieldUid]) {
            if (isset($fieldUids[$fieldUid])) {
                $handles[$handle] = true;
            }
        }

        return $this->_allFieldHandles = $handles;
    }

    /**
     * Returns a map of all generated field handles from all layouts.
     *
     * @return array<string,bool>
     */
    public function allGeneratedFieldHandles(): array
    {
        if ($this->_allGeneratedFieldHandles !== null) {
            return $this->_allGeneratedFieldHandles;
        }

        return $this->_allGeneratedFieldHandles = $this->_layoutHandles()[1];
    }

    /**
     * Reads the layouts’ handles in one pass: the custom field elements’ handle overrides with their field UIDs, which
     * [[allFieldHandles()]] matches against the fields, and the generated field handles.
     *
     * A stored element without a handle override has `"handle":null`, so a layout whose JSON has no `handle` key with
     * another value has neither, and isn’t decoded.
     *
     * @return array{list<array{mixed, mixed}>, array<string, bool>}
     */
    private function _layoutHandles(): array
    {
        $fieldHandles = [];
        $generatedHandles = [];

        foreach ($this->_layoutConfigs('/"handle"\s*:(?!\s*null)/') as $config) {
            foreach ($config['tabs'] ?? [] as $tab) {
                foreach ($tab['elements'] ?? [] as $element) {
                    if (isset($element['handle']) && is_a($element['type'] ?? '', CustomField::class, true)) {
                        $fieldHandles[] = [$element['handle'], $element['fieldUid'] ?? ''];
                    }
                }
            }

            foreach ($config['generatedFields'] ?? [] as $generatedField) {
                if (! empty($generatedField['handle'])) {
                    $generatedHandles[$generatedField['handle']] = true;
                }
            }
        }

        return [$fieldHandles, $generatedHandles];
    }

    /**
     * Returns whether the given handle belongs to a custom field.
     */
    public function isFieldHandle(string $handle): bool
    {
        return isset($this->allFieldHandles()[$handle]);
    }

    /**
     * Returns whether the given handle belongs to a generated field.
     */
    public function isGeneratedFieldHandle(string $handle): bool
    {
        return isset($this->allGeneratedFieldHandles()[$handle]);
    }

    /**
     * Returns whether the given handle belongs to any known field (custom or generated).
     */
    public function isKnownFieldHandle(string $handle): bool
    {
        if ($this->isFieldHandle($handle)) {
            return true;
        }

        return $this->isGeneratedFieldHandle($handle);
    }

    /**
     * Invalidates all memoized field and layout caches including handle maps.
     *
     * Call this whenever fields or layouts change, without writing a new field version to the database.
     */
    public function invalidateCaches(): void
    {
        $this->_fields = null;
        $this->_layouts = null;
        $this->_allFieldHandles = null;
        $this->_allGeneratedFieldHandles = null;

        event(new FieldCachesInvalidated);
    }

    // Fields
    // -------------------------------------------------------------------------

    public function getFieldContext(): string
    {
        return $this->fieldContext;
    }

    public function setFieldContext(string $fieldContext): void
    {
        $this->fieldContext = $fieldContext;
    }

    /**
     * Returns all available field type classes.
     *
     * @return Collection<int, class-string<FieldInterface>>
     */
    public function getAllFieldTypes(): Collection
    {
        return $this->fieldTypes->types();
    }

    /**
     * Returns all field types that have a column in the content table.
     *
     * @return Collection<int, class-string<FieldInterface>>
     */
    public function getFieldTypesWithContent(): Collection
    {
        return $this->getAllFieldTypes()
            ->filter(fn (string $class): bool => $class::dbType() !== null)
            ->values();
    }

    /**
     * Returns all field types whose column types are considered compatible with a given field.
     *
     * @param  FieldInterface  $field  The current field to base compatible fields on
     * @param  bool  $includeCurrent  Whether $field's class should be included
     * @return Collection<int, class-string<FieldInterface>>
     */
    public function getCompatibleFieldTypes(FieldInterface $field, bool $includeCurrent = true): Collection
    {
        // If the field has any validation errors and has an ID, swap it with the saved field
        if (! $field->getIsNew() && $field->errors()->isNotEmpty()) {
            $field = $this->getFieldById($field->id);
        }

        $types = new Collection;
        $dbType = $field::dbType();

        if (is_string($dbType)) {
            foreach ($this->getAllFieldTypes() as $class) {
                if (
                    ($includeCurrent || $class !== $field::class) &&
                    $this->areFieldTypesCompatible($field::class, $class)
                ) {
                    $types->add($class);
                }
            }
        }

        // Make sure the current field class is in there if it's supposed to be
        if ($includeCurrent && $types->doesntContain($field::class)) {
            $types->add($field::class);
        }

        event($event = new CompatibleFieldTypesResolving($field, $types));

        return $event->compatibleTypes;
    }

    /**
     * Returns whether the two given field types are considered compatible with each other.
     *
     * @param  class-string<FieldInterface>  $fieldA
     * @param  class-string<FieldInterface>  $fieldB
     */
    public function areFieldTypesCompatible(string $fieldA, string $fieldB): bool
    {
        if ($fieldA === $fieldB) {
            return true;
        }

        $dbTypeA = $fieldA::dbType();
        if (! is_string($dbTypeA)) {
            return false;
        }

        $dbTypeB = $fieldB::dbType();
        if (! is_string($dbTypeB)) {
            return false;
        }

        return Query::areColumnTypesCompatible($dbTypeA, $dbTypeB);
    }

    /**
     * Returns all field types which manage nested entries.
     *
     * @return Collection<int, class-string<ElementContainerFieldInterface>> The field type classes which manage nested entries
     */
    public function getNestedEntryFieldTypes(): Collection
    {
        return $this->nestedEntryFieldTypes->types();
    }

    /**
     * Returns all available relational field type classes.
     *
     * @return Collection<int, class-string<BaseRelationField>> The available relational field type classes
     */
    public function getRelationalFieldTypes(): Collection
    {
        return $this->getAllFieldTypes()->filter(
            fn (string $class): bool => is_subclass_of($class, BaseRelationField::class),
        );
    }

    /**
     * Creates a field with a given config.
     *
     * @template T of FieldInterface
     *
     * @param  class-string<T>|array{type:string, id?:int|string, uid?:string, ...}  $config  The field’s class name, or its config, with a `type` value and optionally a `settings` value
     * @return ($config is string ? T : FieldInterface)
     */
    public function createField(mixed $config): FieldInterface
    {
        if (is_string($config)) {
            $config = ['type' => $config];
        }

        if (! empty($config['id']) && empty($config['uid']) && is_numeric($config['id'])) {
            $uid = DB::table(Table::FIELDS)->uidById($config['id']);
            $config['uid'] = $uid;
        }

        try {
            $field = ComponentHelper::createComponent($config, FieldInterface::class);
        } catch (MissingComponentException $e) {
            $config['errorMessage'] = $e->getMessage();
            $config['expectedType'] = $config['type'];
            unset($config['type']);

            $field = new MissingField($config);
        }

        return $field;
    }

    /**
     * Returns a memoizable array of fields.
     *
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return MemoizableArray<FieldInterface>
     */
    private function _fields(mixed $context = null): MemoizableArray
    {
        $context ??= $this->fieldContext;

        if (! Cms::isInstalled()) {
            return new MemoizableArray([]);
        }

        $this->_fields ??= new MemoizableArray(
            $this->_createFieldQuery()->get()->all(),
            fn (object $config): FieldInterface => $this->createField((array) $config),
        );

        if ($context === false) {
            return $this->_fields;
        }

        if (is_array($context)) {
            return $this->_fields->whereIn('context', $context, true);
        }

        return $this->_fields->where('context', $context, true);
    }

    /**
     * Returns all fields within a field context(s).
     *
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return Collection<int, FieldInterface> The fields
     */
    public function getAllFields(mixed $context = null): Collection
    {
        return $this->_fields($context)->collect();
    }

    /**
     * Returns all fields that store content in the `elements_sites.content` table.
     *
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return Collection<int, FieldInterface> The fields
     */
    public function getFieldsWithContent(mixed $context = null): Collection
    {
        return $this->getAllFields($context)
            ->filter(fn (FieldInterface $field): bool => $field::dbType() !== null);
    }

    /**
     * Returns all fields that don’t store content in the `elements_sites.content` table.
     *
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return Collection<int, FieldInterface> The fields
     */
    public function getFieldsWithoutContent(mixed $context = null): Collection
    {
        $fields = $this->_fields($context);

        // Check the stored types rather than the fields, so only the fields that match get built.
        // Types that no longer exist become missing fields, which don't store content either.
        $types = array_filter(
            array_unique(array_column($fields->raw(), 'type')),
            fn (string $type): bool => ! is_subclass_of($type, FieldInterface::class) || $type::dbType() === null,
        );

        return $fields->whereIn('type', array_values($types), true)->collect();
    }

    /**
     * Returns all fields of a certain type.
     *
     * @template T of FieldInterface
     *
     * @param  class-string<T>  $type  The field type
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return Collection<int, T> The fields
     */
    public function getFieldsByType(string $type, mixed $context = null): Collection
    {
        return $this->getAllFields($context)
            ->filter(fn (FieldInterface $field): bool => $field instanceof $type);
    }

    /**
     * Returns a field by its ID.
     *
     * @param  int  $fieldId  The field’s ID
     * @return FieldInterface|null The field, or null if it doesn’t exist
     */
    public function getFieldById(int $fieldId): ?FieldInterface
    {
        return $this->_fields(false)->findBy('id', $fieldId);
    }

    /**
     * Returns a field by its UID.
     *
     * @param  string  $fieldUid  The field’s UID
     * @return FieldInterface|null The field, or null if it doesn’t exist
     */
    public function getFieldByUid(string $fieldUid): ?FieldInterface
    {
        return $this->_fields(false)->findBy('uid', $fieldUid);
    }

    /**
     * Returns a field by its handle and optional context.
     *
     * ---
     *
     * ```php
     * $body = Fields::getFieldByHandle('body');
     * ```
     * ```twig
     * {% set body = craft.fields.getFieldByHandle('body') %}
     * {{ body.instructions }}
     * ```
     *
     * @param  string  $handle  The field’s handle
     * @param  string|string[]|false|null  $context  The field context(s) to fetch fields from. Defaults to [[\CraftCms\Cms\Field\Fields::$fieldContext]].
     *                                               Set to `false` to get all fields regardless of context.
     * @return FieldInterface|null The field, or null if it doesn’t exist
     */
    public function getFieldByHandle(string $handle, mixed $context = null): ?FieldInterface
    {
        return $this->_fields($context)->firstWhere('handle', $handle, true);
    }

    /**
     * Returns whether a field exists with a given handle and context.
     *
     * @param  string  $handle  The field handle
     * @param  string|null  $context  The field context (defauts to [[\CraftCms\Cms\Field\Fields::$fieldContext]])
     * @return bool Whether a field with that handle exists
     */
    public function doesFieldWithHandleExist(string $handle, ?string $context = null): bool
    {
        return $this->getAllFields($context)->contains('handle', '===', $handle);
    }

    /**
     * Returns the config for the given field.
     *
     * @return FieldConfig
     */
    public function createFieldConfig(FieldInterface $field): array
    {
        /**
         * Normalize the settings as some fields still define their
         * attributes in a simple array instead of key => value.
         */
        $settings = collect($field->getSettings())->mapWithKeys(function ($value, $key) use ($field): array {
            if (! is_int($key)) {
                return [$key => $value];
            }

            if (property_exists($field, $value)) {
                return [$value => $field->{$value}];
            }

            if (method_exists($field, 'get'.ucfirst($value))) {
                return [$value => $field->{'get'.ucfirst($value)}()];
            }

            return [$key => $value];
        })->all();

        return [
            'name' => $field->name,
            'handle' => $field->handle,
            'instructions' => $field->instructions,
            'tip' => $field->tip,
            'warning' => $field->warning,
            'searchable' => $field->searchable,
            'translationMethod' => $field->translationMethod,
            'translationKeyFormat' => $field->translationKeyFormat,
            'type' => $field instanceof MissingField ? $field->expectedType : $field::class,
            'settings' => ProjectConfigHelper::packAssociativeArrays(
                $field instanceof MissingField ? ($field->settings ?? []) : $settings,
            ),
        ];
    }

    /**
     * @param  FieldInterface  $field  The Field to be saved
     * @param  bool  $runValidation  Whether the field should be validated
     * @return bool Whether the field was saved successfully
     *
     * @throws Throwable if reasons
     */
    public function saveField(FieldInterface $field, bool $runValidation = true): bool
    {
        if ($field instanceof MissingField) {
            $error = $field->errorMessage ?? "Unable to find component class '$field->expectedType'.";

            throw ValidationException::withMessages([
                'type' => $error,
            ]);
        }

        $isNewField = $field->getIsNew();

        event(new FieldSaving($field, $isNewField));

        if (! $field->beforeSave($isNewField)) {
            return false;
        }

        if ($runValidation && ! $field->validate()) {
            Log::info('Field not saved due to validation error.', [__METHOD__]);

            return false;
        }

        $this->prepFieldForSave($field);
        $configData = $this->createFieldConfig($field);
        $appliedConfig = false;

        // Only store field data in the project config for global context
        if ($field->context === 'global') {
            $configPath = ProjectConfig::PATH_FIELDS.'.'.$field->uid;
            $appliedConfig = ProjectConfigFacade::set(
                path: $configPath,
                value: $configData,
                message: "Save field “{$field->handle}”",
            );

            if (! $appliedConfig) {
                $configData = ProjectConfigFacade::get($configPath);
            }
        }

        if (! $appliedConfig) {
            // If it’s not a global field, or there weren't any changes in the main field settings, apply the save to the DB + call afterSave()
            $this->applyFieldSave($field->uid, $configData, $field->context);
        }

        if ($isNewField) {
            $field->id = DB::table(Table::FIELDS)->idByUid($field->uid);
        }

        return true;
    }

    /**
     * Preps a field to be saved.
     */
    public function prepFieldForSave(FieldInterface $field): void
    {
        // Clear the translation key format if not using a custom translation method
        if ($field->translationMethod !== TranslationMethod::Custom->value) {
            $field->translationKeyFormat = null;
        }

        $isNew = $field->getIsNew();

        // Make sure it's got a UUID
        if ($isNew) {
            if (empty($field->uid)) {
                $field->uid = Str::uuid7()->toString();
            }
        } elseif (! $field->uid) {
            $field->uid = DB::table(Table::FIELDS)->uidById($field->id);
        }

        // Store with all the populated data for future reference.
        $this->_savingFields[$field->uid] = $field;
    }

    /**
     * Handle field changes.
     *
     *
     * @throws Throwable
     */
    public function handleChangedField(ConfigEvent $event): void
    {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        $data = $event->newValue;
        $fieldUid = $event->tokenMatches[0];

        if (! is_array($data)) {
            return;
        }

        $this->applyFieldSave($fieldUid, $data, 'global');
    }

    /**
     * Deletes a field by its ID.
     *
     * @param  int  $fieldId  The field’s ID
     * @return bool Whether the field was deleted successfully
     */
    public function deleteFieldById(int $fieldId): bool
    {
        $field = $this->getFieldById($fieldId);

        if (! $field) {
            return false;
        }

        return $this->deleteField($field);
    }

    /**
     * @param  FieldInterface  $field  The field
     * @return bool Whether the field was deleted successfully
     *
     * @throws Throwable if reasons
     */
    public function deleteField(FieldInterface $field): bool
    {
        event(new FieldDeleting($field));

        if (! $field->beforeDelete()) {
            return false;
        }

        if ($field->context === 'global') {
            ProjectConfigFacade::remove(
                path: ProjectConfig::PATH_FIELDS.'.'.$field->uid,
                message: "Delete the “{$field->handle}” field",
            );
        } else {
            $this->applyFieldDelete($field->uid);
        }

        return true;
    }

    /**
     * Handle a field getting deleted.
     */
    public function handleDeletedField(ConfigEvent $event): void
    {
        $fieldUid = $event->tokenMatches[0];

        $this->applyFieldDelete($fieldUid);
    }

    /**
     * Applies a field delete to the database.
     *
     *
     * @throws Throwable if database error
     */
    public function applyFieldDelete(string $fieldUid): void
    {
        $fieldRecord = $this->_getFieldModel($fieldUid);

        if (! $fieldRecord->id) {
            return;
        }

        $field = $this->getFieldById($fieldRecord->id);

        DB::beginTransaction();

        try {
            $field->beforeApplyDelete();
            $owners = $this->fieldOwners($field);

            // Soft-delete the row in `fields`
            DB::table(Table::FIELDS)->softDelete($fieldRecord->id);

            $this->deleteFieldKeywords($fieldRecord->id);
            $field->afterDelete();

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Clear caches
        $this->invalidateCaches();
        EntryTypes::refreshEntryTypes();

        event(new FieldDeleted($field));

        // Invalidate all element caches
        $this->elementCaches->invalidateAll();

        foreach ($owners as $type => $ids) {
            foreach (array_chunk($ids, 100) as $batch) {
                dispatch(new UpdateSearchIndex($type, $batch))->onQueue(Cms::config()->queue->lowPriorityName)->afterCommit();
            }
        }
    }

    /** @return array<class-string<ElementInterface>, list<int>> */
    private function fieldOwners(FieldInterface $field): array
    {
        $nested = DB::table(Table::ELEMENTS)
            ->select('id')
            ->whereIn('fieldLayoutId', $this->findFieldUsages($field)->pluck('id'))
            ->union(DB::table(Table::SEARCHINDEX)
                ->select('elementId')
                ->where('attribute', 'field')
                ->where('fieldId', $field->id));

        $query = DB::table(Table::ELEMENTS);
        $grammar = $query->getGrammar();
        $ownership = $grammar->wrapTable(Table::ELEMENTS_OWNERS);
        $ownerId = $grammar->wrap('ownerId');
        $elementId = $grammar->wrap('elementId');

        $owners = $query->whereRaw(<<<SQL
            id IN (
                WITH RECURSIVE owners AS (
                    SELECT o.$ownerId AS id FROM $ownership o
                    WHERE o.$elementId IN ({$nested->toSql()})
                    UNION
                    SELECT o.$ownerId FROM $ownership o
                    JOIN owners ON owners.id = o.$elementId
                )
                SELECT id FROM owners
            )
            SQL, $nested->getBindings())->pluck('type', 'id');

        $byType = [];
        foreach ($owners as $id => $type) {
            if (is_subclass_of($type, ElementInterface::class)) {
                $byType[$type][] = (int) $id;
            }
        }

        return $byType;
    }

    /**
     * Refreshes the internal field cache.
     *
     * This should be called whenever a field is updated or deleted directly in
     * the database, rather than going through this service.
     */
    public function refreshFields(): void
    {
        $this->invalidateCaches();
    }

    /**
     * Returns all the field layouts that contain the given field.
     *
     *
     * @return Collection<int, FieldLayout>
     */
    public function findFieldUsages(FieldInterface $field): Collection
    {
        if (! isset($field->id)) {
            return new Collection;
        }

        // Only build the layouts whose stored config mentions the field
        $layoutIds = [];
        foreach ($this->_layouts()->raw() as $row) {
            $config = $row->config ?? null;
            if (str_contains(is_string($config) ? $config : JsonHelper::encode($config), $field->uid)) {
                $layoutIds[] = $row->id;
            }
        }

        // Sorted by ID, since the layouts query doesn’t order its rows
        return $this->_layouts()->whereIn('id', $layoutIds, true)->collect()->filter(fn (FieldLayout $layout): bool => ComponentHelper::validateComponentClass($layout->type, ElementInterface::class) &&
            $layout->isFieldIncluded(fn (BaseField $layoutField): bool => (
                $layoutField instanceof CustomField &&
                $layoutField->getFieldUid() === $field->uid
            )))->sortBy('id')->values();
    }

    /**
     * Returns how many elements have a value for any of the given fields in a field layout.
     *
     * It doesn’t count drafts, revisions, or trashed elements. It returns `null` if a field other than a Matrix
     * field stores its values outside the elements’ content.
     *
     * @param  FieldInterface[]  $fields  Field instances from the layout, as returned by {@see FieldLayout::getCustomFields()}
     */
    public function countElementsWithValues(FieldLayout $layout, array $fields): ?int
    {
        if (! isset($layout->id) || $fields === []) {
            return 0;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $contentConditions = [];
        $nestedFieldIds = [];

        foreach ($fields as $field) {
            if ($field::dbType() !== null && isset($field->layoutElement)) {
                // Fields store empty values as empty strings, arrays, objects, or JSON null
                $valueSql = new JsonExtract('elements_sites.content', $field->layoutElement->uid)->getValue($grammar);
                $contentConditions[] = "$valueSql IS NOT NULL AND $valueSql NOT IN ('', '[]', '{}', 'null')";
            } elseif ($field instanceof Matrix) {
                $nestedFieldIds[] = $field->id;
            } else {
                return null;
            }
        }

        return DB::table(Table::ELEMENTS, 'elements')
            ->join(Table::ELEMENTS_SITES.' as elements_sites', 'elements_sites.elementId', '=', 'elements.id')
            ->where('elements.fieldLayoutId', $layout->id)
            ->whereNull([
                'elements.draftId',
                'elements.revisionId',
                'elements.canonicalId',
                'elements.dateDeleted',
            ])
            ->where(function (Builder $query) use ($contentConditions, $nestedFieldIds): void {
                foreach ($contentConditions as $condition) {
                    $query->orWhereRaw($condition);
                }

                if ($nestedFieldIds !== []) {
                    $query->orWhereExists(fn (Builder $query) => $query
                        ->from(Table::ELEMENTS_OWNERS, 'owners')
                        ->join(Table::ENTRIES.' as nested', 'nested.id', '=', 'owners.elementId')
                        ->join(Table::ELEMENTS.' as nestedElements', 'nestedElements.id', '=', 'nested.id')
                        ->whereColumn('owners.ownerId', 'elements.id')
                        ->whereIn('nested.fieldId', $nestedFieldIds)
                        ->whereNull('nestedElements.dateDeleted'));
                }
            })
            ->distinct()
            ->count('elements.id');
    }

    public function merge(
        FieldInterface&MergeableFieldInterface $persistingField,
        FieldInterface&MergeableFieldInterface $outgoingField,
    ): FieldMergeResult {
        $projectConfigService = app(ProjectConfig::class);
        $muteEvents = $projectConfigService->muteEvents;
        $updatedLayouts = 0;

        $projectConfigService->muteEvents = true;

        try {
            foreach ($this->findFieldUsages($outgoingField) as $layout) {
                $changed = false;

                foreach ($layout->getCustomFieldElements() as $layoutElement) {
                    if ($layoutElement->getFieldUid() !== $outgoingField->uid) {
                        continue;
                    }

                    $layoutElement->label = $this->layoutElementOverride($persistingField->name, $outgoingField->name, $layoutElement->label);
                    $layoutElement->handle = $this->layoutElementOverride($persistingField->handle, $outgoingField->handle, $layoutElement->handle);
                    $layoutElement->instructions = $this->layoutElementOverride($persistingField->instructions, $outgoingField->instructions, $layoutElement->instructions);
                    $layoutElement->tip = $this->layoutElementOverride($persistingField->tip, $outgoingField->tip, $layoutElement->tip);
                    $layoutElement->warning = $this->layoutElementOverride($persistingField->warning, $outgoingField->warning, $layoutElement->warning);

                    // Lets saveLayout() update any condition rules that reference the outgoing field
                    $layoutElement->oldFieldUid ??= $outgoingField->uid;
                    $layoutElement->setField($persistingField);
                    $changed = true;
                }

                if (! $changed) {
                    continue;
                }

                $layout->id ??= DB::table(Table::FIELDLAYOUTS)->idByUid($layout->uid);

                if ($layout->id) {
                    $this->saveLayout($layout);
                }

                if ($layout->uid) {
                    $projectConfigOccurrences = $projectConfigService->find(fn (array $item): bool => (
                        isset($item[$layout->uid]) ||
                        in_array($layout->uid, array_column($item[ProjectConfig::ASSOC_KEY] ?? [], 0), true)
                    ));

                    foreach ($projectConfigOccurrences as $path => $item) {
                        if (! isset($item[ProjectConfig::ASSOC_KEY])) {
                            $projectConfigService->set("$path.$layout->uid", $layout->getConfig());

                            continue;
                        }

                        // The layout is stored within a component's packed settings (e.g. a Content Block field)
                        $item = ProjectConfigHelper::unpackAssociativeArray($item);
                        $item[$layout->uid] = $layout->getConfig();
                        $projectConfigService->set($path, ProjectConfigHelper::packAssociativeArray($item));

                        // Fields read their layouts from their settings, so apply the change to the field as well
                        if (preg_match(sprintf('/^%s\.(%s)\./', ProjectConfig::PATH_FIELDS, ProjectConfig::UID_PATTERN), $path, $match)) {
                            $this->applyFieldSave($match[1], $projectConfigService->get(ProjectConfig::PATH_FIELDS.".$match[1]"), 'global');
                        }
                    }
                }

                $updatedLayouts++;
            }
        } finally {
            $projectConfigService->muteEvents = $muteEvents;
        }

        $this->deleteField($outgoingField);

        $migrationName = sprintf('%s_merge_%s_into_%s', now('UTC')->format('Y_m_d_His'), $outgoingField->handle, $persistingField->handle);
        $migrationPath = database_path("migrations/{$migrationName}.php");

        ob_start();
        File::getRequire(Aliases::get('@craftcms/stubs/field-merge.php.stub'), [
            'persistingFieldUid' => $persistingField->uid,
            'outgoingFieldUid' => $outgoingField->uid,
        ]);
        $content = ob_get_clean();

        File::put($migrationPath, $content);

        app(Migrator::class)->track('content')->run();

        return new FieldMergeResult(
            updatedLayouts: $updatedLayouts,
            migrationPath: $migrationPath,
        );
    }

    private function layoutElementOverride(?string $persistingFieldValue, ?string $outgoingFieldValue, ?string $override): ?string
    {
        $persistingFieldValue = ($persistingFieldValue === '' ? null : $persistingFieldValue);
        $outgoingFieldValue = ($outgoingFieldValue === '' ? null : $outgoingFieldValue);
        $override = ($override === '' ? null : $override);
        $expected = $override ?? $outgoingFieldValue;

        return $persistingFieldValue !== $expected ? $expected : null;
    }

    /**
     * Returns how many saved field layouts include each field, by field ID.
     *
     * Reads the layouts’ stored configs rather than building every layout, applying the same filters a built layout’s
     * custom fields would: the element must be a custom field, from an enabled plugin if any, for a field that exists.
     *
     * @return array<int,int>
     */
    private function fieldUsageCounts(): array
    {
        $fieldIdsByUid = [];
        foreach ($this->_fields(false)->raw() as $row) {
            $fieldIdsByUid[$row->uid] = (int) $row->id;
        }

        $isIncluded = [];
        $counts = [];

        foreach ($this->_layoutConfigs() as $config) {
            $layoutFieldIds = [];

            foreach ($config['tabs'] ?? [] as $tab) {
                foreach ($tab['elements'] ?? [] as $element) {
                    $type = $element['type'] ?? null;
                    $fieldId = $fieldIdsByUid[$element['fieldUid'] ?? ''] ?? null;

                    if (! is_string($type) || $fieldId === null) {
                        continue;
                    }

                    if ($isIncluded[$type] ??= is_a($type, CustomField::class, true) && ComponentHelper::validateComponentClass($type)) {
                        $layoutFieldIds[$fieldId] = true;
                    }
                }
            }

            foreach (array_keys($layoutFieldIds) as $fieldId) {
                $counts[$fieldId] = ($counts[$fieldId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    // Layouts
    // -------------------------------------------------------------------------

    /**
     * Returns a memoizable array of all field layouts.
     *
     * @return MemoizableArray<FieldLayout>
     */
    private function _layouts(): MemoizableArray
    {
        if (isset($this->_layouts)) {
            return $this->_layouts;
        }

        if (Cms::isInstalled()) {
            $layoutConfigs = $this->_createLayoutQuery()->get()->all();
        } else {
            $layoutConfigs = [];
        }

        /**
         * @var MemoizableArray<FieldLayout> $layouts
         * @var FieldLayout[] $layoutConfigs
         */
        $layouts = new MemoizableArray(
            elements: $layoutConfigs,
            normalizer: fn (object $config): FieldLayout => $this->_layoutFromConfig((array) $config),
        );

        return $this->_layouts = $layouts;
    }

    /**
     * Returns the saved field layouts' configs, without building the layouts.
     *
     * @param  string|null  $pattern  A regular expression that a config stored as JSON must match to be decoded and returned
     * @return iterable<array<string, mixed>>
     */
    private function _layoutConfigs(?string $pattern = null): iterable
    {
        foreach ($this->_layouts()->raw() as $row) {
            $config = $row->config ?? null;

            if (is_string($config) && $pattern !== null && ! preg_match($pattern, $config)) {
                continue;
            }

            yield is_string($config) ? JsonHelper::decode($config) : (array) $config;
        }
    }

    /** @param array<string, mixed> $config */
    private function _layoutFromConfig(array $config): FieldLayout
    {
        $nestedConfig = Arr::pull($config, 'config');

        if ($nestedConfig) {
            $config += is_string($nestedConfig) ? JsonHelper::decode($nestedConfig) : $nestedConfig;
        }

        return $this->createLayout($config);
    }

    /**
     * Returns all saved field layouts.
     *
     * @return Collection<int, FieldLayout>
     */
    public function getAllLayouts(): Collection
    {
        return $this->_layouts()->collect();
    }

    /**
     * Returns a field layout by its ID.
     *
     * @param  int  $layoutId  The field layout’s ID
     * @param  bool  $withTrashed  Whether to return the field layout even if it’s soft-deleted
     * @return FieldLayout|null The field layout, or null if it doesn’t exist
     */
    public function getLayoutById(int $layoutId, bool $withTrashed = false): ?FieldLayout
    {
        $layout = $this->_layouts()->findBy('id', $layoutId);

        if ($layout === null && $withTrashed) {
            $config = $this->_createLayoutQuery(true)->where('id', $layoutId)->first();
            if ($config) {
                return $this->_layoutFromConfig((array) $config);
            }
        }

        return $layout;
    }

    /**
     * Returns a field layout by its UUID.
     *
     * @param  string  $uid  The field layout’s UUID
     * @return FieldLayout|null The field layout, or null if it doesn’t exist
     */
    public function getLayoutByUid(string $uid): ?FieldLayout
    {
        return $this->_layouts()->firstWhere('uid', $uid);
    }

    /**
     * Returns field layouts by their IDs.
     *
     * @param  int[]  $layoutIds  The field layouts’ IDs
     * @return Collection<int, FieldLayout> The field layouts
     */
    public function getLayoutsByIds(array $layoutIds): Collection
    {
        return $this->_layouts()->whereIn('id', $layoutIds)->collect();
    }

    /**
     * Returns a field layout by its associated element type.
     *
     * @param  class-string<ElementInterface>  $type  The associated element type
     * @param  bool  $create  Whether to create a field layout if one doesn’t exist
     * @return FieldLayout|null The field layout
     */
    public function getLayoutByType(string $type, bool $create = true): ?FieldLayout
    {
        $layout = $this->_layouts()->firstWhere('type', $type);

        if (! $layout && $create) {
            return $this->_defaultLayouts[$type] ??= $this->defaultLayout($type);
        }

        return $layout;
    }

    /**
     * Returns a layout for an element type that doesn’t have one saved. Its UIDs are derived from the type and their
     * positions, so they’re the same in every request, and one version of an element can be paired with another
     * field by field.
     *
     * @param  class-string<ElementInterface>  $type
     */
    private function defaultLayout(string $type): FieldLayout
    {
        $layout = new FieldLayout(['type' => $type]);
        $uid = fn (string $name): string => Uuid::uuid5(Uuid::NAMESPACE_URL, "craft:default-field-layout:$type$name")->toString();
        $layout->uid = $uid('');

        foreach ($layout->getTabs() as $tabIndex => $tab) {
            $tab->uid = $uid(":$tabIndex");

            foreach ($tab->getElements() as $elementIndex => $element) {
                $element->uid = $uid(":$tabIndex:$elementIndex");
            }
        }

        return $layout;
    }

    /**
     * Returns all of the field layouts associated with a given element type.
     *
     * @param  class-string<ElementInterface>  $type
     * @return Collection<int, FieldLayout> The field layouts
     */
    public function getLayoutsByType(string $type): Collection
    {
        return $this->_layouts()->where('type', $type)->collect();
    }

    /**
     * Creates a field layout from the given config.
     *
     * @param  array<string, mixed>|string  $config
     */
    public function createLayout(array|string $config): FieldLayout
    {
        if (is_string($config)) {
            $config = JsonHelper::decode($config);
        }

        unset($config['class']);

        return new FieldLayout($config);
    }

    /**
     * Creates a field layout element instance from its config.
     *
     * @template T of \CraftCms\Cms\FieldLayout\FieldLayoutElement
     *
     * @phpstan-param array{type:class-string<T>} $config
     *
     * @return T
     *
     * @throws InvalidArgumentException if `$config['type']` does not implement [[FieldLayoutElement]]
     */
    public function createLayoutElement(array $config): FieldLayoutElement
    {
        $type = $config['type'] ?? null;
        unset($config['type']);

        if (! $type) {
            throw new InvalidArgumentException("Invalid field layout element class: $type");
        }

        if (class_exists($type) && ! is_subclass_of($type, FieldLayoutElement::class)) {
            throw new InvalidArgumentException("Invalid field layout element class: $type");
        }

        try {
            ComponentHelper::validateComponentClass($type, FieldLayoutElement::class, true);
        } catch (MissingComponentException $exception) {
            return new MissingLayoutElement([
                'expectedType' => $type,
                'errorMessage' => $exception->getMessage(),
                'settings' => $config,
                'uid' => $config['uid'] ?? null,
                'width' => $config['width'] ?? 100,
            ]);
        }

        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return new $type(config: $config);
    }

    /**
     * Assembles a field layout from post data.
     *
     * @param  string|null  $namespace  The namespace that the form data was posted in, if any
     * @return FieldLayout The field layout
     */
    public function assembleLayoutFromPost(?string $namespace = null): FieldLayout
    {
        $paramPrefix = $namespace ? rtrim($namespace, '.').'.' : '';

        $config = Request::input("{$paramPrefix}fieldLayout");
        $config = is_array($config) ? $config : JsonHelper::decode($config);
        $config ??= [];

        if (Request::has("{$paramPrefix}generatedFields")) {
            $config['generatedFields'] = Request::input("{$paramPrefix}generatedFields") ?: null;
        }

        $layout = $this->createLayout($config);

        // Make sure all the elements have a dateAdded value set
        foreach ($layout->getTabs() as $tab) {
            foreach ($tab->getElements() as $layoutElement) {
                $layoutElement->dateAdded ??= now();
            }
        }

        return $layout;
    }

    /**
     * Saves a field layout.
     *
     * @param  FieldLayout  $layout  The field layout
     * @param  bool  $runValidation  Whether the layout should be validated
     * @return bool Whether the field layout was saved successfully
     *
     * @throws Exception if $layout->id is set to an invalid layout ID
     */
    public function saveLayout(FieldLayout $layout, bool $runValidation = true): bool
    {
        if (! $layout->id) {
            // Maybe the ID just wasn't known
            $layout->id = DB::table(Table::FIELDLAYOUTS)->idByUid($layout->uid);
        }

        $isNewLayout = ! $layout->id;

        event(new FieldLayoutSaving($layout, $isNewLayout));

        if ($runValidation && ! $layout->validate()) {
            Log::info('Field layout not saved due to validation error.', [__METHOD__]);

            return false;
        }

        if (! $isNewLayout) {
            // Get the current layout
            $layoutModel = FieldLayoutModel::withTrashed()->findOrFail($layout->id);
            $previousConfig = $layoutModel->config;
        } else {
            $layoutModel = new FieldLayoutModel;
            $previousConfig = null;
        }

        if (! $isNewLayout) {
            // capture any replaced custom fields, and update internal conditions with the new UUIDs where possible
            $replacedFields = $this->captureReplacedFields($layout);
            $this->updateFieldConditionRules($layout, $replacedFields);
        }

        // Save the layout
        $layoutModel->type = $layout->type;
        $layoutModel->config = $layout->getConfig();
        $layoutModel->uid = $layout->uid;

        if (! $isNewLayout) {
            $layoutModel->id = $layout->id;
        }

        if ($layoutModel->dateDeleted) {
            $layoutModel->dateDeleted = null;
        }

        $layoutModel->save();

        if ($isNewLayout) {
            $layout->id = $layoutModel->id;
        }

        $layout->uid = $layoutModel->uid;

        event(new FieldLayoutSaved($layout, $isNewLayout, $previousConfig));

        // Clear caches
        $this->invalidateCaches();

        return true;
    }

    /** @return array<string, array{string, string}> */
    private function captureReplacedFields(FieldLayout $layout): array
    {
        $replacedFields = [];

        foreach ($layout->getCustomFieldElements() as $layoutElement) {
            if (isset($layoutElement->oldFieldUid)) {
                if ($layoutElement->oldFieldUid !== $layoutElement->getFieldUid()) {
                    $replacedFields[$layoutElement->oldFieldUid] = [$layoutElement->getFieldUid(), $layoutElement->uid];
                }

                $layoutElement->oldFieldUid = null;
            }
        }

        return $replacedFields;
    }

    /** @param array<string, array{string, string}> $replacedFields */
    private function updateFieldConditionRules(FieldLayout $layout, array $replacedFields): void
    {
        if ($replacedFields === []) {
            return;
        }

        foreach ($layout->getTabs() as $tab) {
            $this->updateElementCondition($tab->getUserCondition(), $replacedFields);
            $this->updateElementCondition($tab->getElementCondition(), $replacedFields);

            foreach ($tab->getElements() as $layoutElement) {
                $this->updateElementCondition($layoutElement->getUserCondition(), $replacedFields);
                $this->updateElementCondition($layoutElement->getElementCondition(), $replacedFields);

                if ($layoutElement instanceof CustomField) {
                    $this->updateElementCondition($layoutElement->getEditCondition(), $replacedFields);
                    $this->updateElementCondition($layoutElement->getElementEditCondition(), $replacedFields);
                }
            }
        }
    }

    /** @param array<string, array{string, string}> $replacedFields */
    private function updateElementCondition(?ElementConditionInterface $condition, array $replacedFields): void
    {
        if (! $condition) {
            return;
        }

        $this->updateFieldUidInRules($condition->getConditionRules(), $replacedFields);
    }

    /** @param array<string, array{string, string}> $replacedFields */
    private function updateFieldUidInRules(ConditionGroupInterface $group, array &$replacedFields): void
    {
        foreach ($group->getRules() as $rule) {
            if ($rule instanceof ConditionGroupInterface) {
                $this->updateFieldUidInRules($rule, $replacedFields);

                continue;
            }

            if (! $rule instanceof FieldConditionRuleInterface) {
                continue;
            }

            $fieldUid = $rule->getFieldUid();

            if (isset($replacedFields[$fieldUid])) {
                $rule->setFieldUid($replacedFields[$fieldUid][0]);
            }
        }
    }

    /**
     * Deletes a field layout(s) by its ID.
     *
     * @param  int|int[]  $layoutId  The field layout’s ID
     * @param  bool  $hardDelete  Whether the field layout should be hard-deleted immediately, instead of soft-deleted
     * @return bool Whether the field layout was deleted successfully
     */
    public function deleteLayoutById(array|int $layoutId, bool $hardDelete = false): bool
    {
        if (! $layoutId) {
            return false;
        }

        foreach (Arr::wrap($layoutId) as $thisLayoutId) {
            if ($layout = $this->getLayoutById($thisLayoutId)) {
                $this->deleteLayout($layout, $hardDelete);
            }
        }

        return true;
    }

    /**
     * Deletes a field layout.
     *
     * @param  FieldLayout  $layout  The field layout
     * @param  bool  $hardDelete  Whether the field layout should be hard-deleted immediately, instead of soft-deleted
     * @return bool Whether the field layout was deleted successfully
     */
    public function deleteLayout(FieldLayout $layout, bool $hardDelete = false): bool
    {
        if (! $layout->id) {
            return false;
        }

        event(new FieldLayoutDeleting($layout));

        if ($hardDelete) {
            DB::table(Table::FIELDLAYOUTS)->delete($layout->id);
        } else {
            DB::table(Table::FIELDLAYOUTS)->softDelete($layout->id);
        }

        event(new FieldLayoutDeleted($layout));

        // Clear caches
        $this->_layouts = null;
        $this->_allFieldHandles = null;
        $this->_allGeneratedFieldHandles = null;

        return true;
    }

    /**
     * Deletes field layouts associated with a given element type.
     *
     * @param  class-string<ElementInterface>  $type  The element type
     * @return bool Whether the field layouts were deleted successfully
     */
    public function deleteLayoutsByType(string $type): bool
    {
        $affectedRows = DB::table(Table::FIELDLAYOUTS)
            ->where('type', $type)
            ->softDelete();

        // Clear caches
        $this->_layouts = null;
        $this->_allFieldHandles = null;
        $this->_allGeneratedFieldHandles = null;

        return (bool) $affectedRows;
    }

    /**
     * Restores a field layout by its ID.
     *
     * @param  int  $id  The field layout’s ID
     * @return bool Whether the layout was restored successfully
     */
    public function restoreLayoutById(int $id): bool
    {
        $affectedRows = DB::table(Table::FIELDLAYOUTS)->restore($id);

        // Clear caches
        $this->_layouts = null;
        $this->_allFieldHandles = null;
        $this->_allGeneratedFieldHandles = null;

        return (bool) $affectedRows;
    }

    /**
     * Applies a field save to the database.
     */
    /** @param FieldConfig $data */
    public function applyFieldSave(string $fieldUid, array $data, string $context): void
    {
        $fieldRecord = $this->_getFieldModel($fieldUid, true);
        $isNewField = ! $fieldRecord->exists;
        $oldSettings = $fieldRecord->getOriginal('settings');
        $oldField = ! $isNewField ? $this->getFieldById($fieldRecord->id) : null;

        // For control panel save requests, make sure we have all the custom data already saved on the object.
        $field = $this->_savingFields[$fieldUid] ?? null;

        event(new FieldSaveApplying($oldField, $data));

        DB::beginTransaction();

        try {
            // Track whether we should remove the field’s search indexes after save
            $searchable = $data['searchable'] ?? false;
            $deleteSearchIndexes = ! $isNewField && ! $searchable && $fieldRecord->searchable;

            // Clear the translation key format if not using a custom translation method
            if ($data['translationMethod'] !== TranslationMethod::Custom->value) {
                $data['translationKeyFormat'] = null;
            }

            if (! empty($data['settings']) && is_array($data['settings'])) {
                $data['settings'] = ProjectConfigHelper::unpackAssociativeArrays($data['settings']);
            }

            $fieldRecord->uid = $fieldUid;
            $fieldRecord->name = $data['name'];
            $fieldRecord->handle = $data['handle'];
            $fieldRecord->context = $context;
            $fieldRecord->instructions = $data['instructions'];
            if ($this->hasTipAndWarningColumns()) {
                $fieldRecord->tip = $data['tip'] ?? null;
                $fieldRecord->warning = $data['warning'] ?? null;
            }
            $fieldRecord->searchable = (bool) $searchable;
            $fieldRecord->translationMethod = $data['translationMethod'];
            $fieldRecord->translationKeyFormat = $data['translationKeyFormat'];
            $fieldRecord->type = $data['type'];
            $fieldRecord->setAttribute('settings', $data['settings'] ?? null);

            if ($fieldRecord->dateDeleted) {
                $fieldRecord->dateDeleted = null;
            }

            $fieldRecord->save();

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        // Clear caches
        $this->refreshFields();

        // Now get the field, if it's not a field save request
        $field ??= $this->getFieldById($fieldRecord->id);
        if ($isNewField) {
            $field->id = $fieldRecord->id;
        }

        if (! $isNewField) {
            // Set the old field handle and settings on the model in case the field type needs to do something with it
            $field->oldHandle = $fieldRecord->getOldHandle();
            $field->oldSettings = is_string($oldSettings) ? JsonHelper::decode($oldSettings) : $oldSettings;
        }

        $field->afterSave($isNewField);

        event(new FieldSaved($field, $isNewField));

        // If we just dropped `searchable`, delete the field’s search indexes immediately.
        if ($deleteSearchIndexes) {
            $this->deleteFieldKeywords($fieldRecord->id);
        }

        // Invalidate all element caches
        $this->elementCaches->invalidateAll();
    }

    private function deleteFieldKeywords(int $fieldId): void
    {
        DB::table(Table::SEARCHINDEX)
            ->where('attribute', 'field')
            ->where('fieldId', $fieldId)
            ->delete();
    }

    /**
     * Returns data for the Fields index page in the control panel.
     *
     *
     * @internal
     *
     * @return array{0:PaginationData, 1:list<FieldTableRow>}
     */
    public function getTableData(
        int $page,
        int $limit,
        ?string $searchTerm,
        string $orderBy = 'name',
        int $sortDir = SORT_ASC,
    ): array {
        $searchTerm = $searchTerm ? trim($searchTerm) : $searchTerm;
        $pageParam = Cms::config()->routing->getPageTriggerParam();
        $query = $this->_createFieldQuery()
            ->where('context', 'global')
            ->reorder();

        $sortDir = $sortDir === SORT_ASC ? 'asc' : 'desc';

        if ($orderBy === 'type') {
            $types = $this->getAllFieldTypes()->sortBy(
                fn (string $class) => $class::displayName(),
                descending: $sortDir === 'desc',
            );

            $query->orderBy(new FixedOrderExpression('type', $types->all()))
                ->orderBy('name', $sortDir)
                ->orderBy('handle', $sortDir);
        } else {
            $query->orderBy($orderBy, $sortDir);
            if ($orderBy === 'name') {
                $query->orderBy('handle', $sortDir);
            }
        }

        if ($searchTerm !== null && $searchTerm !== '') {
            $searchParams = $this->_getSearchParams($searchTerm);
            if ($searchParams !== []) {
                $query->where(function (Builder $query) use ($searchParams): void {
                    foreach ($searchParams as $param) {
                        $query->orWhere($param[0], $param[1], $param[2]);
                    }
                });
            }
        }

        $paginator = $query->paginate(
            perPage: $limit,
            pageName: $pageParam,
            page: $page,
        );
        $result = $paginator->getCollection();

        $tableData = [];
        $usageCounts = $this->fieldUsageCounts();

        foreach ($result as $item) {
            $field = $this->createField((array) $item);

            $tableData[] = [
                'id' => $field->id,
                'title' => t($field->name, category: 'site'),
                'translatable' => $field->getIsTranslatable(null)
                    ? ($field->getTranslationDescription(null) ?? t('This field is translatable.'))
                    : false,
                'searchable' => $field->searchable,
                'url' => $field->getCpEditUrl(),
                'handle' => $field->handle,
                'type' => [
                    'isMissing' => $field instanceof MissingField,
                    'label' => $field instanceof MissingField ? $field->expectedType : $field::displayName(),
                    'icon' => $field instanceof Iconic ? Icons::resolveIconData($field->getIcon()) : null,
                ],
                'usages' => isset($usageCounts[$field->id])
                    ? t('{count, number} {count, plural, =1{layout} other{layouts}}', [
                        'count' => $usageCounts[$field->id],
                    ])
                    : null,
            ];
        }

        $paginator->appends(request()->except($pageParam));

        $pagination = Arr::only($paginator->toArray(), [
            'total',
            'per_page',
            'current_page',
            'last_page',
            'next_page_url',
            'prev_page_url',
            'from',
            'to',
        ]);

        return [$pagination, $tableData];
    }

    /**
     * Returns the array of sql "like" params to be used in the 'where' param for the query.
     */
    /** @return list<array{string, 'ilike'|'like', string}> */
    private function _getSearchParams(string $term): array
    {
        $searchParams = ['name', 'handle', 'instructions', 'type'];
        $searchQueries = [];

        if ($term === '') {
            return $searchQueries;
        }

        $isPgqsl = DB::isPgsql();

        foreach ($searchParams as $param) {
            $searchQueries[] = [$param, $isPgqsl ? 'ilike' : 'like', '%'.$term.'%'];
        }

        return $searchQueries;
    }

    private function _createFieldQuery(): Builder
    {
        return DB::table(Table::FIELDS)
            ->select([
                'fields.id',
                'fields.dateCreated',
                'fields.dateUpdated',
                'fields.name',
                'fields.handle',
                'fields.context',
                'fields.instructions',
                'fields.searchable',
                'fields.translationMethod',
                'fields.translationKeyFormat',
                'fields.type',
                'fields.settings',
                'fields.uid',
            ])
            ->orderBy('fields.name')
            ->orderBy('fields.handle')
            ->whereNull('fields.dateDeleted')
            // Until the migration that adds them has run, Craft has to boot without them.
            ->when($this->hasTipAndWarningColumns(), fn (Builder $query) => $query->addSelect([
                'fields.tip',
                'fields.warning',
            ]));
    }

    /**
     * Returns whether the `fields` table has its `tip` and `warning` columns yet.
     *
     * @todo Remove after the next breakpoint.
     */
    private function hasTipAndWarningColumns(): bool
    {
        return (Cms::isInstalled() && ! Updates::isCraftUpdatePending())
            || DB::getReadSchemaBuilder()->hasColumn(Table::FIELDS, 'tip');
    }

    private function _createLayoutQuery(bool $withTrashed = false): Builder
    {
        return DB::table(Table::FIELDLAYOUTS)
            ->select([
                'id',
                'type',
                'config',
                'uid',
            ])
            ->unless(
                $withTrashed,
                fn (Builder $query) => $query->whereNull('dateDeleted'),
            );
    }

    /**
     * Returns a field model for a given UID
     */
    private function _getFieldModel(string $uid, bool $withTrashed = false): Models\Field
    {
        return Models\Field::withTrashed($withTrashed)
            ->where('uid', $uid)
            ->first() ?? new Models\Field;
    }
}
