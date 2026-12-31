<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Elements;

use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementActivity;
use CraftCms\Cms\Element\ElementLocks;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Enums\ElementActivityType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\UserInitiatedElementSave;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Mcp\Attributes\Mcp;
use CraftCms\Cms\Mcp\ElementLifecycle;
use CraftCms\Cms\Mcp\ElementQueryCriteria;
use CraftCms\Cms\Mcp\Schema\CustomFieldSchema;
use CraftCms\Cms\Mcp\Schema\ElementSchemaTypes;
use CraftCms\Cms\Mcp\Serializers\ElementSerializer;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Typecast;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Gate;
use Mcp\Server\Exception\ToolCallException;

/**
 * Default `elements_*` behavior for an element type.
 *
 * A subclass must define {@see handle()}, {@see elementType()}, and {@see updateAttributesSchema()}. It can opt into
 * creation by defining {@see createAttributesSchema()}, and override any other method to add type-specific rules.
 *
 * If the element type supports drafts, saved drafts can be loaded and updated by their own IDs, updating a draft saves
 * only that draft, and new elements can be created as unpublished drafts.
 *
 * @since 6.0.0
 */
abstract class BaseElementAdapter implements ElementAdapter
{
    public function __construct(
        protected readonly ElementSerializer $elementSerializer,
        protected readonly UserInitiatedElementSave $userInitiatedElementSave,
        protected readonly ElementLifecycle $lifecycle,
    ) {}

    /**
     * Returns the JSON Schema for attributes `elements_update` and `elements_validate` accept.
     *
     * Only declared properties are accepted.
     *
     * @return array<string, mixed>
     */
    abstract protected function updateAttributesSchema(): array;

    /**
     * Returns the JSON Schema for attributes `elements_create` accepts, or `null` if it cannot create this type.
     *
     * @return array<string, mixed>|null
     */
    protected function createAttributesSchema(): ?array
    {
        return null;
    }

    /**
     * Returns JSON Schema properties for the attributes `elements_create` or `elements_update` accepts.
     *
     * These are the given properties, followed by the writable properties that the element type declares with
     * {@see ElementProperty} beyond those of the base {@see Element}, unless {@see Mcp} excludes them from the operation.
     *
     * @param  'create'|'update'  $operation
     * @param  list<string>  $names  Writable properties to accept first, such as base element properties the type accepts.
     * @param  array<string, string>  $hints  Guidance for MCP clients that only applies to this element type.
     * @return array<string, array<string, mixed>>
     */
    protected function attributeSchemas(string $operation, array $names = [], array $hints = []): array
    {
        $elementType = static::elementType();
        $properties = ElementProperty::writable($elementType, $names);

        foreach (array_diff_key(ElementProperty::writable($elementType), ElementProperty::all(Element::class)) as $name => $property) {
            if ($property->companion(Mcp::class)->{$operation} ?? true) {
                $properties[$name] = $property;
            }
        }

        $schemas = [];

        foreach ($properties as $name => $property) {
            $schemas[$name] = [
                ...ElementSchemaTypes::property($property->type, $property->nullable),
                'description' => implode(' ', array_filter([
                    $property->descriptionFor($elementType),
                    $property->companion(Mcp::class)?->hint,
                    $hints[$name] ?? null,
                ])),
            ];
        }

        return $schemas;
    }

    /**
     * Returns JSON Schema properties describing the element's readable properties, which element reads return.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function readablePropertySchemas(): array
    {
        $elementType = static::elementType();

        return array_map(fn (ElementProperty $property): array => [
            ...ElementSchemaTypes::property($property->type, ! $property->nonNull),
            'description' => $property->descriptionFor($elementType),
        ], ElementProperty::readable($elementType));
    }

    /**
     * Returns criteria properties for query params that the element query does not declare with
     * {@see ElementQueryParam}.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function criteriaProperties(): array
    {
        return [];
    }

    /**
     * Returns the JSON Schema for the `context` that selects a new element's field layout, or `null` if the type has
     * one field layout.
     *
     * @return array<string, mixed>|null
     */
    protected function fieldSchemaContextSchema(): ?array
    {
        return null;
    }

    /** @return list<string> */
    protected function duplicateModes(): array
    {
        return [];
    }

    /**
     * Returns guidance for MCP clients about this type.
     *
     * @return list<string>
     */
    protected function notes(): array
    {
        if (! static::elementType()::hasDrafts()) {
            return [];
        }

        $elements = static::elementType()::pluralLowerDisplayName();

        return [
            'elements_create with asUnpublishedDraft: true saves a new element as an unpublished draft instead of a live element, optionally named with draftName and draftNotes. The result sets savedAsDraft and explains the next step.',
            "elements_get and elements_update load canonical $elements and saved drafts by their own element ID or UID. Updating a draft saves only the draft and leaves the canonical element unchanged until the draft is applied with drafts_apply. To find drafts of an element, use drafts_list with the canonical ID.",
        ];
    }

    public function schema(): array
    {
        $elementType = static::elementType();

        return array_filter([
            'type' => static::handle(),
            'name' => $elementType::pluralDisplayName(),
            'elementType' => $elementType,
            'criteria' => [
                'type' => 'object',
                'properties' => [
                    ...ElementQueryCriteria::properties($elementType),
                    ...ElementQueryCriteria::SchemaProperties,
                    ...$this->criteriaProperties(),
                ],
                'additionalProperties' => true,
            ],
            'attributes' => [
                'type' => 'object',
                'description' => 'Built-in attributes that element reads return, alongside id, uid, and custom fields.',
                'properties' => $this->readablePropertySchemas(),
            ],
            'createAttributes' => $this->createAttributesSchema(),
            'updateAttributes' => $this->updateAttributesSchema(),
            'fieldSchemaContext' => $this->fieldSchemaContextSchema(),
            'duplicateModes' => $this->duplicateModes(),
            'notes' => $this->notes(),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    public function listQuery(CraftUser $actor): ElementQueryInterface
    {
        return static::elementType()::find()->orderBy('elements.id');
    }

    public function find(?int $id, ?string $uid, ?int $siteId): ?ElementInterface
    {
        if (count(Arr::whereNotNull([$id, $uid])) !== 1) {
            throw new ToolCallException('Provide exactly one of: id, uid.');
        }

        $query = $this->findQuery();

        Typecast::configure($query, Arr::whereNotNull([
            'id' => $id,
            'uid' => $uid,
            'siteId' => $siteId,
        ]));

        return $query->one();
    }

    public function canView(CraftUser $actor, ElementInterface $element): bool
    {
        return Gate::forUser($actor)->allows('view', $element);
    }

    public function canDelete(CraftUser $actor, ElementInterface $element): bool
    {
        // Like the control panel, require view access first, which includes access to the element's site
        return Gate::forUser($actor)->allows('view', $element) && Gate::forUser($actor)->allows('delete', $element);
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        return $this->elementSerializer->serialize($element, fields: $fields);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, CraftUser $actor): ElementInterface
    {
        $element ??= $this->newElement($context, $actor);
        $this->authorizeSave($actor, $element);

        return $element;
    }

    public function create(array $attributes, array $fields, CraftUser $actor): array
    {
        return $this->save($this->prepareCreate($attributes, $fields, $actor), $actor);
    }

    public function createUnpublishedDraft(array $attributes, array $fields, CraftUser $actor, ?string $draftName = null, ?string $draftNotes = null): array
    {
        if (! static::elementType()::hasDrafts()) {
            throw new ToolCallException(sprintf('Creating %s as unpublished drafts is not supported.', static::elementType()::pluralLowerDisplayName()));
        }

        $element = $this->prepareCreate($attributes, $fields, $actor);

        if (! Gate::forUser($actor)->allows('createDrafts', $element)) {
            throw new ToolCallException(sprintf('You are not authorized to create drafts of this %s.', $element::lowerDisplayName()));
        }

        $element->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        if (! app(Drafts::class)->saveElementAsDraft($element, $actor->getCraftUserId(), $draftName, $draftNotes, markAsSaved: true)) {
            throw $this->saveFailed($element);
        }

        app(ElementActivity::class)->trackActivity($element, ElementActivityType::Save, $actor->asElement());

        return $this->savedDraftResult(
            $element,
            sprintf('The %s was saved as an unpublished draft (ID %s). It is not live until the draft is applied.', $element::lowerDisplayName(), $element->id),
            isNewDraft: true,
        );
    }

    public function update(ElementInterface $element, array $attributes, array $fields, CraftUser $actor): array
    {
        $this->authorizeSave($actor, $element);
        $this->populate($element, $attributes, $fields, $actor);
        $this->authorizeSave($actor, $element);

        // Attributes such as an address's ownerId can move a nested element into a live owner
        if ($element instanceof NestedElementInterface && ! Gate::forUser($actor)->allows('saveWithOwners', $element)) {
            throw new ToolCallException(sprintf('You are not authorized to save this %s.', $element::lowerDisplayName()));
        }

        return $this->save($element, $actor);
    }

    public function prepareValidation(ElementInterface $element, array $attributes, array $fields, CraftUser $actor): void
    {
        $this->authorizeSave($actor, $element);
        $this->populate($element, $attributes, $fields, $actor);
        $this->authorizeSave($actor, $element);
    }

    public function duplicate(ElementInterface $element, ?string $mode): ElementInterface
    {
        throw new ToolCallException(sprintf('Duplicating %s is not supported.', static::elementType()::pluralLowerDisplayName()));
    }

    /**
     * Returns a new element populated with the given values, after authorizing the actor to save it.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     */
    protected function prepareCreate(array $attributes, array $fields, CraftUser $actor): ElementInterface
    {
        if ($this->createAttributesSchema() === null) {
            throw new ToolCallException(sprintf('Creating %s is not supported.', static::elementType()::pluralLowerDisplayName()));
        }

        $element = $this->newElement([], $actor);

        $this->populate($element, $attributes, $fields, $actor);
        $this->authorizeSave($actor, $element);

        return $element;
    }

    /**
     * Returns the query `find()` loads an element with.
     *
     * If the element type supports drafts, it also loads saved drafts, and elements of any status.
     */
    protected function findQuery(): ElementQueryInterface
    {
        $query = static::elementType()::find();

        if (static::elementType()::hasDrafts()) {
            $query->drafts(null)->status(null);
        }

        return $query;
    }

    /**
     * Returns a new, unsaved element.
     *
     * @param  array<string, mixed>  $context  Values matching the `fieldSchemaContext` schema, or `[]` for `elements_create`.
     */
    protected function newElement(array $context, CraftUser $actor): ElementInterface
    {
        $element = new (static::elementType());
        Typecast::configure($element, $context);

        return $element;
    }

    /**
     * Applies validated attributes and custom field values to an element.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     */
    protected function populate(ElementInterface $element, array $attributes, array $fields, CraftUser $actor): void
    {
        Typecast::configure($element, $attributes);
        $this->setFieldValues($element, $fields);
    }

    /**
     * Sets custom field values given in the format `elements_field_schema` describes.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function setFieldValues(ElementInterface $element, array $fields): void
    {
        $element->setFieldValues(app(CustomFieldSchema::class)->prepareValues($element, $fields));
    }

    protected function authorizeSave(CraftUser $actor, ElementInterface $element): void
    {
        if (! Gate::forUser($actor)->allows('save', $element)) {
            throw new ToolCallException(sprintf('You are not authorized to save this %s.', $element::lowerDisplayName()));
        }
    }

    /**
     * Saves an element, or changes to an existing draft, and returns the result for the MCP client.
     *
     * @return array{element: array<string, mixed>, savedAsDraft?: true, instructions?: string, ...}
     */
    protected function save(ElementInterface $element, CraftUser $actor): array
    {
        if (! $element->getIsDraft()) {
            return ['element' => $this->serialize($this->saveElement($element, $actor))];
        }

        $this->saveExistingDraft($element, $actor);

        $summary = $element->getIsUnpublishedDraft()
            ? "Your changes were saved to unpublished draft {$element->id}. It is not live until the draft is applied."
            : sprintf('Your changes were saved to draft %s. %s %s is unchanged until the draft is applied.', $element->id, $element::displayName(), $element->getCanonicalId());

        return $this->savedDraftResult($element, $summary);
    }

    /**
     * Saves an element as the acting user and returns the saved element, which may be a new draft.
     */
    protected function saveElement(ElementInterface $element, CraftUser $actor): ElementInterface
    {
        try {
            $result = $this->userInitiatedElementSave->save($element, $actor);
        } catch (LockTimeoutException $exception) {
            throw new ToolCallException(sprintf('Could not acquire a lock to save the %s.', $element::lowerDisplayName()), previous: $exception);
        }

        if (! $result->successful) {
            throw $this->saveFailed($result->element);
        }

        return $result->element;
    }

    /**
     * Saves changes to an existing draft without creating another draft, as the control panel does.
     */
    protected function saveExistingDraft(ElementInterface $draft, CraftUser $actor): void
    {
        $draft->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        try {
            $saved = app(ElementLocks::class)->withLock($draft, fn () => app(Elements::class)->saveElement($draft));
        } catch (LockTimeoutException $exception) {
            throw new ToolCallException(sprintf('Could not acquire a lock to save the %s.', $draft::lowerDisplayName()), previous: $exception);
        }

        if (! $saved) {
            throw $this->saveFailed($draft);
        }

        app(ElementActivity::class)->trackActivity($draft, ElementActivityType::Save, $actor->asElement());
    }

    /**
     * Returns the result for a saved draft, with instructions for the MCP client.
     *
     * @param  bool  $isNewDraft  Whether the save created the draft
     * @return array{element: array<string, mixed>, savedAsDraft: true, instructions: string, ...}
     */
    protected function savedDraftResult(ElementInterface $draft, string $summary, bool $isNewDraft = false): array
    {
        return [
            'element' => $this->serialize($draft),
            'savedAsDraft' => true,
            'instructions' => "$summary Use the draft ID with elements_get, elements_update, and the drafts_* tools. Publish it with drafts_apply when it is ready.",
        ];
    }

    protected function saveFailed(ElementInterface $element): ToolCallException
    {
        return new ToolCallException(
            implode("\n", $element->errors()->all()) ?: sprintf('%s could not be saved.', $element::displayName()),
        );
    }
}
