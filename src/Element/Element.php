<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use ArrayIterator;
use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Exceptions\InvalidCallException;
use CraftCms\Cms\Component\Exceptions\UnknownPropertyException;
use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Concerns\LegacyConstants;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\Gql\Attributes\Gql;
use CraftCms\Cms\Support\Attributes\Importable as ImportableAttribute;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Utils;
use CraftCms\Cms\Twig\AllowableInSandbox;
use CraftCms\Cms\Twig\Attributes\AllowedInSandbox;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTimeInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator as LaravelValidator;
use Override;
use Throwable;
use Traversable;
use Yiisoft\Arrays\ArrayableTrait;

use function CraftCms\Cms\t;

/**
 * Element is the base class for classes representing elements in terms of objects.
 *
 * @property ElementRules<static> $ruleset
 *
 * @since 6.0.0
 */
#[Ruleset(ElementRules::class)]
abstract class Element extends Component implements AllowableInSandbox, ElementInterface
{
    use ArrayableTrait {
        toArray as traitToArray;
    }
    use Concerns\Cacheable;
    use Concerns\DisplayedInIndex;
    use Concerns\Draftable;
    use Concerns\Eagerloadable;
    use Concerns\Exportable;
    use Concerns\HasActions;
    use Concerns\HasAuthorization;
    use Concerns\HasCanonical;
    use Concerns\HasControlPanelUI;
    use Concerns\HasCustomFields;
    use Concerns\HasDeletionBlockers;
    use Concerns\HasGqlType;
    use Concerns\HasLifecycleHooks;
    use Concerns\HasPreviewTargets;
    use Concerns\HasRoutesAndUrls;
    use Concerns\HasSources;
    use Concerns\HasStatuses;
    use Concerns\HasThumbnails;
    use Concerns\Localizable;
    use Concerns\Queryable;
    use Concerns\Renderable;
    use Concerns\Revisionable;
    use Concerns\Searchable;
    use Concerns\Structurable;
    use Concerns\TracksChanges;
    use LegacyConstants;

    /**
     * @since 3.3.6
     */
    public const string HOMEPAGE_URI = '__home__';

    /**
     * @var int|null The element's ID
     */
    #[AllowedInSandbox]
    #[ImportableAttribute('id', 'ID', canBeCleared: false, canBeSet: false)]
    public ?int $id = null;

    /**
     * @var string|null The element’s temporary ID (only used if the element’s URI format contains {id})
     */
    public ?string $tempId = null;

    /**
     * @var string|null The element’s UID
     */
    #[AllowedInSandbox]
    #[ImportableAttribute('uid', 'UID', canBeCleared: false, canBeSet: false)]
    public ?string $uid = null;

    /**
     * @var int|null The ID of the element’s record in the `elements_sites` table
     *
     * @since 3.5.2
     */
    public ?int $siteSettingsId = null;

    /**
     * @var string|null The element’s title
     */
    #[AllowedInSandbox]
    // importing is handled via native field
    #[ElementProperty(ElementPropertyType::String, 'The {element}’s title.', nullable: true, readable: true)]
    public ?string $title = null;

    /**
     * @var string|null The element’s slug
     */
    #[AllowedInSandbox]
    #[ImportableAttribute('slug', 'Slug')]
    #[ElementProperty(ElementPropertyType::String, 'The {element}’s slug.', nullable: true, readable: true)]
    #[Gql(write: false)]
    public ?string $slug = null;

    /**
     * @var DateTimeInterface|null The date that the element was created
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::DateTime, 'The date the {element} was created.', readable: true, writable: false)]
    public ?DateTimeInterface $dateCreated = null;

    /**
     * @var DateTimeInterface|null The date that the element was last updated
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::DateTime, 'The date the {element} was last updated.', readable: true, writable: false)]
    public ?DateTimeInterface $dateUpdated = null;

    /**
     * @var DateTimeInterface|null The date that the element was trashed
     *
     * @since 3.2.0
     */
    #[AllowedInSandbox]
    public ?DateTimeInterface $dateDeleted = null;

    /**
     * @var bool|null Whether the element was deleted along with its owner
     *
     * @since 5.0.0
     */
    public ?bool $deletedWithOwner = null;

    /**
     * @var bool Whether the element has been soft-deleted.
     */
    #[AllowedInSandbox]
    #[ElementProperty(ElementPropertyType::Boolean, 'Whether the {element} has been soft-deleted.', readable: true, writable: false)]
    public bool $trashed = false;

    /**
     * @var bool Whether the element is being resaved by a ResaveElement job or a `resave` console command.
     *
     * @since 3.1.22
     */
    public bool $resaving = false;

    /**
     * @var ElementInterface|null The element that this element is duplicating.
     */
    public ?ElementInterface $duplicateOf = null;

    /**
     * @var bool Whether the element is being saved for the first time in a normal state (not as a draft or revision).
     *
     * @since 3.7.5
     */
    public bool $firstSave = false;

    /**
     * @var bool Whether the element should definitely be saved, if it’s a nested element being considered
     *           for saving by [[NestedElementManager]].
     *
     * @since 5.0.0
     */
    public bool $forceSave = false;

    /**
     * @var bool Whether the element is being hard-deleted.
     *
     * @since 3.2.0
     */
    public bool $hardDelete = false;

    /**
     * @var bool Whether the element is currently being imported.
     */
    public private(set) bool $importing = false;

    #[Override]
    public static function displayName(): string
    {
        return t('Element');
    }

    #[Override]
    public static function objectTemplateSuggestions(): array
    {
        $suggestions = [
            'id' => t('ID'),
            'uid' => t('UID'),
            'title' => t('Title'),
            'slug' => t('Slug'),
            'uri' => t('URI'),
            'dateCreated' => t('Date Created'),
            'dateUpdated' => t('Date Updated'),
            'site.handle' => t('Site Handle'),
            'site.name' => t('Site Name'),
            'site.language' => t('Site Language'),
        ];

        if (! is_a(static::class, NestedElementInterface::class, true)) {
            return $suggestions;
        }

        return [
            ...$suggestions,
            'owner.id' => t('Owner ID'),
            'owner.uid' => t('Owner UID'),
            'owner.title' => t('Owner Title'),
            'owner.slug' => t('Owner Slug'),
            'owner.uri' => t('Owner URI'),
            'owner.site.handle' => t('Owner Site Handle'),
        ];
    }

    public static function lowerDisplayName(): string
    {
        return mb_strtolower(static::displayName());
    }

    public static function pluralDisplayName(): string
    {
        return t('Elements');
    }

    public static function pluralLowerDisplayName(): string
    {
        return mb_strtolower(static::pluralDisplayName());
    }

    public static function refHandle(): ?string
    {
        return null;
    }

    public static function hasTitles(): bool
    {
        return false;
    }

    public function getCreator(): ?User
    {
        if ($this->getIsDraft()) {
            return $this->getDraftCreator();
        }

        if ($this->getIsRevision()) {
            return $this->getRevisionCreator();
        }

        return null;
    }

    private bool $_trackDirtyFields = false;

    /**
     * @see toArray()
     */
    private bool $_serializeFields = false;

    public function __construct($config = [])
    {
        // Make sure the field layout ID is set before any custom fields
        if (isset($config['fieldLayoutId'])) {
            $config = ['fieldLayoutId' => $config['fieldLayoutId']] + $config;
        }

        parent::__construct($config);

        if (! isset($this->siteId) && Cms::isInstalled()) {
            $this->siteId = Sites::getPrimarySite()->id;
        }

        if (static::hasTitles()) {
            $this->_savedTitle = $this->title;
        }

        $this->_trackDirtyFields = true;
    }

    public function __clone()
    {
        parent::__clone();

        // Mark all fields as dirty
        $this->_allDirty = true;
        $this->_hasNewParent = null;
    }

    /**
     * Forgets the canonical element and the outdated attributes and fields loaded for this derivative,
     * so they’re read again.
     *
     * @internal
     */
    public function forgetCanonicalState(): void
    {
        $this->_canonical = null;
        $this->_canonicalAnySite = null;
        $this->_outdatedAttributes = null;
        $this->_outdatedFields = null;
    }

    /**
     * Returns the string representation of the element.
     */
    public function __toString(): string
    {
        if (isset($this->title) && $this->title !== '') {
            return $this->title;
        }

        if (! $this->id || $this->getIsUnpublishedDraft()) {
            return t('New {type}', [
                'type' => static::lowerDisplayName(),
            ]);
        }

        return sprintf('%s %s', static::displayName(), $this->id);
    }

    /**
     * Checks if a property is set.
     *
     * This method will check if $name is one of the following:
     * - "title"
     * - a magic property supported by [[\yii\base\Component::__isset()]]
     * - a custom field handle
     *
     * @param  string  $name  The property name
     * @return bool Whether the property is set
     */
    #[Override]
    public function __isset(string $name): bool
    {
        // Is this the "field:handle" syntax?
        if (str_starts_with($name, 'field:')) {
            return app(Fields::class)->isKnownFieldHandle(substr($name, 6));
        }

        if ($name === 'title') {
            return true;
        }

        if (isset($this->_generatedFieldValues[$name])) {
            return true;
        }

        if ($this->hasEagerLoadedElements($name)) {
            return true;
        }

        if (parent::__isset($name)) {
            return true;
        }

        return app(Fields::class)->isKnownFieldHandle($name);
    }

    #[Override]
    public function __get(string $name): mixed
    {
        // Is $name a set of eager-loaded elements?
        if ($this->hasEagerLoadedElements($name) && ! ($this->_lazyEagerLoadedElements[$name] ?? false)) {
            return $this->getEagerLoadedElements($name);
        }

        // Is this the "field:handle" syntax?
        if (str_starts_with($name, 'field:')) {
            return $this->getFieldValue(substr($name, 6));
        }

        // If this is a field, make sure the value has been normalized before returning it
        if ($this->fieldByHandle($name) !== null) {
            return $this->clonedFieldValue($name);
        }

        if (app(Fields::class)->isFieldHandle($name)) {
            return $this->getCustomFieldRawValue($name);
        }

        if (isset($this->_generatedFieldValues) && array_key_exists($name, $this->_generatedFieldValues)) {
            return $this->_generatedFieldValues[$name];
        }

        if (app(Fields::class)->isGeneratedFieldHandle($name)) {
            return $this->getGeneratedFieldRawValue($name);
        }

        return parent::__get($name);
    }

    #[Override]
    public function __set(string $name, mixed $value): void
    {
        // Is this the "field:handle" syntax?
        if (str_starts_with($name, 'field:')) {
            $this->setFieldValue(substr($name, 6), $value);

            return;
        }

        try {
            parent::__set($name, $value);
        } catch (InvalidCallException|UnknownPropertyException $e) {
            // Is this is a field?
            if ($this->fieldByHandle($name) !== null) {
                $this->setFieldValue($name, $value);
            } else {
                throw $e;
            }
        }
    }

    /** @param array<array-key,mixed> $params */
    #[Override]
    public function __call($name, $params)
    {
        if (str_starts_with($name, 'isFieldEmpty:')) {
            return $this->isFieldEmpty(substr($name, 13));
        }

        $macro = static::findMacro($name);

        if ($macro === null) {
            return parent::__call($name, $params);
        }

        if ($macro instanceof Closure) {
            $macro = $macro->bindTo($this, static::class);
        }

        return $macro(...$params);
    }

    /**
     * Forwards static calls that aren’t macros to a new element query, as Eloquent models do,
     * so `Entry::section('blog')->all()` works like `Entry::find()->section('blog')->all()`.
     *
     * Like the other macro methods, this has no return type, so element classes that use Laravel’s
     * `Macroable` trait again stay compatible.
     *
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     * @return mixed
     */
    #[Override]
    public static function __callStatic($method, $parameters)
    {
        $macro = static::findMacro($method);

        if ($macro === null) {
            return static::find()->{$method}(...$parameters);
        }

        if ($macro instanceof Closure) {
            $macro = $macro->bindTo(null, static::class);
        }

        return $macro(...$parameters);
    }

    /**
     * {@inheritdoc}
     */
    public function methodAllowedInSandbox(string $method): bool
    {
        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function propertyAllowedInSandbox(string $property): bool
    {
        // Allow field handles
        if (
            $this->hasEagerLoadedElements($property) ||
            $this->fieldByHandle($property) !== null
        ) {
            return true;
        }

        return false;
    }

    #[Override]
    public function validationData(): array
    {
        $attributes = $this->attributes();
        $values = [];

        foreach ($attributes as $attribute) {
            try {
                $values[$attribute] = $this->$attribute;
            } catch (Throwable) {
                // Skip attributes that throw errors during access (e.g., lazy-loaded relations that fail)
                // This is expected for attributes that may not be accessible in all contexts
            }
        }

        return $values;
    }

    /**
     * Returns the names of the element’s attributes, leaving out its internal state, such as how it’s being saved.
     *
     * @return string[]
     */
    public function attributes(): array
    {
        $names = array_flip(Utils::getPublicAttributes($this));

        if ($this->structureId) {
            $names['parentId'] = true;
        } else {
            unset(
                $names['level'],
                $names['lft'],
                $names['rgt'],
                $names['root'],
                $names['structureId'],
            );
        }

        unset(
            $names['applyingDraft'],
            $names['awaitingFieldValues'],
            $names['collapsed'],
            $names['dateLastMerged'],
            $names['deletedWithOwner'],
            $names['duplicateOf'],
            $names['eagerLoadInfo'],
            $names['elementQueryResult'],
            $names['firstSave'],
            $names['forceSave'],
            $names['hardDelete'],
            $names['hasProvisionalChanges'],
            $names['isNewForSite'],
            $names['isNewSite'],
            $names['markDraftAsSaved'],
            $names['mergingCanonicalChanges'],
            $names['newSiteIds'],
            $names['oldStatus'],
            $names['placeInStructure'],
            $names['previewing'],
            $names['propagateAll'],
            $names['propagateRequired'],
            $names['propagating'],
            $names['propagatingFrom'],
            $names['resaving'],
            $names['ruleset'],
            $names['saveOwnership'],
            $names['searchScore'],
            $names['siteSettingsId'],
            $names['tempId'],
            $names['touchOwnersOnSave'],
            $names['trackDraftChanges'],
            $names['updateSearchIndexForOwner'],
            $names['updateSearchIndexImmediately'],
            $names['updatingFromDerivative'],
            $names['viewMode'],
        );

        $names['canonicalId'] = true;
        $names['cpEditUrl'] = true;
        $names['isDraft'] = true;
        $names['isRevision'] = true;
        $names['isUnpublishedDraft'] = true;
        $names['ref'] = true;
        $names['status'] = true;
        $names['structureId'] = true;
        $names['url'] = true;

        return array_keys($names);
    }

    #[Override]
    public function fields(): array
    {
        $attributes = $this->attributes();
        $fields = array_combine($attributes, $attributes);

        $fields = $this->formatDateFields($fields);

        foreach ($this->fieldLayoutFields() as $field) {
            if (! isset($fields[$field->handle])) {
                if ($this->_serializeFields) {
                    $fields[$field->handle] = function () use ($field) {
                        $value = $this->getFieldValue($field->handle);

                        return $field->serializeValue($value, $this);
                    };
                } else {
                    $fields[$field->handle] = fn (): mixed => $this->clonedFieldValue($field->handle);
                }
            }
        }

        return $fields;
    }

    /** @return array<string,mixed> */
    #[Override]
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        if ($recursive) {
            $this->_serializeFields = true;
        }

        $arr = $this->traitToArray($fields, $expand, $recursive);

        if ($recursive) {
            $this->_serializeFields = false;
        }

        return $arr;
    }

    #[Override]
    public function extraFields(): array
    {
        return [
            ...parent::extraFields(),
            'ancestors',
            'canonical',
            'canonicalUid',
            'children',
            'descendants',
            'hasDescendants',
            'next',
            'nextSibling',
            'parent',
            'prev',
            'prevSibling',
            'siblings',
            'site',
            'totalDescendants',
        ];
    }

    #[Override]
    public function getAttributeLabel(string $attribute): string
    {
        // Is this the "field:handle" syntax?
        if (str_starts_with($attribute, 'field:')) {
            $attribute = substr($attribute, 6);
        }

        return parent::getAttributeLabel($attribute);
    }

    #[Override]
    public function attributeLabels(): array
    {
        $labels = [
            'dateCreated' => t('Date Created'),
            'dateUpdated' => t('Date Updated'),
            'id' => t('ID'),
            'slug' => t('Slug'),
            'title' => t('Title'),
            'uid' => t('UID'),
            'uri' => t('URI'),
        ];

        if (Cms::isInstalled()) {
            $layout = $this->getFieldLayout();

            if ($layout !== null) {
                foreach ($layout->getTabs() as $tab) {
                    foreach ($tab->getElements() as $layoutElement) {
                        if ($layoutElement instanceof BaseField && ($label = $layoutElement->label()) !== null) {
                            $labels[$layoutElement->attribute()] = $label;
                        }
                    }
                }
            }
        }

        return $labels;
    }

    /**
     * Returns whether the element's `title` attribute should be validated
     *
     * @since 5.0.0
     */
    public function shouldValidateTitle(): bool
    {
        return static::hasTitles();
    }

    /**
     * Validates the element. Custom fields are only validated when `$attributeNames` is `null` or lists them with the
     * `field:handle` syntax.
     */
    #[Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        $this->_attributeNames = $attributeNames === null ? null : array_flip((array) $attributeNames);

        try {
            return parent::validate($attributeNames, $clearErrors, $throw);
        } finally {
            $this->_attributeNames = null;
        }
    }

    #[Override]
    public function afterValidate(?LaravelValidator $validator = null): void
    {
        $this->validateCustomFields();

        if (request()->isCpRequest()) {
            $this->formatControlPanelErrors();
        }
    }

    /**
     * Validates the element’s custom field values.
     *
     * Revisions are copies of content that was already saved, so their field values aren’t validated.
     */
    protected function validateCustomFields(): void
    {
        if (! Cms::isInstalled() || $this->getIsRevision() || ! ($fieldLayout = $this->getFieldLayout())) {
            return;
        }

        $scenario = $this->ruleset->getScenario();
        $layoutElements = $fieldLayout->getEditableCustomFieldElements($this);
        $isCpRequest = request()->isCpRequest();
        // A draft holds work in progress, such as a half-typed email address, so validation skips its field values until
        // it's saved live or applied. Fields that hold nested elements still validate those elements.
        $inProgress = $scenario === ElementRules::SCENARIO_ESSENTIALS && ElementHelper::isDraft($this);

        foreach ($layoutElements as $layoutElement) {
            $field = $layoutElement->getField();
            $attribute = "field:$field->handle";

            if (isset($this->_attributeNames) && ! isset($this->_attributeNames[$attribute])) {
                continue;
            }

            if ($inProgress && ! $field instanceof ElementContainerFieldInterface) {
                continue;
            }

            $isEmpty = fn () => $field->isValueEmpty($this->getFieldValue($field->handle), $this);

            // An empty value only fails the required check, not the field's own rules, such as `string`.
            $rules = ['nullable'];
            if ($scenario === ElementRules::SCENARIO_LIVE && $layoutElement->required) {
                $rules[] = new class($isEmpty) implements ValidationRule
                {
                    /** Implicit, so `nullable` doesn't skip it for an empty value. */
                    public bool $implicit = true;

                    public function __construct(private readonly Closure $isEmpty) {}

                    #[Override]
                    public function validate(string $attribute, mixed $value, Closure $fail): void
                    {
                        if (($this->isEmpty)()) {
                            $fail(t('validation.required'));
                        }
                    }
                };
            }

            $rules = array_merge($rules, $field->getElementRules($this));

            $currentValue = $this->getFieldValue($field->handle);
            $value = $field->prepareForElementValidation($currentValue);

            // Only written back when preparing it changed it, since setting a value marks the field as dirty, and a
            // draft records its dirty fields as modified.
            if ($value !== $currentValue) {
                $this->setFieldValue($field->handle, $value);
            }

            $label = $field->getUiLabel();
            $validator = ValidatorFacade::make(
                data: [$attribute => $value],
                rules: [$attribute => $rules],
                attributes: [$attribute => $isCpRequest ? "*$label*" : $label],
            );

            if ($validator->fails()) {
                /**
                 * Map errors from `field:attribute` -> `attribute`
                 */
                $errors = collect($validator->errors())
                    ->mapWithKeys(fn (array $errors, string $attribute): array => [
                        Str::after($attribute, 'field:') => $errors,
                    ])
                    ->all();

                $this->errors()->merge($errors);
            }
        }
    }

    /**
     * @deprecated Field labels are now emphasized when the validator builds the message.
     */
    protected function formatControlPanelErrors(): void {}

    public function createAnother(): ?ElementInterface
    {
        return null;
    }

    /**
     * @param  string|int  $offset
     */
    #[Override]
    public function offsetExists($offset): bool
    {
        if (parent::offsetExists($offset)) {
            return true;
        }

        return is_string($offset) && app(Fields::class)->isKnownFieldHandle($offset);
    }

    /** @param array<string,mixed> $values */
    public function setAttributesFromRequest(array $values): void
    {
        $this->setAttributes($values);
    }

    /**
     * Marks the element as currently being imported.
     */
    public function markAsImporting(): void
    {
        $this->importing = true;
    }

    /** @return string[] */
    public function safeAttributes(): array
    {
        return array_values(array_diff(array_keys($this->ruleset->rules()), [
            'id',
            'uid',
        ]));
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->validationData());
    }
}
