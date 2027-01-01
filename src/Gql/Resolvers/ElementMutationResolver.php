<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Resolvers;

use CraftCms\Cms\Element\Attributes\ElementProperty;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementLocks;
use CraftCms\Cms\Element\Enums\ElementPropertyType;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Gql\Events\ElementPopulated;
use CraftCms\Cms\Gql\Events\ElementPopulating;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Support\Facades\Elements;
use GraphQL\Error\Error;
use GraphQL\Error\UserError;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\InputObjectField;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\WrappingType;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * @since 6.0.0
 */
abstract class ElementMutationResolver extends MutationResolver
{
    /**
     * Constant used to reference content fields in resolution data storage.
     */
    public const string CONTENT_FIELD_KEY = '_contentFields';

    /**
     * @var string[]
     */
    protected array $immutableAttributes = ['id', 'uid'];

    /**
     * @template T of ElementInterface
     *
     * @param  T  $element
     * @param  array<string, mixed>  $arguments
     * @return T
     *
     * @throws GqlException if data not found.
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
        event($event = new ElementPopulating(
            resolverClass: static::class,
            arguments: $arguments,
            element: $element,
        ));
        $arguments = $event->arguments;
        $element = $event->element;

        // For authenticated requests, custom field values are set after everything else, so field layout conditions
        // can be evaluated against the populated element
        $authenticated = GqlHelper::getSchemaUser() !== null;
        $fieldValues = [];

        foreach ($arguments as $argument => $value) {
            if (isset($contentFields[$argument])) {
                if (! $normalized) {
                    $value = $this->normalizeValue($argument, $value);
                }
                if ($authenticated) {
                    $fieldValues[$argument] = $value;
                } else {
                    $element->setFieldValueFromRequest($argument, $value);
                }
            } elseif ($element->canSetProperty($argument)) {
                // GraphQL passes `ID` arguments as strings, but element ID properties are typed as integers
                if (
                    is_string($value) &&
                    (ElementProperty::all($element::class)[$argument] ?? null)?->type === ElementPropertyType::Id &&
                    ($id = filter_var($value, FILTER_VALIDATE_INT)) !== false
                ) {
                    $value = $id;
                }
                $element->{$argument} = $value;
            }
        }

        if ($fieldValues !== []) {
            GqlHelper::populateFieldValues($element, $fieldValues);
        }

        // Fire an 'afterMutationPopulateElement' event
        event($event = new ElementPopulated(
            resolverClass: static::class,
            arguments: $arguments,
            element: $element,
        ));

        return $event->element;
    }

    /**
     * @throws UserError if validation errors.
     */
    protected function saveElement(ElementInterface $element): ElementInterface
    {
        $this->requireUserAuthorization($element, 'save');

        /** @var Element $element */
        if ($element->enabled && $element->ruleset->inScenarios(ElementRules::SCENARIO_DEFAULT)) {
            $element->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        }

        try {
            app(ElementLocks::class)->withLock($element, fn () => Elements::saveElement($element));
        } catch (LockTimeoutException) {
            abort(500, 'Could not acquire a lock to save the element.');
        }

        if ($element->errors()->count()) {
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
     * @param  string  $action  `save`, `saveCanonical`, `delete`, or `createDrafts`
     *
     * @throws Error
     */
    protected function requireUserAuthorization(ElementInterface $element, string $action): void
    {
        $user = GqlHelper::getSchemaUser();

        if (! $user) {
            return;
        }

        if (! in_array($action, ['save', 'saveCanonical', 'delete', 'createDrafts'], true)) {
            throw new InvalidArgumentException("Invalid action: $action");
        }

        $gate = Gate::forUser($user);
        $authorized = match ($action) {
            // (a draft that shares a nested element can't authorize adding it to, or changing it in, a live owner)
            'save' => $gate->allows('saveWithOwners', $element),
            // (a canonical nested element is part of its primary owner's content, which a draft can't authorize changing)
            'delete' => $gate->allows('delete', $element) && (
                ! $element instanceof NestedElementInterface ||
                ! $element->getPrimaryOwnerId() ||
                ! $element->getIsCanonical() ||
                $element->getIsDraft() ||
                $gate->allows('saveCanonical', $element)
            ),
            default => $gate->allows($action, $element),
        };

        if (! $authorized) {
            throw new Error('Unable to perform the action.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $mutationArguments
     * @return array<array-key, mixed>
     */
    protected function recursivelyNormalizeArgumentValues(ResolveInfo $resolveInfo, array $mutationArguments): array
    {
        $arguments = array_values(array_filter(
            $resolveInfo->fieldDefinition->args ?? [],
            fn (object $argument): bool => $argument instanceof Argument,
        ));

        return $this->_traverseAndNormalizeArguments($arguments, $mutationArguments);
    }

    /**
     * @param  array<array-key, Argument|InputObjectField>  $argumentDefinitions
     * @param  array<array-key, mixed>  $mutationArguments
     * @return array<array-key, mixed>
     */
    private function _traverseAndNormalizeArguments(array $argumentDefinitions, array $mutationArguments): array
    {
        $normalized = [];
        $argumentTypeDefsByName = [];

        // Keep track of known argument names and the corresponding input types.
        /** @var Argument $argumentDefinition */
        foreach ($argumentDefinitions as $argumentDefinition) {
            $typeDef = $argumentDefinition->getType();

            if ($typeDef instanceof WrappingType) {
                $typeDef = $typeDef->getInnermostType();
            }

            $argumentTypeDefsByName[$argumentDefinition->name] = $typeDef;
        }

        // Now look at the actual provided arguments
        foreach ($mutationArguments as $argumentName => $value) {
            if (is_numeric($argumentName)) {
                // If this just an array of values, iterate over those elements
                $normalized[$argumentName] = $this->_traverseAndNormalizeArguments($argumentDefinitions, $value);
            } else {
                // Find the relevant type def
                $argumentTypeDef = $argumentTypeDefsByName[$argumentName];

                // If it's an input object, traverse that, unless it was set to null
                if ($argumentTypeDef instanceof InputObjectType && is_array($value)) {
                    if (! empty($argumentTypeDef->getFields())) {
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
