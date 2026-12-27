<?php

declare(strict_types=1);

namespace craft\mcp\elements;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\mcp\Authorization;
use craft\mcp\ElementLifecycle;
use craft\mcp\ElementQueryCriteria;
use craft\mcp\schema\CustomFieldSchema;
use craft\mcp\serializers\ElementSerializer;
use craft\models\ElementActivity;
use Illuminate\Support\Arr;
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
 * @since 5.12.0
 */
abstract class BaseElementAdapter implements ElementAdapter
{
    public function __construct(
        protected readonly ElementSerializer $elementSerializer,
        protected readonly ElementLifecycle $lifecycle,
    ) {
    }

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
     * Returns type-specific criteria properties, added to Craft's common element query criteria.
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
        if (!static::elementType()::hasDrafts()) {
            return [];
        }

        $elements = static::elementType()::pluralLowerDisplayName();

        return [
            "elements_create with asUnpublishedDraft: true saves a new element as an unpublished draft instead of a live element, optionally named with draftName and draftNotes. The result sets savedAsDraft and explains the next step.",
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
                    ...ElementQueryCriteria::SchemaProperties,
                    ...$this->criteriaProperties(),
                ],
                'additionalProperties' => true,
            ],
            'createAttributes' => $this->createAttributesSchema(),
            'updateAttributes' => $this->updateAttributesSchema(),
            'fieldSchemaContext' => $this->fieldSchemaContextSchema(),
            'duplicateModes' => $this->duplicateModes(),
            'notes' => $this->notes(),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    public function listQuery(User $actor): ElementQueryInterface
    {
        return static::elementType()::find()->orderBy('elements.id');
    }

    public function find(?int $id, ?string $uid, ?int $siteId): ?ElementInterface
    {
        if (count(Arr::whereNotNull([$id, $uid])) !== 1) {
            throw new ToolCallException('Provide exactly one of: id, uid.');
        }

        $query = $this->findQuery();

        Craft::configure($query, Arr::whereNotNull([
            'id' => $id,
            'uid' => $uid,
            'siteId' => $siteId,
        ]));

        return $query->one();
    }

    public function canView(User $actor, ElementInterface $element): bool
    {
        return Authorization::allows($actor, 'view', $element);
    }

    public function canDelete(User $actor, ElementInterface $element): bool
    {
        // Like the control panel, require view access first, which includes access to the element's site
        return Authorization::allows($actor, 'view', $element) && Authorization::allows($actor, 'delete', $element);
    }

    public function serialize(ElementInterface $element, ?array $fields = null, bool $summary = false): array
    {
        return $this->elementSerializer->serialize($element, fields: $fields);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        $element ??= $this->newElement($context, $actor);
        $this->authorizeSave($actor, $element);

        return $element;
    }

    public function create(array $attributes, array $fields, User $actor): array
    {
        return $this->save($this->prepareCreate($attributes, $fields, $actor), $actor);
    }

    public function createUnpublishedDraft(array $attributes, array $fields, User $actor, ?string $draftName = null, ?string $draftNotes = null): array
    {
        if (!static::elementType()::hasDrafts()) {
            throw new ToolCallException(sprintf('Creating %s as unpublished drafts is not supported.', static::elementType()::pluralLowerDisplayName()));
        }

        $element = $this->prepareCreate($attributes, $fields, $actor);

        if (!Authorization::allows($actor, 'createDrafts', $element)) {
            throw new ToolCallException(sprintf('You are not authorized to create drafts of this %s.', $element::lowerDisplayName()));
        }

        $element->setScenario(Element::SCENARIO_ESSENTIALS);

        if (!Craft::$app->getDrafts()->saveElementAsDraft($element, $actor->id, $draftName, $draftNotes, markAsSaved: true)) {
            throw $this->saveFailed($element);
        }

        Craft::$app->getElements()->trackActivity($element, ElementActivity::TYPE_SAVE, $actor);

        return $this->savedDraftResult($element, sprintf('The %s was saved as an unpublished draft (ID %s). It is not live until the draft is applied.', $element::lowerDisplayName(), $element->id));
    }

    public function update(ElementInterface $element, array $attributes, array $fields, User $actor): array
    {
        $this->authorizeSave($actor, $element);
        $this->populate($element, $attributes, $fields, $actor);
        $this->authorizeSave($actor, $element);

        // Attributes such as an address's ownerId can move a nested element into a live owner
        if ($element instanceof NestedElementInterface && !Craft::$app->getElements()->canSaveWithOwners($element, $actor)) {
            throw new ToolCallException(sprintf('You are not authorized to save this %s.', $element::lowerDisplayName()));
        }

        return $this->save($element, $actor);
    }

    public function prepareValidation(ElementInterface $element, array $attributes, array $fields, User $actor): void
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
    protected function prepareCreate(array $attributes, array $fields, User $actor): ElementInterface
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
    protected function newElement(array $context, User $actor): ElementInterface
    {
        $element = new (static::elementType());
        Craft::configure($element, $context);

        return $element;
    }

    /**
     * Applies validated attributes and custom field values to an element.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $fields
     */
    protected function populate(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        Craft::configure($element, $attributes);
        $this->setFieldValues($element, $fields);
    }

    /**
     * Sets custom field values given in the format `elements_field_schema` describes.
     *
     * @param  array<string, mixed>  $fields
     */
    protected function setFieldValues(ElementInterface $element, array $fields): void
    {
        $element->setFieldValues((new CustomFieldSchema())->prepareValues($element, $fields));
    }

    protected function authorizeSave(User $actor, ElementInterface $element): void
    {
        if (!Authorization::allows($actor, 'save', $element)) {
            throw new ToolCallException(sprintf('You are not authorized to save this %s.', $element::lowerDisplayName()));
        }
    }

    /**
     * Saves an element, or changes to an existing draft, and returns the result for the MCP client.
     *
     * @return array{element: array<string, mixed>, savedAsDraft?: true, instructions?: string, ...}
     */
    protected function save(ElementInterface $element, User $actor): array
    {
        if (!$element->getIsDraft()) {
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
    protected function saveElement(ElementInterface $element, User $actor): ElementInterface
    {
        $element->setScenario(\craft\base\Element::SCENARIO_LIVE);

        if (!Craft::$app->getElements()->saveElement($element)) {
            throw $this->saveFailed($element);
        }

        return $element;
    }

    /**
     * Saves changes to an existing draft without creating another draft, as the control panel does.
     *
     * @since 5.13.0
     */
    protected function saveExistingDraft(ElementInterface $draft, User $actor): void
    {
        $lockKey = "element:$draft->id";
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($lockKey, 15)) {
            throw new ToolCallException(sprintf('Could not acquire a lock to save the %s.', $draft::lowerDisplayName()));
        }

        try {
            $draft->setScenario(Element::SCENARIO_ESSENTIALS);
            $saved = Craft::$app->getElements()->saveElement($draft);
        } finally {
            $mutex->release($lockKey);
        }

        if (!$saved) {
            throw $this->saveFailed($draft);
        }

        Craft::$app->getElements()->trackActivity($draft, ElementActivity::TYPE_SAVE, $actor);
    }

    /**
     * Returns the result for a saved draft, with instructions for the MCP client.
     *
     * @return array{element: array<string, mixed>, savedAsDraft: true, instructions: string}
     * @since 5.13.0
     */
    protected function savedDraftResult(ElementInterface $draft, string $summary): array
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
            implode("\n", $element->getErrorSummary(true)) ?: sprintf('%s could not be saved.', $element::displayName()),
        );
    }
}
