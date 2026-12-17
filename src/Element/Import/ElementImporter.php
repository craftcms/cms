<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element\Import;

use Closure;
use CraftCms\Cms\Element\Concerns\HasStatuses;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\ImportableContainerPropertiesInterface;
use CraftCms\Cms\Element\Exceptions\InvalidElementException;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\ImportableElementContainerFieldInterface;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Import\Data\ItemPreview;
use CraftCms\Cms\Import\Data\MappingColumn;
use CraftCms\Cms\Import\Enums\ImportItemOutcome;
use CraftCms\Cms\Import\Enums\ItemPreviewResult;
use CraftCms\Cms\Import\Enums\MatchMode;
use CraftCms\Cms\Import\Importers\BaseImporter;
use CraftCms\Cms\Import\ImportHelper;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Validation\Rules\SiteRule;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Import;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * @phpstan-import-type ImportableProperty from ImportHelper
 *
 * @since 6.0.0
 */
abstract class ElementImporter extends BaseImporter
{
    /**
     * The incoming data key that decides whether an item is saved as an unpublished draft,
     * for element types that support drafts.
     */
    public const string SAVE_AS_DRAFT = 'saveAsDraft';

    public protected(set) ?Site $site = null;

    public protected(set) ?string $fieldLayout = null;

    /**
     * @var array<string, mixed>|null
     *
     * array => a tree keyed like $map (field handles, or layout element uids until prepareForImport()), mirroring $matchCriteria's shape (including a
     *  `fields` segment and provider/entry-type handle for each level of nesting). Since a
     *  container field (Matrix, Addresses) is the only kind of node in this tree that both
     *  has its own decision *and* may contain further nested container fields, each
     *  container field's own decision lives under a reserved `__keep__` leaf sitting
     *  alongside its children, e.g. `['outerMatrix' => ['__keep__' => true, 'someEntryType' =>
     *  ['fields' => ['innerMatrix' => ['__keep__' => false]]]]]`; a `true` leaf keeps that
     *  field's nested items missing from the incoming data instead of pruning them; a field
     *  with no `__keep__` entry is pruned (the default), matching how Craft already saves
     *  that field type outside of import;
     *
     *  null => nothing is kept; missing nested items are pruned for every field that supports it
     */
    public protected(set) ?array $keepMissingNestedElements = null;

    /**
     * @var array<string, mixed>|null
     *
     * Per-field import settings (e.g. what to do when an incoming file matches an existing asset),
     * as a tree mirroring $map's shape, with each field's settings keyed by setting name at its leaf,
     * e.g. `['myAssets' => ['fileConflict' => 'replace'], 'myMatrix' => ['someEntryType' => ['fields' => ['innerAssets' => [...]]]]]`.
     */
    public protected(set) ?array $fieldSettings = null;

    /** Whether rows create new elements, update the ones they match, or both. */
    public protected(set) MatchMode $matchMode = MatchMode::CreateAndUpdate;

    private ?ImportItemOutcome $lastItemOutcome = null;

    private ?int $lastItemElementId = null;

    #[Override]
    public static function getDefaultTransformer(): ?string
    {
        return ElementImportTransformer::class;
    }

    #[Override]
    public function settingsUi(): array
    {
        $availableSites = Sites::getEditableSites()
            ->map(fn ($item): array => ['label' => $item->name, 'value' => $item->handle])
            ->all();

        return [
            UiField::make(t('Site'), Choice::make('site')
                ->value($this->site->handle ?? Sites::getPrimarySite()->handle)
                ->options($availableSites))
                ->instructions(t('The site you want to import the data into'))
                ->required(),
        ];
    }

    #[Override]
    public function refreshSettingsUi(array $settings): void
    {
        if (array_key_exists('site', $settings)) {
            $this->site($settings['site']);
        }
        if (array_key_exists('fieldLayout', $settings)) {
            $this->fieldLayout($settings['fieldLayout']);
        }
    }

    /**
     * Resolves and sets the target site from a Site instance, id, handle, or uid.
     * Defaults to the primary site if null.
     *
     * @param  string|int|Site|null  $site  The site instance, ID, handle, uid, or null.
     */
    public function site(string|int|Site|null $site): self
    {
        $resolved = $site === null ? Sites::getPrimarySite() : Sites::resolveSite($site);

        if ($resolved === null) {
            throw new InvalidArgumentException(is_numeric($site)
                ? "No site found with ID: $site"
                : "No site found with handle or UID: \"$site\".");
        }

        $this->site = $resolved;

        return $this;
    }

    /**
     * Resolves and sets the fieldLayout property from a FieldLayout instance, id, or uid/type string into UID/type string.
     *
     * @param  string|int|FieldLayout|null  $value  The field layout instance, ID, uid, type, or null.
     */
    public function fieldLayout(string|int|FieldLayout|null $value): self
    {
        if ($value === null) {
            $this->fieldLayout = null;

            return $this;
        }

        $fieldLayout = self::normalizeFieldLayout($value);

        if ($fieldLayout === null) {
            throw new InvalidArgumentException(is_numeric($value)
                ? "No field layout found with ID: $value"
                : "No field layout found with UID or Type of: \"$value\".");
        }

        // if the field layout is saved in the database, then it has an ID and therefore persistent UID;
        // otherwise, it's the default layout and we need to use the type
        $this->fieldLayout = $fieldLayout->id ? $fieldLayout->uid : $fieldLayout->type;

        return $this;
    }

    /**
     * Gives an importer whose field layout isn't chosen by the user a chance to resolve one.
     *
     * Called once the importer has been built from a step's settings. Most element types
     * resolve their layout from a setting (an entry type, a volume), so the default does
     * nothing; override it where the layout is fixed for the element type instead.
     */
    public function resolveDefaultFieldLayout(): void {}

    /**
     * Sets the container field handles that should keep nested elements missing from the
     * incoming data instead of pruning them, and returns the current instance.
     *
     * @param  array<int|string, mixed>|null  $keepMissingNestedElements  The field handles to keep, either as the nested
     *                                                                    `__keep__`-leaf tree (matching $matchCriteria's
     *                                                                    shape) or a flat list of dot-notation handles to keep.
     */
    public function keepMissingNestedElements(?array $keepMissingNestedElements = null): self
    {
        if ($keepMissingNestedElements !== null) {
            $keepMissingNestedElements = ImportHelper::decodeRecursive($keepMissingNestedElements);

            if (array_is_list($keepMissingNestedElements)) {
                $keepMissingNestedElements = Arr::undot(array_fill_keys(
                    array_map(fn ($handle): string => $handle.'.__keep__', $keepMissingNestedElements),
                    true
                ));
            }

            $this->keepMissingNestedElements = $keepMissingNestedElements;
        }

        return $this;
    }

    /**
     * Sets the per-field import settings, and returns the current instance.
     *
     * @param  array<string, mixed>|null  $fieldSettings
     */
    public function fieldSettings(?array $fieldSettings = null): self
    {
        $this->fieldSettings = $fieldSettings;

        return $this;
    }

    /**
     * Sets whether rows create new elements, update the ones they match, or both, and returns
     * the current instance.
     */
    public function matchMode(MatchMode|string|null $matchMode): self
    {
        $this->matchMode = $matchMode instanceof MatchMode
            ? $matchMode
            : (MatchMode::tryFrom((string) $matchMode) ?? MatchMode::CreateAndUpdate);

        return $this;
    }

    #[Override]
    protected static function settingNames(): array
    {
        return [...parent::settingNames(), 'site', 'fieldLayout', 'keepMissingNestedElements', 'fieldSettings', 'matchMode'];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        $validateMap = fn ($attribute, $value, Closure $fail, Validator $validator): bool => static::validateMap($value, $attribute, $fail, $validator);

        return array_merge(parent::getSettingsRules(), [
            // matchCriteria and clearableItems are keyed like the map
            'settings.map' => ['array', $validateMap],
            'settings.matchCriteria' => ['nullable', 'array', $validateMap],
            'settings.clearableItems' => ['nullable', 'array', $validateMap],
            'settings.fieldLayout' => fn ($attribute, $value, Closure $fail, Validator $validator): bool => static::validateFieldLayout($value, $attribute, $fail, $validator),
            'settings.site' => ['required', new SiteRule],
            'settings.keepMissingNestedElements' => ['nullable', 'array'],
            'settings.fieldSettings' => ['nullable', 'array'],
            'settings.matchMode' => ['nullable', Rule::enum(MatchMode::class)],
        ]);
    }

    #[Override]
    public static function getSettingsMessages(): array
    {
        return array_merge(parent::getSettingsMessages(), [
            'settings.site.required' => t('Site must be provided.'),
        ]);
    }

    #[Override]
    public function toArrayData(): array
    {
        $data = parent::toArrayData();
        $data['settings']['site'] = $this->site?->handle;
        $data['settings']['fieldLayout'] = $this->fieldLayout;
        $data['settings']['keepMissingNestedElements'] = $this->keepMissingNestedElements;
        $data['settings']['fieldSettings'] = $this->fieldSettings;
        $data['settings']['matchMode'] = $this->matchMode->value;

        return $data;
    }

    /**
     * Validates that the given field layout is a valid FieldLayout instance, numeric ID, UID, or element-type string.
     */
    public static function validateFieldLayout(mixed $value, string $attribute, Closure $fail, Validator $validator): bool
    {
        // if we don't have a UID, then the config is coming from the CLI or a registered import plan and won't have a fieldLayout
        if (! isset($validator->getData()['uid'])) {
            return true;
        }

        // can't be empty
        if (empty($value)) {
            $fail($attribute, t('Field layout must be provided.'));

            return false;
        }

        // has to exist (never create a layout as a side effect of validation)
        if (self::normalizeFieldLayout($value) === null) {
            $fail($attribute, t('No field layout found for “{fieldLayout}”.', [
                'fieldLayout' => $value,
            ]));

            return false;
        }

        return true;
    }

    #[Override]
    public static function validateMap(mixed $value, string $attribute, Closure $fail, Validator $validator, array $params = []): bool
    {
        if (! is_array($value)) {
            return true;
        }

        // in case of an element importer, the $params might contain the field this map partial is for
        // if $params is empty, then we're validating the whole map against the importer's field layout
        if (! empty($params['field'])) {
            $field = $params['field'];

            if ($field instanceof ImportableElementContainerFieldInterface) {
                $field->validateMapping($value, $attribute, $fail, $validator, $params);
            }

            return true;
        }

        $fieldLayout = $validator->getData()['settings']['fieldLayout'] ?? null;

        // a missing or unknown field layout is reported by the fieldLayout rule
        if (! is_string($fieldLayout) && ! is_int($fieldLayout)) {
            return true;
        }

        ImportHelper::validateMappingTree($value, self::normalizeFieldLayout($fieldLayout), $attribute, $fail, $validator);

        return true;
    }

    #[Override]
    public function prepareForImport(): void
    {
        parent::prepareForImport();

        if ($this->keepMissingNestedElements !== null) {
            $this->keepMissingNestedElements = $this->resolveMappingKeys($this->keepMissingNestedElements);
        }

        if ($this->fieldSettings !== null) {
            $this->fieldSettings = $this->resolveMappingKeys($this->fieldSettings);
        }
    }

    #[Override]
    public function uidMappingKeys(array $tree): array
    {
        $tree = ImportHelper::uidMappingKeys($tree, self::normalizeFieldLayout($this->fieldLayout));
        $targetClass = static::targetClass();

        if (! is_subclass_of($targetClass, ImportableContainerPropertiesInterface::class)) {
            return $tree;
        }

        foreach (ImportHelper::getImportableContainerProperties($this) as $prop) {
            if (is_array($tree[$prop['name']] ?? null)) {
                $tree[$prop['name']] = ImportHelper::uidMappingKeys(
                    $tree[$prop['name']],
                    $targetClass::getFieldLayoutForProperty($prop['name']),
                );
            }
        }

        return $tree;
    }

    #[Override]
    public function resolveMappingKeys(array $tree): array
    {
        $tree = ImportHelper::resolveMappingKeys($tree, self::normalizeFieldLayout($this->fieldLayout));

        // a container property (e.g. a user's addresses) has its own field layout, so its keys are resolved against that
        $targetClass = static::targetClass();

        if (! is_subclass_of($targetClass, ImportableContainerPropertiesInterface::class)) {
            return $tree;
        }

        foreach (ImportHelper::getImportableContainerProperties($this) as $prop) {
            if (is_array($tree[$prop['name']] ?? null)) {
                $tree[$prop['name']] = ImportHelper::resolveMappingKeys(
                    $tree[$prop['name']],
                    $targetClass::getFieldLayoutForProperty($prop['name']),
                );
            }
        }

        return $tree;
    }

    #[Override]
    public function getDestinationCols(): array
    {
        // attribute mapping - get all importable properties that apply to the current settings,
        // except those that are not supposed to be available for UI mapping
        $props = array_filter($this->getAvailableProperties(), fn (array $prop): bool => empty($prop['excludeFromUiMapping']));

        $propertyCols = array_values(array_map(fn (array $prop): MappingColumn => MappingColumn::make(
            handle: $prop['name'],
            label: $prop['label'],
            isContainer: $prop['isContainer'],
            canBeMatchCriteria: $prop['canBeMatchCriteria'],
            canBeCleared: $prop['canBeCleared'],
            canBeSet: $prop['canBeSet'],
            isProperty: true,
            // properties declared outside ImportHelper may carry no icon
            icon: $prop['icon'] ?? null,
            defaultValueInput: $prop['defaultValueInput'] ?? null,
            required: $prop['required'] ?? null,
            importSettings: $prop['importSettings'] ?? null,
        ), $props));

        if ($this->fieldLayout === null) {
            return $propertyCols;
        }

        $fieldLayout = self::normalizeFieldLayout($this->fieldLayout);

        $fieldLayoutCols = ImportHelper::getDestinationColsForFieldLayout($fieldLayout);

        return array_merge($propertyCols, $fieldLayoutCols);
    }

    /**
     * Returns the target class’s importable properties that apply to the current settings.
     *
     * @return list<ImportableProperty> $props
     */
    public function getAvailableProperties(): array
    {
        $props = array_values(array_filter(
            ImportHelper::getImportableProperties($this),
            $this->isPropertyAvailable(...),
        ));

        // saving as an unpublished draft isn't an element property, it decides how the element gets saved
        if (static::targetClass()::hasDrafts()) {
            $props[] = [
                'property' => self::SAVE_AS_DRAFT,
                'name' => self::SAVE_AS_DRAFT,
                'label' => t('Save as unpublished draft'),
                'excludeFromUiMapping' => false,
                'isContainer' => false,
                'canBeMatchCriteria' => false,
                'canBeCleared' => false,
                'canBeSet' => true,
                'isList' => false,
                'icon' => Lightswitch::icon(),
                'defaultValue' => false,
                'trait' => null,
            ];
        }

        return $props;
    }

    /**
     * Returns whether the given importable property applies to the current settings.
     *
     * @param  ImportableProperty  $prop
     */
    protected function isPropertyAvailable(array $prop): bool
    {
        // trait-provided properties are opt-in; statuses apply to all elements
        return $prop['trait'] === null || $prop['trait'] === HasStatuses::class;
    }

    #[Override]
    public function getSourceDataCols(): ?array
    {
        // a config can be saved before its source is chosen, and the map screen still renders
        if ($this->source === null) {
            return [];
        }

        return $this->withLocalFile(fn (string $filePath) => Import::getDataHeadings($filePath, $this));
    }

    /**
     * Imports an item into the element it matches or a new one, returning that element, or `null` when the match mode
     * leaves the item out.
     *
     * @param  array<string, mixed>  $data
     */
    #[Override]
    public function importItem(array $data): ?ElementInterface
    {
        $this->lastItemOutcome = null;
        $this->lastItemElementId = null;
        $prepared = $this->prepareItem($data);

        if ($prepared === null) {
            return null;
        }

        ['element' => $element, 'hasChanges' => $hasChanges, 'createDraft' => $createDraft, 'publishDraft' => $publishDraft] = $prepared;

        if (! $hasChanges) {
            $this->lastItemOutcome = ImportItemOutcome::Unchanged;
            $this->lastItemElementId = $element->getCanonicalId();

            return $element;
        }

        $this->useValidationScenario($element, $prepared['staysDraft']);

        $fieldLayout = $element->getFieldLayout();
        $restoreKeepFlagFields = $this->collectAndEnableKeepFields($fieldLayout, $fieldLayout, null, null, null);

        try {
            $saved = $createDraft
                ? Drafts::saveElementAsDraft($element)
                : Elements::saveElement($element);

            if (! $saved) {
                throw new InvalidElementException(
                    $element,
                    'Unable to save element being imported (elementId: '.($element->id ?? 'new').'): '.implode(' ', self::describeErrors($element)),
                );
            }
        } finally {
            foreach ($restoreKeepFlagFields as $field) {
                $field->setKeepMissingNestedElements(false);
            }
        }

        if ($publishDraft) {
            $element = Drafts::applyDraft($element);
        }

        $this->lastItemOutcome = $prepared['isNew'] ? ImportItemOutcome::Created : ImportItemOutcome::Updated;
        // a draft is recorded as the element it's a draft of, which is what's listed and linked to
        $this->lastItemElementId = $element->getCanonicalId();

        return $element;
    }

    /**
     * Returns what the last call to `importItem()` did with its item, if it imported one.
     */
    public function lastItemOutcome(): ?ImportItemOutcome
    {
        return $this->lastItemOutcome;
    }

    /**
     * Returns the element the last call to `importItem()` imported its item into, if it imported one.
     */
    public function lastItemElementId(): ?int
    {
        return $this->lastItemElementId;
    }

    /**
     * Returns what importing an item would do, without saving anything: the element it would create or update, with
     * the item's values set on it, and whether that element would pass validation.
     *
     * @param  array<string, mixed>  $data  The item, as `Import::importItem()` hands it to `importItem()`.
     */
    public function previewItem(array $data): ItemPreview
    {
        $prepared = $this->prepareItem($data);
        $matchCriteria = is_array($data['matchCriteria'] ?? null) ? $data['matchCriteria'] : [];

        if ($prepared === null) {
            return new ItemPreview(ItemPreviewResult::Skip, null, $matchCriteria);
        }

        $element = $prepared['element'];
        $result = match (true) {
            $prepared['isNew'] => ItemPreviewResult::New,
            $prepared['hasChanges'] => ItemPreviewResult::Update,
            default => ItemPreviewResult::Unchanged,
        };

        if ($result !== ItemPreviewResult::Unchanged) {
            $this->useValidationScenario($element, $prepared['staysDraft']);

            if (! $element->validate()) {
                return new ItemPreview(ItemPreviewResult::Problem, $element, $matchCriteria, self::describeErrors($element));
            }
        }

        return new ItemPreview($result, $element, $matchCriteria, alwaysSaved: $prepared['alwaysSaved']);
    }

    /**
     * Finds the element an item goes into and sets the item's values on it, or returns `null` when the plan doesn't
     * create or update the element the item matches.
     *
     * @param  array<string, mixed>  $data
     *                                      `alwaysSaved` holds the labels of the container properties the item fills on an existing element, which save it
     *                                      whether or not anything in them changes.
     * @return array{element: ElementInterface, isNew: bool, hasChanges: bool, alwaysSaved: list<string>, createDraft: bool, publishDraft: bool, staysDraft: bool}|null
     */
    private function prepareItem(array $data): ?array
    {
        // figure out if we're adding or updating
        $element = $this->getRootElement($data);

        // a row the plan doesn't create or update is left out
        if (! $this->matchMode->imports($element->id !== null)) {
            return null;
        }

        $element->markAsImporting();

        $item = Import::processData($this, $data, $element);

        $isNew = $element->id === null;

        // the draft flag only counts when it's present, so plans that don't map it never publish an unpublished draft they match
        $draftFlag = Arr::pull($item, self::SAVE_AS_DRAFT);
        $hasDraftFlag = $draftFlag !== null && static::targetClass()::hasDrafts();
        $saveAsDraft = $hasDraftFlag && filter_var($draftFlag, FILTER_VALIDATE_BOOL);

        // an existing non-draft element is always updated in place, regardless of the flag
        $createDraft = $isNew && $saveAsDraft;
        $publishDraft = $hasDraftFlag && ! $saveAsDraft && $element->getIsUnpublishedDraft();

        // normalization and validation of attributes happens in the transformer and in the setAttributesForImport() method
        $attributeHandles = $element->attributes();

        // get a list of container properties
        $containerProps = ImportHelper::getImportableContainerProperties($this);
        // and deduce attributes from those
        $containerAttributes = array_column($containerProps, 'name');

        // $fieldHandles has custom and native fields - basically all field layout elements
        $fieldHandles = array_diff(array_keys($item), $attributeHandles, $containerAttributes, ImportHelper::RESERVED_DATA_KEYS);

        $attributes = Arr::only($item, $attributeHandles);
        $fields = Arr::only($item, $fieldHandles);

        // If any container property has data present in $item, treat the element as changed
        // (there's no cheap/reliable way to diff this,
        // plus the container handling may depend on the parent being re-saved, like it does for User addresses)
        $filledContainerLabels = collect($containerProps)
            ->filter(fn ($prop): bool => isset($item[$prop['name']]))
            ->map(fn ($prop): string => t($prop['label']))
            ->values()
            ->all();
        $hasContainerData = $filledContainerLabels !== [];

        // no need to snapshot old values when the element will be saved unconditionally anyway
        $skipChangeDetection = $isNew || $hasContainerData;
        $oldAttributeValues = $skipChangeDetection ? [] : $this->snapshotAttributeValues($element, array_keys($attributes));
        $oldFieldValues = $skipChangeDetection ? [] : $this->snapshotFieldValues($element, array_keys($fields));

        if (! empty($attributes)) {
            $this->setAttributesForImport($element, $attributes, $item);
        }

        if (! empty($fields)) {
            $fields = $this->normalizeFields($element, $fields);
            $element->setFieldValues($fields);
        }

        // attributes that are containers need special processing
        foreach ($containerProps as $prop) {
            if (isset($item[$prop['name']]) && $element instanceof ImportableContainerPropertiesInterface) {
                $element->importIntoContainerAttribute($prop, $item, $this);
            }
        }

        // A container field whose nested element doesn't exist yet can serialize identically before
        // and after the incoming value is set (ContentBlock::serializeValue() returns null while the
        // block has no id), so the diff below can't see the new content. Treat incoming data for a
        // container field that's currently empty as a change.
        $hasNewContainerFieldData = ! $skipChangeDetection
            && $this->hasNewContainerFieldData($element, $fields, $oldFieldValues);

        $hasChanges = $skipChangeDetection
            || $publishDraft
            || $hasNewContainerFieldData
            || $this->attributeValuesChanged($element, $oldAttributeValues)
            || $this->fieldValuesChanged($element, $oldFieldValues)
            || $this->hasPendingChanges($element);

        return [
            'element' => $element,
            'isNew' => $isNew,
            'hasChanges' => $hasChanges,
            'alwaysSaved' => $isNew ? [] : $filledContainerLabels,
            'createDraft' => $createDraft,
            'publishDraft' => $publishDraft,
            // a draft that stays a draft only needs to meet the essentials, like a draft saved from the control panel
            'staysDraft' => $createDraft || ($element->getIsUnpublishedDraft() && ! $publishDraft),
        ];
    }

    /**
     * Returns an element's validation errors, with those of the elements nested in it saying where they are,
     * e.g. “Content › Step group 3: The title field is required.”
     *
     * @return list<string>
     */
    public static function describeErrors(ElementInterface $element): array
    {
        return array_map(
            fn (array $error): string => ($error['path'] === [] ? '' : implode(' › ', $error['path']).': ').$error['message'],
            self::listErrors($element),
        );
    }

    /**
     * Returns an element's validation errors, each with where it is as labels, e.g. `['Content', 'Step group 3']`.
     *
     * @return list<array{path: list<string>, message: string}>
     */
    public static function listErrors(ElementInterface $element): array
    {
        $errors = [];

        foreach (self::collectErrors($element) as $error) {
            $errors[implode(' › ', $error['path']).'|'.$error['message']] ??= [
                'path' => $error['path'],
                'message' => $error['message'],
            ];
        }

        return array_values($errors);
    }

    /**
     * Returns an element's validation errors by the path of the field they're about, including the fields of elements
     * nested inline in its fields. Those nested in fields that show them as cards are on the field, saying where they
     * are in it, e.g. “Step group 3: The title field is required.”
     *
     * @return array<string, list<string>>
     */
    public static function errorsByField(ElementInterface $element): array
    {
        $errors = [];

        foreach (self::collectErrors($element) as $error) {
            $errors[implode('.', $error['at'])][] = ($error['within'] === [] ? '' : implode(' › ', $error['within']).': ').$error['message'];
        }

        return array_map(fn (array $messages): array => array_values(array_unique($messages)), $errors);
    }

    /**
     * Each error, with where it is as labels (`path`), the path of the field in the element's form it's shown on
     * (`at`), and where it is within that field as labels (`within`).
     *
     * @return list<array{path: list<string>, at: list<string>, within: list<string>, message: string}>
     */
    private static function collectErrors(ElementInterface $element): array
    {
        $errors = $element->errors()->getMessages();
        $nestedErrors = [];

        foreach (array_keys($errors) as $key) {
            $handle = Str::before(Str::before($key, '['), '.');
            $nestedErrors[$handle] ??= self::nestedErrors($element, $handle);
        }

        $collected = [];

        foreach ($errors as $key => $messages) {
            // a nested element's errors are copied onto its owner as `fieldHandle[key].attribute`, or summed up under
            // the field's handle, without saying which element they're from, so they're described from the element instead
            if (str_contains($key, '[') || ($nestedErrors[$key] ?? []) !== []) {
                continue;
            }

            foreach ($messages as $message) {
                $collected[] = ['path' => [], 'at' => [$key], 'within' => [], 'message' => $message];
            }
        }

        return array_merge($collected, ...array_values($nestedErrors));
    }

    /**
     * @return list<array{path: list<string>, at: list<string>, within: list<string>, message: string}>
     */
    private static function nestedErrors(ElementInterface $element, string $handle): array
    {
        $field = $element->getFieldLayout()?->getFieldByHandle($handle);

        if ($field === null) {
            return [];
        }

        $value = $element->getFieldValue($handle);
        $nestedElements = match (true) {
            $value instanceof ElementQueryInterface => $value->getResultOverride() ?? [],
            $value instanceof Collection => $value->all(),
            default => [],
        };
        // the identities of the elements the field shows with their own fields, which their fields' paths go through
        $inline = $field instanceof Matrix ? $field->inlineEntries($element) : null;
        $collected = [];

        foreach (array_values($nestedElements) as $i => $nested) {
            if (! $nested instanceof ElementInterface || $nested->errors()->isEmpty()) {
                continue;
            }

            $label = $nested->title ?: sprintf('%s %d', $nested instanceof Entry ? $nested->getType()->getUiLabel() : $nested::displayName(), $i + 1);
            $identity = $inline === null ? false : array_search($nested, $inline, true);

            foreach (self::collectErrors($nested) as $error) {
                $collected[] = [
                    'path' => [$field->getUiLabel(), $label, ...$error['path']],
                    'message' => $error['message'],
                    ...($identity === false
                        ? ['at' => [$handle], 'within' => [$label, ...$error['path']]]
                        : ['at' => [$handle, 'entries', (string) $identity, ...self::formPath($nested, $error['at'])], 'within' => $error['within']]),
                ];
            }
        }

        return $collected;
    }

    /**
     * Returns the path of an element's field in its form, which has its custom fields under `fields`.
     *
     * @param  list<string>  $path
     * @return list<string>
     */
    private static function formPath(ElementInterface $element, array $path): array
    {
        return $element->getFieldLayout()?->getFieldByHandle($path[0]) !== null ? ['fields', ...$path] : $path;
    }

    private function useValidationScenario(ElementInterface $element, bool $staysDraft): void
    {
        if (! $staysDraft && $element->enabled && $element->getEnabledForSite()) {
            $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        } else {
            $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        }
    }

    /**
     * Resolves a FieldLayout instance, numeric ID, UID, or element-type string to a FieldLayout, or null if not found.
     * A null value resolves to null.
     */
    private static function normalizeFieldLayout(string|int|FieldLayout|null $value): ?FieldLayout
    {
        return match (true) {
            $value instanceof FieldLayout => $value,
            $value === null => null,
            is_numeric($value) => Fields::getLayoutById((int) $value),
            // only an element type can fall back to its (unsaved) default layout
            default => Fields::getLayoutByUid($value) ?? Fields::getLayoutByType($value, create: is_a($value, ElementInterface::class, true)),
        };
    }

    /**
     * Prepares a new element instance for import.
     *
     * @param  array<string, mixed>  $data
     */
    public function prepareNewRootElementForImport(array &$data, ?ElementInterface $element = null): ElementInterface
    {
        $element ??= new ($this::targetClass());

        // ensure site is set
        $element->siteId = $this->site->id;

        return $element;
    }

    /**
     * Prepare the element query that searches for the root element we're importing into
     */
    public function prepareRootElementImportQuery(ElementInterface $element, ElementQueryInterface $query): ElementQueryInterface
    {
        // by default, we don't need to adjust the element query
        return $query;
    }

    /**
     * Sets element's importable attributes.
     * We're passing all the data as a 3rd parameter as it might be needed in some cases.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $data
     */
    public function setAttributesForImport(ElementInterface $element, array $attributes, array $data): void
    {
        // the ID and UID can only be used to match on, we cannot have them be set via the import
        unset($attributes['id'], $attributes['uid']);

        // by default, simply set the attributes
        $element->setAttributesFromRequest($attributes);
    }

    #[Override]
    public static function isElementImporter(): bool
    {
        return true;
    }

    /**
     * Recursively walks a field layout's container fields (and, for each one, the field layouts of
     * every provider it offers, e.g. a Matrix field's entry types) looking for fields opted in to
     * keeping missing nested elements via `keepMissingNestedElements`, enabling each one it finds.
     *
     * Fields are resolved strictly through the given `FieldLayout` object (never via a direct
     * lookup like `Fields::getFieldById()`), so the instance mutated here is the exact same one
     * the real, recursive `Elements::saveElement()` cascade will encounter later.
     *
     * @return ImportableElementContainerFieldInterface[]
     */
    private function collectAndEnableKeepFields(
        ?FieldLayout $rootFieldLayout,
        ?FieldLayout $fieldLayout,
        ?FieldInterface $ownerField,
        mixed $provider,
        ?string $prefix,
    ): array {
        if (! $fieldLayout || empty($this->keepMissingNestedElements)) {
            return [];
        }

        $restoreKeepFlagFields = [];

        foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
            $field = $layoutElement->getField();

            if (! $field instanceof ImportableElementContainerFieldInterface) {
                continue;
            }

            // The keep tree is keyed by the names the mapping screen generates, so ask the same
            // helper the UI does rather than assuming a [handle][providerHandle][fields] shape -
            // a content block is its own layout provider, which that assumption would spell twice.
            // Those names use uids, but prepareForImport() has already replaced them with handles.
            $prefixedHandle = ImportHelper::prefixedHandleForMapping(
                $layoutElement->uid ?? $layoutElement->attribute(),
                $ownerField,
                $field,
                $fieldLayout,
                $provider,
                $prefix,
            );
            $path = self::resolveMappingPath(Arr::bracketsToArray($prefixedHandle), $rootFieldLayout);

            // nothing below this field is kept, so there's no need to look any deeper
            if (! Arr::has($this->keepMissingNestedElements, $path)) {
                continue;
            }

            if ($field->canKeepMissingNestedElements()) {
                // loose cast: a real checkbox submission survives as int 1/0 (or even the
                // string "1"/"0") after json_decode(), not strictly bool true/false
                $shouldKeep = (bool) Arr::get($this->keepMissingNestedElements, "$path.__keep__");

                if ($shouldKeep) {
                    $field->setKeepMissingNestedElements(true);
                    $restoreKeepFlagFields[] = $field;
                }
            }

            foreach ($field->getFieldLayoutProviders() as $nestedProvider) {
                $restoreKeepFlagFields = [
                    ...$restoreKeepFlagFields,
                    ...$this->collectAndEnableKeepFields($rootFieldLayout, $nestedProvider->getFieldLayout(), $field, $nestedProvider, $prefixedHandle),
                ];
            }
        }

        return $restoreKeepFlagFields;
    }

    /**
     * Converts a mapping path from the mapping screen (which uses uids) into the dot-notation path the import uses (which uses handles).
     *
     * @param  list<string>  $path
     */
    private static function resolveMappingPath(array $path, ?FieldLayout $fieldLayout): string
    {
        $tree = [];
        Arr::set($tree, implode('.', $path), true);

        return (string) array_key_first(Arr::dot(ImportHelper::resolveMappingKeys($tree, $fieldLayout)));
    }

    /**
     * Snapshots the element's current values for the given attribute handles.
     *
     * @param  list<string>  $handles
     * @return array<string, mixed>
     */
    private function snapshotAttributeValues(ElementInterface $element, array $handles): array
    {
        $values = [];

        foreach ($handles as $handle) {
            $values[$handle] = $element->$handle;
        }

        return $values;
    }

    /**
     * Snapshots the element's current serialized values for the given field handles.
     *
     * @param  list<string>  $handles
     * @return array<string, mixed>
     */
    private function snapshotFieldValues(ElementInterface $element, array $handles): array
    {
        $fieldLayout = $element->getFieldLayout();
        $values = [];

        foreach ($handles as $handle) {
            $field = $fieldLayout?->getFieldByHandle($handle);
            if (! $field) {
                continue;
            }
            $values[$handle] = $field->serializeValue($element->getFieldValue($handle), $element);
        }

        return $values;
    }

    /**
     * Compares the given old attribute values against the element's current values.
     *
     * @param  array<string, mixed>  $oldValues
     */
    private function attributeValuesChanged(ElementInterface $element, array $oldValues): bool
    {
        return array_any($oldValues, fn ($oldValue, $handle): bool => $oldValue != $element->$handle);
    }

    /**
     * Returns whether the import left the element with a change that only takes effect when it's saved, which
     * comparing its attribute and field values can't see.
     */
    protected function hasPendingChanges(ElementInterface $element): bool
    {
        return false;
    }

    /**
     * Returns whether the incoming data fills a container field that the element has no nested
     * elements for yet - a case comparing serialized values can't detect.
     *
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $oldValues
     */
    private function hasNewContainerFieldData(ElementInterface $element, array $fields, array $oldValues): bool
    {
        $fieldLayout = $element->getFieldLayout();

        if (! $fieldLayout) {
            return false;
        }

        foreach ($fields as $handle => $value) {
            if (! self::hasValue($value) || ! empty($oldValues[$handle])) {
                continue;
            }

            if ($fieldLayout->getFieldByHandle((string) $handle) instanceof ImportableElementContainerFieldInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns whether incoming data holds any value at all: a mapped container field the row has
     * no data for still comes through as its nested elements' shape, with every value null.
     */
    private static function hasValue(mixed $value): bool
    {
        return is_array($value)
            ? array_any($value, self::hasValue(...))
            : $value !== null && $value !== '';
    }

    /**
     * Compares the given old serialized field values against the element's current values.
     *
     * @param  array<string, mixed>  $oldValues
     */
    private function fieldValuesChanged(ElementInterface $element, array $oldValues): bool
    {
        $fieldLayout = $element->getFieldLayout();

        foreach ($oldValues as $handle => $oldValue) {
            $field = $fieldLayout?->getFieldByHandle($handle);
            $newValue = $field
                ? $field->serializeValue($element->getFieldValue($handle), $element)
                : $element->getFieldValue($handle);

            // using !== cause the order of the keys is important here
            if ($oldValue !== $newValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prepares a new element or looks up an existing one via a match criteria query, applying site ID.
     *
     * @param  array<string, mixed>  $data
     */
    private function getRootElement(array &$data): ElementInterface
    {
        // figure out if we're adding or editing
        $element = $this->prepareNewRootElementForImport($data);

        // if we don't have matchCriteria, then return a new Element
        if (empty($data['matchCriteria'])) {
            return $element;
        }

        if (is_array($data['matchCriteria'])) {
            // only canonical elements and unpublished drafts can be imported into,
            // preferring a canonical element when both match;
            // drafts of an existing element are left alone
            $query = $element::find()
                ->drafts(null)
                ->draftOf(false)
                ->status(null)
                ->orderBy(new Expression(sprintf(
                    'CASE WHEN %s IS NULL THEN 0 ELSE 1 END',
                    DB::connection()->getQueryGrammar()->wrap('elements.draftId'),
                )));

            // give element a chance to adjust the query
            $query = $this->prepareRootElementImportQuery($element, $query);

            // by now the match criteria from various sources (ui, config, transformer) should have been merged,
            // and the values from incoming data should have been applied to it
            $criteria = $data['matchCriteria'];

            Typecast::configure($query, $criteria);

            // ensure we use the config's siteId, not one from the matchCriteria
            // that's why we haven't set it earlier on
            $query->siteId = $this->site?->id;

            // return found or new element
            return $query->one() ?? $element;
        }

        // return new element
        return $element;
    }

    /**
     * Runs each field's `normalizeValueForImport()` over the incoming field data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeFields(ElementInterface $rootElement, array $data): array
    {
        $fieldLayout = $rootElement->getFieldLayout();

        if (! $fieldLayout) {
            return $data;
        }

        foreach ($data as $handle => $value) {
            $field = $fieldLayout->getFieldByHandle($handle);
            // if we don't have a field, we don't have to worry about extra normalization, so carry on
            if (! $field) {
                continue;
            }

            $data[$handle] = ImportHelper::normalizeFieldValueForImport($field, $value, $this, $rootElement, $this->fieldSettings[$handle] ?? []);
        }

        return $data;
    }
}
