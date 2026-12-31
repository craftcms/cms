<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\base;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Tag;
use craft\errors\GqlException;
use craft\events\MutationPopulateElementEvent;
use craft\helpers\Gql;
use GraphQL\Error\Error;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\FieldArgument;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\WrappingType;
use yii\base\InvalidArgumentException;
use yii\web\ServerErrorHttpException;

/**
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 */
abstract class ElementMutationResolver extends MutationResolver
{
    /**
     * Constant used to reference content fields in resolution data storage.
     */
    public const CONTENT_FIELD_KEY = '_contentFields';

    /**
     * @event MutationPopulateElementEvent The event that is triggered before populating an element when resolving a mutation
     *
     * Plugins get a chance to modify the arguments used to populate an element as well as the element itself before it gets populated with data.
     *
     * ---
     * ```php
     * use craft\events\MutationPopulateElementEvent;
     * use craft\gql\resolvers\mutations\Asset as AssetMutationResolver;
     * use craft\helpers\DateTimeHelper;
     * use yii\base\Event;
     *
     * Event::on(AssetMutationResolver::class, AssetMutationResolver::EVENT_BEFORE_POPULATE_ELEMENT, function(MutationPopulateElementEvent $event) {
     *     // Add the timestamp to the element’s title
     *     $event->arguments['title'] = ($event->arguments['title'] ?? '') . '[' . DateTimeHelper::currentTimeStamp() . ']';
     * });
     * ```
     */
    public const EVENT_BEFORE_POPULATE_ELEMENT = 'beforeMutationPopulateElement';

    /**
     * @event MutationPopulateElementEvent The event that is triggered after populating an element when resolving a mutation
     *
     * Plugins get a chance to modify the element before it gets saved to the database.
     *
     * ---
     * ```php
     * use craft\events\MutationPopulateElementEvent;
     * use craft\gql\resolvers\mutations\Asset as AssetMutationResolver;
     * use yii\base\Event;
     *
     * Event::on(AssetMutationResolver::class, AssetMutationResolver::EVENT_AFTER_POPULATE_ELEMENT, function(MutationPopulateElementEvent $event) {
     *     // Always set the focal point to top left corner for new files just because it's funny.
     *     if (empty($event->element->id)) {
     *         $event->element->focalpoint = ['x' => 0, 'y' => 0];
     *     }
     * });
     * ```
     */
    public const EVENT_AFTER_POPULATE_ELEMENT = 'afterMutationPopulateElement';

    /**
     * A list of attributes that are unchangeable by mutations.
     *
     * @var string[]
     */
    protected array $immutableAttributes = ['id', 'uid'];

    /**
     * @var Type[] Argument type definitions by name.
     */
    protected array $argumentTypeDefsByName = [];

    /**
     * Populate the element with submitted data.
     *
     * @template T of ElementInterface
     * @param T $element
     * @return T
     * @throws GqlException if data not found.
     * @param array<string, mixed> $arguments
     */
    protected function populateElementWithData(ElementInterface $element, array $arguments, ?ResolveInfo $resolveInfo = null): ElementInterface
    {
        // Make sure an authenticated user can save the element before it’s modified
        if ($element->id) {
            $this->requireUserAuthorization($element, 'save');
        }

        $normalized = false;

        if ($resolveInfo) {
            $arguments = $this->recursivelyNormalizeArgumentValues($resolveInfo, $arguments);
            $normalized = true;
        }

        $contentFields = $this->getResolutionData(self::CONTENT_FIELD_KEY) ?? [];

        foreach ($this->immutableAttributes as $attribute) {
            unset($arguments[$attribute]);
        }

        // Fire a 'beforeMutationPopulateElement' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_POPULATE_ELEMENT)) {
            $event = new MutationPopulateElementEvent([
                'arguments' => $arguments,
                'element' => $element,
            ]);
            $this->trigger(self::EVENT_BEFORE_POPULATE_ELEMENT, $event);
            $arguments = $event->arguments;
            $element = $event->element;
        }

        // For authenticated requests, custom field values are set after everything else, so field layout conditions
        // can be evaluated against the populated element
        $authenticated = Gql::getSchemaUser() !== null;
        $fieldValues = [];

        foreach ($arguments as $argument => $value) {
            if (isset($contentFields[$argument])) {
                if (!$normalized) {
                    $value = $this->normalizeValue($argument, $value);
                }
                if ($authenticated) {
                    $fieldValues[$argument] = $value;
                } else {
                    $element->setFieldValueFromRequest($argument, $value);
                }
            } elseif ($element->canSetProperty($argument)) {
                $element->{$argument} = $value;
            }
        }

        if ($fieldValues !== []) {
            Gql::populateFieldValues($element, $fieldValues);
        }

        // Fire an 'afterMutationPopulateElement' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_POPULATE_ELEMENT)) {
            $event = new MutationPopulateElementEvent([
                'arguments' => $arguments,
                'element' => $element,
            ]);
            $this->trigger(self::EVENT_AFTER_POPULATE_ELEMENT, $event);
            $element = $event->element;
        }

        return $element;
    }

    /**
     * @throws UserError if validation errors.
     */
    protected function saveElement(ElementInterface $element): ElementInterface
    {
        $this->requireUserAuthorization($element, 'save');

        /** @var Element $element */
        if ($element->enabled && $element->getScenario() == Element::SCENARIO_DEFAULT) {
            $element->setScenario(Element::SCENARIO_LIVE);
        }

        $isNotNew = $element->id;
        if ($isNotNew) {
            $lockKey = "element:$element->id";
            $mutex = Craft::$app->getMutex();
            if (!$mutex->acquire($lockKey, 15)) {
                throw new ServerErrorHttpException('Could not acquire a lock to save the element.');
            }
        }

        try {
            Craft::$app->getElements()->saveElement($element);
        } finally {
            if ($isNotNew) {
                $mutex->release($lockKey);
            }
        }

        if ($element->hasErrors()) {
            $validationErrors = [];

            foreach ($element->getFirstErrors() as $errorMessage) {
                $validationErrors[] = $errorMessage;
            }

            throw new UserError(implode("\n", $validationErrors));
        }

        return $element;
    }

    /**
     * Ensures that the user an authenticated schema was created for (if any) is authorized to perform an action on
     * an element, and throws an exception if not.
     *
     * @param string $action `save`, `saveCanonical`, `delete`, or `createDrafts`
     * @throws Error
     * @since 5.12.0
     */
    protected function requireUserAuthorization(ElementInterface $element, string $action): void
    {
        $user = Gql::getSchemaUser();
        if (!$user) {
            return;
        }

        // Tags aren't available to authenticated requests, and anyone can save them,
        // so they can't authorize changes to their nested elements, at any depth
        if ($this->hasTagOwner($element)) {
            throw new Error('Unable to perform the action.');
        }

        $elementsService = Craft::$app->getElements();
        // A canonical nested element is part of its primary owner's content, which a draft can't authorize changing
        $canChangeCanonical = fn (): bool => (
            !$element instanceof NestedElementInterface ||
            !$element->getPrimaryOwnerId() ||
            !$element->getIsCanonical() ||
            $element->getIsDraft() ||
            $elementsService->canSaveCanonical($element, $user)
        );
        $authorized = match ($action) {
            // (a draft that shares a nested element can't authorize adding it to, or changing it in, a live owner)
            'save' => $elementsService->canSaveWithOwners($element, $user),
            'saveCanonical' => $elementsService->canSaveCanonical($element, $user),
            'delete' => $elementsService->canDelete($element, $user) && $canChangeCanonical(),
            'createDrafts' => $elementsService->canCreateDrafts($element, $user),
            default => throw new InvalidArgumentException("Invalid action: $action"),
        };

        if (!$authorized) {
            throw new Error('Unable to perform the action.');
        }
    }

    /**
     * Returns whether a nested element's owners, at any depth, include a tag.
     */
    private function hasTagOwner(ElementInterface $element): bool
    {
        $checked = [];
        $queue = [$element];

        while ($element = array_shift($queue)) {
            if (!$element instanceof NestedElementInterface) {
                continue;
            }

            foreach ([$element->getOwner(), $element->getPrimaryOwner(), ...$element->getOwners(['revisions' => false])] as $owner) {
                if (!$owner) {
                    continue;
                }
                if ($owner instanceof Tag) {
                    return true;
                }
                $key = $owner->id ? "id:$owner->id" : 'object:' . spl_object_id($owner);
                if (!isset($checked[$key])) {
                    $checked[$key] = true;
                    $queue[] = $owner;
                }
            }
        }

        return false;
    }

    /**
     * Normalize argument values in a recursive manner
     */
    protected function recursivelyNormalizeArgumentValues(ResolveInfo $resolveInfo, array $mutationArguments): array
    {
        return $this->_traverseAndNormalizeArguments($resolveInfo->fieldDefinition->args ?? [], $mutationArguments);
    }

    /**
     * Traverse an argument list recursively and normalize the values.
     */
    private function _traverseAndNormalizeArguments(array $argumentDefinitions, array $mutationArguments): array
    {
        $normalized = [];

        // Keep track of known argument names and the corresponding input types.
        /** @var FieldArgument $argumentDefinition */
        foreach ($argumentDefinitions as $argumentDefinition) {
            $typeDef = $argumentDefinition->getType();

            if ($typeDef instanceof WrappingType) {
                $typeDef = $typeDef->getWrappedType(true);
            }

            $this->argumentTypeDefsByName[$argumentDefinition->name] = $typeDef;
        }

        // Now look at the actual provided arguments
        foreach ($mutationArguments as $argumentName => $value) {
            if (is_numeric($argumentName)) {
                // If this just an array of values, iterate over those elements
                $normalized[$argumentName] = $this->_traverseAndNormalizeArguments($argumentDefinitions, $value);
            } else {
                // Find the relevant type def
                $argumentTypeDef = $this->argumentTypeDefsByName[$argumentName];

                // If it's an input object, traverse that, unless it was set to null
                if ($argumentTypeDef instanceof InputObjectType && is_array($value)) {
                    if (!empty($argumentTypeDef->getFields())) {
                        $value = $this->_traverseAndNormalizeArguments($argumentTypeDef->getFields(), $value);
                    }
                }

                // Use the normalizer, if it exists
                $normalizer = $argumentTypeDef->config['normalizeValue'] ?? null;
                if ($normalizer && is_callable($normalizer)) {
                    $normalized[$argumentName] = $normalizer($value);
                } else {
                    $normalized[$argumentName] = $value;
                }
            }
        }

        return $normalized;
    }
}
