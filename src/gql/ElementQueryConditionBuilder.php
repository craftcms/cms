<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql;

use Craft;
use craft\base\Component;
use craft\base\EagerLoadingFieldInterface;
use craft\base\Element;
use craft\base\FieldInterface;
use craft\base\FieldLayoutProviderInterface;
use craft\base\GqlInlineFragmentFieldInterface;
use craft\base\GqlInlineFragmentInterface;
use craft\db\QueryParam;
use craft\elements\db\EagerLoadPlan;
use craft\elements\Entry;
use craft\events\RegisterGqlEagerLoadableFields;
use craft\fields\Assets as AssetField;
use craft\fields\BaseRelationField;
use craft\fields\Categories as CategoryField;
use craft\fields\Entries as EntryField;
use craft\fields\Matrix;
use craft\fields\Users as UserField;
use craft\gql\interfaces\elements\Asset as AssetInterface;
use craft\helpers\ArrayHelper;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Site;
use craft\services\Gql;
use GraphQL\Language\AST\ArgumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Language\AST\ListValueNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\ObjectFieldNode;
use GraphQL\Language\AST\ObjectValueNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\WrappingType;
use WeakMap;
use yii\base\InvalidArgumentException;

/**
 * Class ElementQueryConditionBuilder.
 *
 * This class is used to analyze a GraphQL query tree based on its ResolveInfo object and generate an array of
 * [method => parameters] to be called on the element query to ensure eager-loading of everything applicable.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 */
class ElementQueryConditionBuilder extends Component
{
    /**
     * @event RegisterGqlEagerLoadableFields The event that is triggered when registering additional eager-loading nodes.
     *
     * Plugins get a chance to add their own eager-loadable fields.
     *
     * ---
     * ```php
     * use craft\events\RegisterGqlEagerLoadableFields;
     * use craft\gql\ElementQueryConditionBuilder;
     * use yii\base\Event;
     *
     * Event::on(ElementQueryConditionBuilder::class, ElementQueryConditionBuilder::EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS, function(RegisterGqlEagerLoadableFields $event) {
     *     // Add my fields
     *     $event->fieldList['myEagerLoadableField'] = ['*'];
     * });
     * ```
     *
     * @since 3.5.0
     */
    public const EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS = 'registerGqlEagerLoadableFields';

    public const LOCALIZED_NODENAME = 'localized';

    private ?ResolveInfo $_resolveInfo;

    private ArgumentManager $_argumentManager;

    private array $_fragments;
    private array $_eagerLoadableFieldsByContext = [];
    /**
     * @var string[]
     */
    private array $_transformableAssetProperties = ['url', 'width', 'height'];
    private array $_additionalEagerLoadableNodes;

    /**
     * @var array<string,EntryType>|null Entry types, indexed by their GraphQL type name
     */
    private ?array $_entryTypesByGqlTypeName = null;

    /**
     * @var WeakMap<EagerLoadPlan,string> The type names of the fragments that plans are selected within
     */
    private WeakMap $_fragmentTypeNamesByPlan;


    /**
     * @inheritdoc
     */
    public function __construct($config = [])
    {
        $this->_resolveInfo = $config['resolveInfo'] ?? null;
        $this->_fragmentTypeNamesByPlan = new WeakMap();
        unset($config['resolveInfo']);

        if ($this->_resolveInfo) {
            $this->_fragments = $this->_resolveInfo->fragments;
        }

        parent::__construct($config);

        // Cache all eager-loadable fields by context
        $allFields = Craft::$app->getFields()->getAllFields(false);

        foreach ($allFields as $field) {
            if ($field instanceof EagerLoadingFieldInterface) {
                $this->_eagerLoadableFieldsByContext[$field->context][$field->handle] = $field;
            }
        }
    }

    /**
     * Set the current ResolveInfo object.
     */
    public function setResolveInfo(ResolveInfo $resolveInfo): void
    {
        $this->_resolveInfo = $resolveInfo;
        $this->_fragments = $this->_resolveInfo->fragments;
    }

    /**
     * Set the current ResolveInfo object.
     *
     * @since 3.6.0
     */
    public function setArgumentManager(ArgumentManager $argumentManager): void
    {
        $this->_argumentManager = $argumentManager;
    }

    /**
     * Extract the query conditions based on the resolve information passed in the constructor.
     * Returns an array of [methodName => parameters] to be called on the element query.
     *
     * @param FieldInterface|null $startingParentField the starting parent field for the extraction, if any
     */
    public function extractQueryConditions(?FieldInterface $startingParentField = null): array
    {
        /** @var \ArrayObject $fieldNodes */
        $fieldNodes = $this->_resolveInfo->fieldNodes;

        if ($fieldNodes->count() === 0 || empty($fieldNodes[0])) {
            return [];
        }

        $startingNode = $fieldNodes[0];

        $rootPlan = new EagerLoadPlan();

        // Load up all eager loading rules.
        $extractedConditions = [
            'with' => $this->_traverseAndBuildPlans($startingNode, $rootPlan, $startingParentField, null, $startingParentField ? $startingParentField->context : 'global'),
        ];

        if (!empty($rootPlan->criteria['withTransforms'])) {
            $extractedConditions['withTransforms'] = $rootPlan->criteria['withTransforms'];
        }

        return $extractedConditions;
    }

    /**
     * Extract arguments from an array of argument nodes, substituting variables wit the real values.
     *
     * @param ArgumentNode[]|NodeList $argumentNodes
     */
    private function _extractArguments(NodeList|array $argumentNodes): array
    {
        $arguments = [];

        foreach ($argumentNodes as $argumentNode) {
            $arguments[$argumentNode->name->value] = $this->_extractArgumentValue($argumentNode);
        }

        return $arguments;
    }

    /**
     * Extract the value from an argument node, even if it's an array or a GraphQL variable.
     *
     */
    private function _extractArgumentValue(Node $argumentNode): mixed
    {
        // Deal with a raw object value.
        if ($argumentNode->kind === 'ObjectValue') {
            /** @var ObjectValueNode $argumentNode */
            $extractedValue = [];
            foreach ($argumentNode->fields as $fieldNode) {
                $extractedValue[$fieldNode->name->value] = $this->_extractArgumentValue($fieldNode);
            }
            return $extractedValue;
        }

        if (in_array($argumentNode->kind, ['Argument', 'Variable', 'ListValue', 'ObjectField'], true)) {
            /** @var ArgumentNode|VariableNode|ListValueNode|ObjectFieldNode $argumentNode */
            $argumentNodeValue = $argumentNode->value;

            switch ($argumentNodeValue->kind) {
                case 'Variable':
                    return $this->_resolveInfo->variableValues[$argumentNodeValue->name->value];
                case 'ListValue':
                    $extractedValue = [];
                    foreach ($argumentNodeValue->values as $value) {
                        $extractedValue[] = $this->_extractArgumentValue($value);
                    }
                    return $extractedValue;
                case 'ObjectValue':
                    $extractedValue = [];
                    foreach ($argumentNodeValue->fields as $fieldNode) {
                        $extractedValue[$fieldNode->name->value] = $this->_extractArgumentValue($fieldNode);
                    }
                    return $extractedValue;
                case 'NullValue':
                    return null;
                default:
                    return $argumentNodeValue->value;
            }
        }

        $value = $argumentNode->value ?? null;
        return $argumentNode->kind === 'IntValue' ? (int)$value : $value;
    }

    /**
     * Figure out whether a node in the parentfield is a special eager-loadable field.
     *
     */
    private function _isAdditionalEagerLoadableNode(string $nodeName, mixed $parentField): bool
    {
        $nodeList = $this->_getKnownSpecialEagerLoadNodes();

        if (isset($nodeList[$nodeName])) {
            // Top level - anything goes
            if ($parentField === null) {
                return true;
            }

            foreach ($nodeList[$nodeName] as $key => $value) {
                if ($key === '*' || $value === '*') {
                    return true;
                }

                if (is_string($value) && is_a($parentField, $value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Return true if the special field can be aliased when eager-loading.
     *
     */
    private function _canSpecialFieldBeAliased(string $nodeName): bool
    {
        $nodeList = $this->_getKnownSpecialEagerLoadNodes();

        if (isset($nodeList[$nodeName])) {
            return $nodeList[$nodeName]['canBeAliased'] ?? true;
        }

        return false;
    }

    /**
     * Get a list of all the known special eager load nodes and their allowed locations.
     */
    private function _getKnownSpecialEagerLoadNodes(): array
    {
        if (!isset($this->_additionalEagerLoadableNodes)) {
            $list = [
                'photo' => [UserField::class, 'canBeAliased' => false],
                'addresses' => [UserField::class, 'canBeAliased' => true],
                'author' => [EntryField::class, 'canBeAliased' => false],
                'uploader' => [AssetField::class, 'canBeAliased' => false],
                'parent' => [BaseRelationField::class, 'canBeAliased' => false],
                'ancestors' => [BaseRelationField::class, 'canBeAliased' => false],
                'children' => [BaseRelationField::class, 'canBeAliased' => true],
                'descendants' => [BaseRelationField::class, 'canBeAliased' => false],
                'currentRevision' => [BaseRelationField::class, 'canBeAliased' => false],
                'draftCreator' => [BaseRelationField::class, 'canBeAliased' => false],
                'drafts' => [BaseRelationField::class, Matrix::class, 'canBeAliased' => false],
                'revisions' => [BaseRelationField::class, Matrix::class, 'canBeAliased' => false],
                'revisionCreator' => [BaseRelationField::class, 'canBeAliased' => false],
                self::LOCALIZED_NODENAME => [CategoryField::class, EntryField::class],
            ];

            // Fire a 'registerGqlEagerLoadableFields' event
            if ($this->hasEventHandlers(self::EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS)) {
                $event = new RegisterGqlEagerLoadableFields(['fieldList' => $list]);
                $this->trigger(self::EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS, $event);
                $list = $event->fieldList;
            }

            $this->_additionalEagerLoadableNodes = $list;
        }

        return $this->_additionalEagerLoadableNodes;
    }

    /**
     * Extract arguments from the node's directives, if any.
     *
     */
    private function _extractTransformDirectiveArguments(Node $node): array
    {
        $arguments = [];
        if (isset($node->directives)) {
            $directives = $node->directives;
        } else {
            $directives = [];
        }

        foreach ($directives as $directive) {
            if ($directive->name->value === 'transform') {
                $arguments = $this->_extractArguments($directive->arguments ?? []);
                break;
            }
        }
        return $arguments;
    }

    /**
     * Prepare a list of transform arguments for return.
     *
     */
    private function _prepareTransformArguments(array $arguments): array
    {
        if ($arguments === []) {
            return [];
        }

        return [GqlHelper::prepareTransformArguments($arguments)];
    }

    /**
     * Resolves relation field arguments that name what the schema scopes by ID, such as `volume` for `volumeId`
     * or `section` for `sectionId`, into those IDs, and removes the conditions they cover from `$conditions`.
     *
     * Both set the same element query param, so the schema’s IDs would otherwise replace the IDs the argument
     * resolves to, rather than narrow them.
     *
     * @param array $conditions The conditions the schema enforces
     */
    private function _resolveScopedHandleArguments(BaseRelationField $field, array &$arguments, array &$conditions): void
    {
        foreach ($conditions as $idParam => $allowedIds) {
            if (!is_array($allowedIds) || !str_ends_with($idParam, 'Id')) {
                continue;
            }

            $param = substr($idParam, 0, -2);

            if (!isset($arguments[$param])) {
                continue;
            }

            $query = $field::elementType()::find();
            $query->$param(ArrayHelper::remove($arguments, $param));
            $predicates = array_map(
                QueryParam::parse(...),
                array_filter([$query->$idParam, $arguments[$idParam] ?? null], fn($predicate): bool => $predicate !== null),
            );
            unset($conditions[$idParam]);

            if ($field instanceof UserField) {
                // An empty list wouldn't limit which groups users belong to
                if ($allowedIds === []) {
                    $arguments['id'] = ['and', 1, 2];
                    continue;
                }

                // Users can belong to several groups, so the schema’s groups and each predicate are checked separately
                $checks = [$allowedIds];
                foreach ($predicates as $predicate) {
                    if ($predicate->values === [] && $predicate->operator !== QueryParam::NOT) {
                        $arguments['id'] = ['and', 1, 2];
                        continue 2;
                    }
                    if ($predicate->operator === QueryParam::AND) {
                        array_push($checks, ...$predicate->values);
                    } else {
                        $checks[] = [$predicate->operator, ...$predicate->values];
                    }
                }
                $arguments[$idParam] = ['and', ...$checks];
                continue;
            }

            // Every other element belongs to one volume, section, type, or group
            $ids = $allowedIds;
            foreach ($predicates as $predicate) {
                $ids = match ($predicate->operator) {
                    QueryParam::NOT => array_diff($ids, $predicate->values),
                    QueryParam::AND => count(array_unique($predicate->values)) === 1 ? array_intersect($ids, $predicate->values) : [],
                    default => array_intersect($ids, $predicate->values),
                };
            }

            if ($ids === []) {
                $arguments['id'] = ['and', 1, 2];
            } else {
                $arguments[$idParam] = array_values($ids);
            }
        }
    }

    /**
     * Return true if the tree parsed is an asset query tree.
     */
    private function _isInsideAssetQuery(): bool
    {
        if ($this->_resolveInfo->returnType instanceof WrappingType) {
            return $this->_resolveInfo->returnType->getWrappedType()->name === AssetInterface::getName();
        }

        return $this->_resolveInfo->returnType->name === AssetInterface::getName();
    }

    /**
     * Traverse child nodes of a GraphQL query formed as an AST.
     *
     * This method traverses all the child descendant nodes recursively for a GraphQL query AST node,
     * keeping track of where in the tree it currently resides to correctly build the `with` clause
     * for the resulting element query.
     *
     * @param Node $parentNode the parent node being traversed.
     * @param EagerLoadPlan $parentPlan The parent eager-loading plan
     * @param FieldInterface|null $parentField the current parent field, that we are in.
     * @param Node|null $wrappingFragment the wrapping fragment node, if any
     * @param string $context the context in which to search fields
     * @param GqlInlineFragmentInterface|null $fragmentEntity the entity of the inline fragment being traversed, if any
     */
    private function _traverseAndBuildPlans(Node $parentNode, EagerLoadPlan $parentPlan, ?FieldInterface $parentField = null, ?Node $wrappingFragment = null, string $context = 'global', ?GqlInlineFragmentInterface $fragmentEntity = null): array
    {
        $subNodes = $parentNode->selectionSet->selections ?? [];
        $plans = [];

        $rootOfAssetQuery = $parentField === null && $this->_isInsideAssetQuery();

        if ($rootOfAssetQuery) {
            // If this is a root asset query that has transform directive defined
            // We should eager-load transforms using the directive's arguments
            $transformArguments = $this->_prepareTransformArguments($this->_extractTransformDirectiveArguments($parentNode));
            if ($transformArguments !== []) {
                $parentPlan->criteria['withTransforms'] = $transformArguments;
            }
        }

        $countedHandles = [];

        // For each subnode that is a direct descendant
        foreach ($subNodes as $subNode) {
            $nodeName = $subNode->name->value ?? null;

            // If that's a GraphQL field
            if ($subNode instanceof FieldNode) {
                /** @var FieldInterface|null $craftContentField */
                $craftContentField = $this->_eagerLoadableFieldsByContext[$context][$nodeName] ?? null;

                // Resolve the node through the fragment's field layout, so layout handle overrides are eager-loaded
                // and a node never resolves to another field that merely has the same global handle
                if ($fragmentEntity instanceof FieldLayoutProviderInterface) {
                    $layoutField = $fragmentEntity->getFieldLayout()->getFieldByHandle($nodeName);
                    if ($layoutField instanceof EagerLoadingFieldInterface) {
                        $craftContentField = $layoutField;
                    } elseif ($layoutField !== null) {
                        $craftContentField = null;
                    }
                }

                // Within a Matrix field, a node named like an element attribute such as `drafts` is only a custom field if
                // the fragment's own field layout has that field
                if (
                    $craftContentField &&
                    $parentField instanceof Matrix &&
                    $this->_isAdditionalEagerLoadableNode($nodeName, $parentField) &&
                    (
                        !$fragmentEntity instanceof FieldLayoutProviderInterface ||
                        $fragmentEntity->getFieldLayout()->getFieldByHandle($nodeName)?->id !== $craftContentField->id
                    )
                ) {
                    $craftContentField = null;
                }

                $transformableAssetProperty = ($rootOfAssetQuery || $parentField instanceof AssetField) && in_array($nodeName, $this->_transformableAssetProperties, true);
                $isAssetField = $craftContentField instanceof AssetField;
                $isSpecialField = (
                    $this->_isAdditionalEagerLoadableNode($nodeName, $parentField) &&
                    // Custom fields named like element attributes are only told apart within a fragment whose layout has them
                    (!$craftContentField || !$fragmentEntity instanceof FieldLayoutProviderInterface) &&
                    // Generated fields named like element attributes resolve to their own values
                    (!$fragmentEntity instanceof FieldLayoutProviderInterface || !ArrayHelper::contains($fragmentEntity->getFieldLayout()->getGeneratedFields(), 'handle', $nodeName, true))
                );
                $canBeAliased = !$isSpecialField || $this->_canSpecialFieldBeAliased($nodeName);

                $possibleTransforms = $transformableAssetProperty || $isAssetField;
                $otherEagerLoadableNode = $nodeName === Gql::GRAPHQL_COUNT_FIELD;

                // That is a Craft field that can be eager-loaded or is a special eager-loadable field
                if ($possibleTransforms || $craftContentField || $otherEagerLoadableNode || $isSpecialField) {
                    $plan = new EagerLoadPlan();

                    // Any arguments?
                    $arguments = $this->_extractArguments($subNode->arguments);

                    $transformEagerLoadArguments = [];

                    // If it's a place where we can have transforms defined, grab the possible values from directive as well
                    if ($isAssetField) {
                        $transformEagerLoadArguments = $this->_extractTransformDirectiveArguments($subNode);
                    }

                    if ($transformableAssetProperty) {
                        $transformEagerLoadArguments = array_merge_recursive($this->_extractTransformDirectiveArguments($subNode), $arguments);

                        // Also, these can't have any arguments.
                        $arguments = [];
                    }

                    // If we've found any eager-loadable transforms, massage the data.
                    if ($transformEagerLoadArguments !== []) {
                        $transformEagerLoadArguments = $this->_prepareTransformArguments($transformEagerLoadArguments);
                        // If the property is transformable, then merge into the _parent_ plan.
                        if ($transformableAssetProperty) {
                            $parentPlan->criteria['withTransforms'] = array_merge_recursive($parentPlan->criteria['withTransforms'] ?? [], $transformEagerLoadArguments);
                        } else {
                            $plan->criteria['withTransforms'] = array_merge_recursive($plan->criteria['withTransforms'] ?? [], $transformEagerLoadArguments);
                        }
                    }

                    // If this a custom Craft content field
                    if ($craftContentField) {
                        /** @var FieldInterface|EagerLoadingFieldInterface $craftContentField */
                        $additionalArguments = $craftContentField->getEagerLoadingGqlConditions();

                        // Load additional requirements enforced by schema, enforcing permissions to see content
                        if ($additionalArguments === null) {
                            // If `false` was returned, make sure nothing is returned by setting a constraint that always fails.
                            $arguments = ['id' => ['and', 1, 2]];
                        } else {
                            if ($craftContentField instanceof BaseRelationField) {
                                $this->_resolveScopedHandleArguments($craftContentField, $arguments, $additionalArguments);
                            }

                            // Loop through what schema allows for this content type.
                            // Enforced arguments are always (re)added at the end, so they're applied after any
                            // client-supplied arguments that set the same query param (e.g. `section` → `sectionId`).
                            foreach ($additionalArguments as $argumentName => $argumentValue) {
                                // If they also want to filter by field that is enforced by schema.
                                // (Non-array values, such as `editable`, are always enforced as-is.)
                                if (isset($arguments[$argumentName]) && is_array($argumentValue)) {
                                    if (!is_array($arguments[$argumentName])) {
                                        $arguments[$argumentName] = [$arguments[$argumentName]];
                                    }

                                    // See what remains after we enforce the scope by schema.
                                    $allowed = array_intersect($arguments[$argumentName], $argumentValue);

                                    // If they wanted to filter by values that were not allowed by schema, make it impossible
                                    if ($allowed === []) {
                                        $arguments = ['id' => ['and', 1, 2]];
                                        break;
                                    }

                                    // Otherwise, allow the overlapping things.
                                    unset($arguments[$argumentName]);
                                    $arguments[$argumentName] = $allowed;
                                } else {
                                    // Otherwise, just add their filters to the list.
                                    unset($arguments[$argumentName]);
                                    $arguments[$argumentName] = $argumentValue;
                                }
                            }
                        }

                        // For relational fields, prepare the arguments.
                        if ($craftContentField instanceof EagerLoadingFieldInterface) {
                            $arguments = $this->_argumentManager->prepareArguments($arguments);
                        }
                    }

                    // See if the field was aliased in the query
                    $alias = ($canBeAliased && !(empty($subNode->alias)) && !empty($subNode->alias->value)) ? $subNode->alias->value : null;

                    // If they're angling for the count field, alias it so each count field gets their own eager-load arguments.
                    if ($nodeName === Gql::GRAPHQL_COUNT_FIELD) {
                        $countedHandles[] = $arguments['field'];
                        continue;
                    }

                    if (!$transformableAssetProperty) {
                        $plan->handle = $nodeName;
                        $plan->alias = $alias ?: $nodeName;

                        // Add this to the eager loading list.
                        /** @var InlineFragmentNode|FragmentDefinitionNode|null $wrappingFragment */
                        if ($wrappingFragment) {
                            $this->_fragmentTypeNamesByPlan[$plan] = $wrappingFragment->typeCondition->name->value;
                            $plan->when = function(Element $element) use ($wrappingFragment): bool {
                                $typeName = $wrappingFragment->typeCondition->name->value;
                                if (preg_match('/^(\w+)Interface$/', $typeName, $match)) {
                                    return str_ends_with($element->getGqlTypeName(), "_{$match[1]}");
                                }
                                return $element->getGqlTypeName() === $typeName;
                            };
                        }
                        $plan->criteria = array_merge_recursive($plan->criteria, $this->_argumentManager->prepareArguments($arguments));
                    }

                    // If it has any more selections, build the plans recursively
                    if (!empty($subNode->selectionSet)) {
                        if ($craftContentField) {
                            // Relational fields should reset context to global.
                            if ($craftContentField instanceof BaseRelationField) {
                                $traverseContext = 'global';
                            } else {
                                $traverseContext = $craftContentField->context;
                            }
                        } else {
                            $traverseContext = $context;
                        }

                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $nodeName === self::LOCALIZED_NODENAME ? $parentField : $craftContentField, $wrappingFragment, $traverseContext);
                    }
                }
                // If not, see if it's a fragment
            } elseif ($subNode instanceof InlineFragmentNode || $subNode instanceof FragmentSpreadNode) {
                $plan = new EagerLoadPlan();

                // For named fragments, replace the node with the actual fragment.
                if ($subNode instanceof FragmentSpreadNode) {
                    $subNode = $this->_fragments[$nodeName];
                }

                // If we are inside a field that supports different subtypes, it should implement the appropriate interface
                if ($parentField instanceof GqlInlineFragmentFieldInterface) {
                    // Get the Craft entity that correlates to the fragment
                    // Build the prefix, load the context and proceed in a recursive manner
                    try {
                        $gqlFragmentEntity = $parentField->getGqlFragmentEntityByName($subNode->typeCondition->name->value);
                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $gqlFragmentEntity->getFieldContext(), $gqlFragmentEntity);

                        $plan->nested = $this->_prefixFragmentPlans($plan->nested, $gqlFragmentEntity, $parentField);
                        // This is to be expected, depending on whether the fragment is targeted towards the field itself instead of its subtypes.
                    } catch (InvalidArgumentException) {
                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $context, $fragmentEntity);
                    }
                    // If we are not, just expand the fragment and traverse it as if on the same level in the query tree
                } else {
                    // Root-level entry type fragments (`... on news_Entry`) provide their entry type's field layout
                    $typeFragmentEntity = $this->_entryTypeByGqlTypeName($subNode->typeCondition->name->value ?? null);
                    $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $context, $typeFragmentEntity ?? $fragmentEntity);
                    if ($typeFragmentEntity) {
                        $plan->nested = $this->_prefixFragmentPlans($plan->nested, $typeFragmentEntity, $parentField);
                    }
                }
            }

            if (isset($plan)) {
                if (!empty($plan->handle)) {
                    $plans[] = $plan;
                } elseif ($plan->nested !== []) {
                    // Unpack plans generated by parsing fragments.
                    foreach ($plan->nested as $nestedPlan) {
                        $plans[] = $nestedPlan;
                    }
                }
                unset($plan);
            }
        }

        // Count plans from nested fragments are rebuilt here, from the selections of their field at this level in
        // fragments on the same type, so the unaliased selection is preferred across sibling and nested fragments
        $nestedCountPlans = [];
        foreach ($plans as $i => $plan) {
            if ($plan->count) {
                $nestedCountPlans[preg_replace('/^.*:/', '', (string)$plan->handle)][] = $plan;
                unset($plans[$i]);
            }
        }
        $plans = array_values($plans);

        // For each required count
        foreach (array_unique([...$countedHandles, ...array_keys($nestedCountPlans)]) as $countedHandle) {
            $isCountedHere = in_array($countedHandle, $countedHandles, true);
            $nestedKeys = [];
            foreach ($nestedCountPlans[$countedHandle] ?? [] as $plan) {
                $nestedKeys[$this->_fragmentTypeNamesByPlan[$plan] ?? ''] = true;
            }
            $countPlans = [];

            // Count the elements a selected list of the same field would query, so the count gets the same arguments
            // (including the ones the schema enforces). Counts get their own plans, rather than flagging the list's plan,
            // so the list is still eager-loaded with its own limit, and the count is stored under the field's handle
            // rather than the list's alias, which is where the `_count` field looks for it.
            foreach ($plans as $plan) {
                // Plans from entry type fragments have the entry type's prefix
                if ($plan->count || ($plan->handle !== $countedHandle && !str_ends_with((string)$plan->handle, ":$countedHandle"))) {
                    continue;
                }

                // Fragments on different types get their own counts. If the field is selected more than once for the
                // same type, prefer the arguments of the selection that isn't aliased.
                $key = $this->_fragmentTypeNamesByPlan[$plan] ?? '';
                if (!$isCountedHere && !isset($nestedKeys[$key])) {
                    continue;
                }

                $isAliased = $plan->alias !== $plan->handle;
                if (isset($countPlans[$key]) && ($isAliased || !$countPlans[$key][1])) {
                    continue;
                }

                $countPlans[$key] = [
                    new EagerLoadPlan([
                        'handle' => $plan->handle,
                        'alias' => $plan->handle,
                        'criteria' => $plan->criteria,
                        'count' => true,
                        'when' => $plan->when,
                    ]),
                    $isAliased,
                ];
            }

            // If the field isn't selected, count all of its elements
            if ($isCountedHere && $countPlans === []) {
                $plan = new EagerLoadPlan([
                    'handle' => $countedHandle,
                    'alias' => $countedHandle,
                    'count' => true,
                ]);
                if ($wrappingFragment instanceof InlineFragmentNode || $wrappingFragment instanceof FragmentDefinitionNode) {
                    $this->_fragmentTypeNamesByPlan[$plan] = $wrappingFragment->typeCondition->name->value;
                }
                $plans[] = $plan;
            }

            // A later count replaces an earlier one for the elements both apply to, so apply nested counts that weren't
            // rebuilt first, then the counts of aliased selections, then of unaliased ones, the narrowest fragments last
            foreach ($nestedCountPlans[$countedHandle] ?? [] as $plan) {
                if (!isset($countPlans[$this->_fragmentTypeNamesByPlan[$plan] ?? ''])) {
                    $plans[] = $plan;
                }
            }

            foreach ($countPlans as $key => [$plan]) {
                $this->_fragmentTypeNamesByPlan[$plan] = $key;
            }
            usort($countPlans, fn(array $a, array $b): int => [!$a[1], $a[0]->when !== null] <=> [!$b[1], $b[0]->when !== null]);
            array_push($plans, ...array_column($countPlans, 0));
        }

        // Ensure each eager-loading plan is limited to fetching elements enabled by the current schema
        $allowedSiteIds = array_map(fn(Site $site): ?int => $site->id, GqlHelper::getAllowedSites());
        foreach ($plans as $plan) {
            $plan->siteIds = is_array($plan->siteIds) ? array_intersect($plan->siteIds, $allowedSiteIds) : $allowedSiteIds;
        }

        return $plans;
    }

    public function canNodeBeAliased(string $nodeName, $parentField = null): bool
    {
        return !$this->_isAdditionalEagerLoadableNode($nodeName, $parentField) || $this->_canSpecialFieldBeAliased($nodeName);
    }

    /**
     * Prefixes the custom field plans built within a fragment with the fragment entity's eager-loading prefix.
     *
     * If the entity has a field layout, only plans for its eager-loadable fields take the prefix, so element attributes
     * such as `drafts` and other built-in handles such as `authors` don't. Plans for handles that the layout gives to a
     * field that can't be eager-loaded are dropped. Plans that are already prefixed are left alone.
     *
     * @param EagerLoadPlan[] $plans
     * @return EagerLoadPlan[]
     */
    private function _prefixFragmentPlans(array $plans, GqlInlineFragmentInterface $fragmentEntity, ?FieldInterface $parentField): array
    {
        foreach ($plans as $i => $plan) {
            // Plans from a nested fragment on the same type are already prefixed
            if (str_contains((string)$plan->handle, ':')) {
                continue;
            }

            if ($fragmentEntity instanceof FieldLayoutProviderInterface) {
                $layoutField = $fragmentEntity->getFieldLayout()->getFieldByHandle((string)$plan->handle);

                if (!$layoutField) {
                    continue;
                }

                if (!$layoutField instanceof EagerLoadingFieldInterface) {
                    unset($plans[$i]);
                    continue;
                }
            } elseif ($this->_isAdditionalEagerLoadableNode((string)$plan->handle, $parentField)) {
                continue;
            }

            $newHandle = StringHelper::removeLeft($fragmentEntity->getEagerLoadingPrefix() . ':' . $plan->handle, ':');
            if ($plan->handle === $plan->alias) {
                $plan->alias = $newHandle;
            }
            $plan->handle = $newHandle;
        }

        return array_values($plans);
    }

    /**
     * Returns the entry type for a GraphQL type name (e.g. `news_Entry`), if there is one.
     */
    private function _entryTypeByGqlTypeName(?string $name): ?EntryType
    {
        if ($name === null) {
            return null;
        }
        if ($this->_entryTypesByGqlTypeName === null) {
            $this->_entryTypesByGqlTypeName = [];
            foreach (Craft::$app->getEntries()->getAllEntryTypes() as $entryType) {
                $this->_entryTypesByGqlTypeName[Entry::gqlTypeName($entryType)] = $entryType;
            }
        }
        return $this->_entryTypesByGqlTypeName[$name] ?? null;
    }
}
