<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql;

use Closure;
use Craft;
use craft\base\Component;
use craft\base\EagerLoadingFieldInterface;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\FieldLayoutProviderInterface;
use craft\base\GqlInlineFragmentFieldInterface;
use craft\base\GqlInlineFragmentInterface;
use craft\base\NestedElementInterface;
use craft\db\FixedOrderExpression;
use craft\db\QueryParam;
use craft\elements\Address;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\Tag;
use craft\elements\User;
use craft\events\RegisterGqlEagerLoadableFields;
use craft\fields\Addresses as AddressesField;
use craft\fields\Assets as AssetField;
use craft\fields\BaseRelationField;
use craft\fields\Categories as CategoryField;
use craft\fields\Entries as EntryField;
use craft\fields\Matrix;
use craft\fields\Users as UserField;
use craft\gql\interfaces\elements\Asset as AssetInterface;
use craft\gql\types\input\criteria\AssetRelation;
use craft\gql\types\input\criteria\CategoryRelation;
use craft\gql\types\input\criteria\EntryRelation;
use craft\gql\types\input\criteria\TagRelation;
use craft\gql\types\input\criteria\UserRelation;
use craft\helpers\ArrayHelper;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\Site;
use craft\services\Gql;
use GraphQL\Error\UserError;
use GraphQL\Executor\Values;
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
use GraphQL\Language\AST\SelectionSetNode;
use GraphQL\Language\AST\VariableNode;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use GraphQL\Type\Definition\WrappingType;
use GraphQL\Utils\AST;
use WeakMap;
use yii\base\InvalidArgumentException;
use yii\db\Expression;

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
     * Event::on(ElementQueryConditionBuilder::class, ElementQueryConditionBuilder::EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS, function (RegisterGqlEagerLoadableFields $event) {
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
     * @var array<string, array> The criteria of `_count` fields, indexed by context and handle
     */
    private array $_countedFieldCriteriaByHandle = [];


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

    /** @internal */
    public function resolveMutationRelation(Entry $entry, ResolveInfo $info, ArgumentManager $arguments): ElementCollection|ElementInterface|null
    {
        $alias = self::mutationAlias($info->fieldNodes[0]);
        $single = in_array($info->fieldName, ['parent', 'currentRevision'], true);
        if ($single) {
            $entry = clone $entry;
        } elseif (($history = $entry->getEagerLoadedElements($alias)) !== null) {
            return $history;
        }

        // Entries returned by next and prev can be queried separately from the saved entry.
        $this->setResolveInfo($info);
        $this->setArgumentManager($arguments);
        $selections = new NodeList([...$info->fieldNodes]);
        $parent = new FieldNode(['selectionSet' => new SelectionSetNode(['selections' => $selections])]);
        $plans = $this->_traverseAndBuildPlans($parent, new EagerLoadPlan(), fragmentEntity: $entry->getType(), elementType: Entry::class, resolvingSingle: $single);
        Craft::$app->getElements()->eagerLoadElements(Entry::class, [$entry], $plans);

        return match ($info->fieldName) {
            'parent' => $entry->getParent(),
            'currentRevision' => $entry->getCurrentRevision(),
            default => $entry->getEagerLoadedElements($alias),
        };
    }

    /** @internal */
    public static function mutationAlias(FieldNode $node): string
    {
        return $node->alias ? $node->name->value . '@' . $node->alias->value : $node->name->value;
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
        if ($fieldNodes->count() > 1 && $startingNode->selectionSet) {
            $startingNode = clone $startingNode;
            $startingNode->selectionSet = clone $startingNode->selectionSet;
            foreach (array_slice($fieldNodes->getArrayCopy(), 1) as $node) {
                $startingNode->selectionSet->selections = $startingNode->selectionSet->selections->merge($node->selectionSet->selections ?? []);
            }
        }

        $rootPlan = new EagerLoadPlan();
        $returnType = $this->_resolveInfo->returnType;
        $entryType = $startingParentField === null && $returnType instanceof ObjectType
            ? $this->_entryTypeByGqlTypeName($returnType->name)
            : null;

        // Load up all eager loading rules.
        $plans = $this->_traverseAndBuildPlans($startingNode, $rootPlan, $startingParentField, null, $startingParentField ? $startingParentField->context : 'global', $entryType, $this->_sourceElementType($startingParentField));
        $extractedConditions = ['with' => $plans];

        if (!empty($rootPlan->criteria['withTransforms'])) {
            $extractedConditions['withTransforms'] = $rootPlan->criteria['withTransforms'];
        }

        return $extractedConditions;
    }

    /**
     * Extract arguments from an array of argument nodes, substituting variables wit the real values.
     *
     * @param ArgumentNode[]|ObjectFieldNode[]|NodeList $argumentNodes
     */
    private function _extractArguments(NodeList|array $argumentNodes): array
    {
        $arguments = [];

        foreach ($argumentNodes as $argumentNode) {
            if ($argumentNode->value instanceof VariableNode && !array_key_exists($argumentNode->value->name->value, $this->_resolveInfo->variableValues)) {
                continue;
            }
            $name = $argumentNode->name->value;
            $type = match ($name) {
                'relatedToEntries' => Type::listOf(EntryRelation::getType()),
                'relatedToAssets' => Type::listOf(AssetRelation::getType()),
                'relatedToUsers' => Type::listOf(UserRelation::getType()),
                'relatedToCategories' => Type::listOf(CategoryRelation::getType()),
                'relatedToTags' => Type::listOf(TagRelation::getType()),
                default => null,
            };
            $arguments[$name] = $type !== null
                ? AST::valueFromAST($argumentNode->value, $type, $this->_resolveInfo->variableValues)
                : $this->_extractArgumentValue($argumentNode);
        }

        return $arguments;
    }

    /**
     * Extract the value from an argument node, even if it's an array or a GraphQL variable.
     */
    private function _extractArgumentValue(Node $argumentNode): mixed
    {
        if ($argumentNode instanceof VariableNode) {
            return $this->_resolveInfo->variableValues[$argumentNode->name->value] ?? null;
        }

        // Deal with a raw object value.
        if ($argumentNode->kind === 'ObjectValue') {
            /** @var ObjectValueNode $argumentNode */
            return $this->_extractArguments($argumentNode->fields);
        }

        if (in_array($argumentNode->kind, ['Argument', 'ListValue', 'ObjectField'], true)) {
            /** @var ArgumentNode|ListValueNode|ObjectFieldNode $argumentNode */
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
                    return $this->_extractArguments($argumentNodeValue->fields);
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
     * Returns whether the active schema defines a special eager-loadable node.
     *
     * Unknown fields aren’t rejected outside of debug mode, so without this, arguments on a node that the schema
     * leaves out would still filter the eager-loaded (and counted) elements. This mirrors the conditional fields
     * defined by the element interfaces.
     *
     * @param string|null $elementType The type of the elements the node is on, if it's known
     */
    private function _isSpecialNodeInSchema(string $nodeName, ?string $elementType): bool
    {
        // On element types that don't have it, a node named like a built-in relation is a custom field
        if (!$this->_isBuiltInRelation($nodeName, $elementType)) {
            return true;
        }

        return match ($nodeName) {
            'author', 'authors', 'uploader' => GqlHelper::canQueryAllUsers(),
            'draftCreator' => GqlHelper::canQueryDrafts() && GqlHelper::canQueryAllUsers(),
            'revisionCreator' => GqlHelper::canQueryRevisions() && GqlHelper::canQueryAllUsers(),
            'drafts' => GqlHelper::canQueryDrafts(),
            'currentRevision', 'revisions' => GqlHelper::canQueryRevisions(),
            'photo' => GqlHelper::isSchemaAwareOf('volumes.' . Craft::$app->getProjectConfig()->get('users.photoVolumeUid')),
            default => true,
        };
    }

    /**
     * Returns whether the eager-loader resolves a handle to a built-in relation, rather than a custom field, for
     * elements of a type.
     *
     * `author` and `authors` are only built-in relations on entries, `uploader` on assets, and `photo` and `addresses`
     * on users. Unknown element types are treated as having them.
     *
     * @param string|null $elementType The type of the elements, if it's known
     */
    private function _isBuiltInRelation(string $handle, ?string $elementType): bool
    {
        $ownerType = match ($handle) {
            'author', 'authors' => Entry::class,
            'uploader' => Asset::class,
            'photo', 'addresses' => User::class,
            default => null,
        };

        if ($ownerType !== null) {
            return $elementType === null || is_a($elementType, $ownerType, true);
        }

        return isset($this->_getKnownSpecialEagerLoadNodes()[$handle]);
    }

    /**
     * Returns the type of the elements a node eager-loads, if it's known.
     *
     * @param string|null $elementType The type of the elements the node is on, if it's known
     */
    private function _nestedElementType(string $nodeName, ?FieldInterface $craftContentField, ?FieldInterface $layoutField, ?string $elementType): ?string
    {
        // Unless it's a field in the fragment's layout, the eager-loader resolves a built-in relation before custom fields
        if (!$layoutField instanceof EagerLoadingFieldInterface && $this->_isBuiltInRelation($nodeName, $elementType)) {
            return match ($nodeName) {
                'author', 'authors', 'uploader', 'draftCreator', 'revisionCreator' => User::class,
                'photo' => Asset::class,
                'addresses' => Address::class,
                'parent', 'ancestors', 'children', 'descendants', 'currentRevision', 'drafts', 'revisions', self::LOCALIZED_NODENAME => $elementType,
                default => null,
            };
        }

        return $craftContentField ? $this->_sourceElementType($craftContentField) : null;
    }

    /**
     * Returns the type of the elements within a field, or at the root of the query if there's no field, if it's known.
     */
    private function _sourceElementType(?FieldInterface $parentField): ?string
    {
        if ($parentField instanceof BaseRelationField) {
            return $parentField::elementType();
        }

        if ($parentField instanceof Matrix) {
            return Entry::class;
        }

        if ($parentField instanceof AddressesField) {
            return Address::class;
        }

        if ($parentField !== null) {
            return null;
        }

        return $this->_elementTypeByGqlType(Type::getNamedType($this->_resolveInfo->returnType));
    }

    /**
     * Returns the type of the elements a GraphQL type is for, if it's known.
     *
     * A union, such as the one a section's entries query returns, is for an element type if all its types are.
     */
    private function _elementTypeByGqlType(?Type $type): ?string
    {
        if ($type instanceof UnionType) {
            $elementTypes = array_unique(array_map($this->_elementTypeByGqlType(...), $type->getTypes()));
            return count($elementTypes) === 1 ? $elementTypes[array_key_first($elementTypes)] : null;
        }

        if ($type === null) {
            return null;
        }

        $elementType = $this->_elementTypeByGqlTypeName($type->name);
        if ($elementType === null && $type instanceof ObjectType) {
            foreach ($type->getInterfaces() as $interface) {
                $elementType ??= $this->_elementTypeByGqlTypeName($interface->name);
            }
        }

        return $elementType;
    }

    /**
     * Returns the type of the elements a GraphQL type is for, by the type's name, if it's known.
     */
    private function _elementTypeByGqlTypeName(string $name): ?string
    {
        return match ($name) {
            'EntryInterface' => Entry::class,
            'AssetInterface' => Asset::class,
            'UserInterface' => User::class,
            'CategoryInterface' => Category::class,
            'TagInterface' => Tag::class,
            'GlobalSetInterface' => GlobalSet::class,
            'AddressInterface' => Address::class,
            default => $this->_entryTypeByGqlTypeName($name) ? Entry::class : null,
        };
    }

    /**
     * Returns the eager-loadable field that has a handle in the field layouts, as the eager-loader resolves it.
     *
     * The handle can have a field layout provider’s handle as a prefix, such as `news:relatedEntries`.
     *
     * @param string|null $elementType The type of the elements the handle is on, if it's known
     *
     * @return (FieldInterface&EagerLoadingFieldInterface)|false|null The field, `null` if no field layout has an
     * eager-loadable field with the handle, or `false` if different fields have it
     */
    private function _resolveFieldByLayoutHandle(string $handle, ?string $elementType): FieldInterface|false|null
    {
        if (str_contains($handle, ':')) {
            [$providerHandle, $fieldHandle] = explode(':', $handle, 2);
        } else {
            $providerHandle = null;
            $fieldHandle = $handle;
        }

        $field = null;
        // The eager-loader resolves handles through the element type's field layouts, which have their providers set
        $fieldLayouts = $elementType !== null && is_subclass_of($elementType, ElementInterface::class)
            ? $elementType::fieldLayouts(null)
            : Craft::$app->getFields()->getAllLayouts();

        foreach ($fieldLayouts as $fieldLayout) {
            if ($providerHandle !== null && $fieldLayout->provider?->getHandle() !== $providerHandle) {
                continue;
            }

            $layoutField = $fieldLayout->getFieldByHandle($fieldHandle);
            if (!$layoutField instanceof EagerLoadingFieldInterface) {
                continue;
            }

            if ($field !== null && $field->id !== $layoutField->id) {
                return false;
            }

            $field = $layoutField;
        }

        return $field;
    }

    /**
     * Return true if the special field can be aliased when eager-loading.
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
     */
    private function _prepareTransformArguments(array $arguments): array
    {
        if ($arguments === []) {
            return [];
        }

        try {
            $transform = GqlHelper::prepareTransformArguments($arguments);
        } catch (UserError) {
            // Let the field resolver report the error without failing the parent query.
            return [];
        }

        return $transform === [] ? [] : [$transform];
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
                array_filter([$query->$idParam, $arguments[$idParam] ?? null], fn ($predicate): bool => $predicate !== null),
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
     * @param string|null $elementType the type of the elements whose nodes are being traversed, if it's known
     */
    private function _traverseAndBuildPlans(Node $parentNode, EagerLoadPlan $parentPlan, ?FieldInterface $parentField = null, ?Node $wrappingFragment = null, string $context = 'global', ?GqlInlineFragmentInterface $fragmentEntity = null, ?string $elementType = null, bool $resolvingSingle = false): array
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
        $isMutation = ($this->_resolveInfo->operation->operation ?? null) === 'mutation';

        $selections = [];
        $returnType = $this->_resolveInfo->returnType;
        $concreteType = $fragmentEntity instanceof EntryType && !$wrappingFragment && $returnType instanceof ObjectType ? $returnType : null;
        $this->_collectSelections($subNodes, $selections, $concreteType);
        foreach ($selections as $subNode) {
            $nodeName = $subNode->name->value ?? null;

            // If that's a GraphQL field
            if ($subNode instanceof FieldNode) {
                /** @var FieldInterface|null $craftContentField */
                $craftContentField = $this->_eagerLoadableFieldsByContext[$context][$nodeName] ?? null;

                // Resolve the node through the fragment's field layout, so layout handle overrides are eager-loaded
                // and a node never resolves to another field that merely has the same global handle
                $layoutField = null;
                if ($fragmentEntity instanceof FieldLayoutProviderInterface) {
                    $layoutField = $fragmentEntity->getFieldLayout()->getFieldByHandle($nodeName);
                    if ($layoutField instanceof EagerLoadingFieldInterface) {
                        $craftContentField = $layoutField;
                    } elseif ($layoutField !== null || $isMutation) {
                        $craftContentField = null;
                    }
                }

                // Outside the fragment's layout, the eager-loader resolves a handle named like another element type's built-in
                // relation, such as `photo` on entries, through the field layouts
                if ($layoutField === null && isset($this->_getKnownSpecialEagerLoadNodes()[$nodeName]) && !$this->_isBuiltInRelation($nodeName, $elementType)) {
                    $resolvedField = $this->_resolveFieldByLayoutHandle($nodeName, $elementType);
                    if ($resolvedField === false) {
                        continue;
                    }
                    $craftContentField = $resolvedField ?? $craftContentField;
                }

                // Unless it's prefixed for a field in the fragment's layout, a plan named like a special node such as
                // `drafts` loads that node, even if a custom field has the same handle. Nodes the schema leaves out must
                // not filter (or count) anything.
                if (!$layoutField instanceof EagerLoadingFieldInterface && !$this->_isSpecialNodeInSchema($nodeName, $elementType)) {
                    continue;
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

                    if ($possibleTransforms) {
                        $transforms = $this->_prepareTransformArguments($this->_extractTransformDirectiveArguments($subNode));
                        if ($transformableAssetProperty) {
                            $transforms = array_merge($this->_prepareTransformArguments($arguments), $transforms);
                            $arguments = [];
                        }

                        if ($transforms !== []) {
                            $target = $transformableAssetProperty ? $parentPlan : $plan;
                            $target->criteria['withTransforms'] = array_merge($target->criteria['withTransforms'] ?? [], $transforms);
                        }
                    }

                    // If this a custom Craft content field
                    if ($craftContentField) {
                        $arguments = $this->_enforceSchemaArguments($craftContentField, $arguments);
                    }

                    // See if the field was aliased in the query
                    $alias = ($canBeAliased && !(empty($subNode->alias)) && !empty($subNode->alias->value)) ? $subNode->alias->value : null;
                    if ($isMutation && ($canBeAliased || in_array($nodeName, ['parent', 'currentRevision', 'ancestors', 'descendants', 'drafts', 'revisions'], true))) {
                        $alias = self::mutationAlias($subNode);
                    }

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
                            $plan->when = function (Element $element) use ($wrappingFragment): bool {
                                $typeName = $wrappingFragment->typeCondition->name->value;
                                if (preg_match('/^(\w+)Interface$/', StringHelper::removeLeft($typeName, GqlEntityRegistry::getPrefix() ?? ''), $match)) {
                                    return str_ends_with($element->getGqlTypeName(), "_{$match[1]}");
                                }
                                return GqlEntityRegistry::prefixTypeName($element->getGqlTypeName()) === $typeName;
                            };
                        }
                        $options = ArrayHelper::remove($arguments, 'searchTermOptions');
                        if ($options && isset($arguments['search'])) {
                            $options['query'] = ArrayHelper::remove($arguments, 'search');
                            $plan->configureQuery = static function (ElementQueryInterface $query) use ($options): void {
                                $query->search($options);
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

                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $nodeName === self::LOCALIZED_NODENAME ? $parentField : $craftContentField, $wrappingFragment, $traverseContext, null, $this->_nestedElementType($nodeName, $craftContentField, $layoutField, $elementType));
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
                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $gqlFragmentEntity->getFieldContext(), $gqlFragmentEntity, $elementType);

                        $plan->nested = $this->_prefixFragmentPlans($plan->nested, $gqlFragmentEntity, $parentField);
                        // This is to be expected, depending on whether the fragment is targeted towards the field itself instead of its subtypes.
                    } catch (InvalidArgumentException) {
                        $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $context, $fragmentEntity, $elementType);
                    }
                    // If we are not, just expand the fragment and traverse it as if on the same level in the query tree
                } else {
                    // Root-level entry type fragments (`... on news_Entry`) provide their entry type's field layout
                    $typeFragmentEntity = $this->_entryTypeByGqlTypeName($subNode->typeCondition->name->value ?? null);
                    $plan->nested = $this->_traverseAndBuildPlans($subNode, $plan, $parentField, $subNode, $context, $typeFragmentEntity ?? $fragmentEntity, $elementType);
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

        if ($fragmentEntity instanceof EntryType) {
            $plans = $this->_prefixFragmentPlans($plans, $fragmentEntity, $parentField);
        }

        // For each required count
        foreach (array_unique($countedHandles) as $countedHandle) {
            $countPlans = [];

            // Count the elements a selected list of the same field would query, so the count gets the same arguments
            // (including the ones the schema enforces). Counts get their own plans, rather than flagging the list's plan,
            // so the list is still eager-loaded with its own limit, and the count is stored under the field's handle
            // rather than the list's alias, which is where the `_count` field looks for it.
            foreach ($plans as $plan) {
                // Plans from entry type fragments have the entry type's prefix
                if ($plan->handle !== $countedHandle && !str_ends_with((string)$plan->handle, ":$countedHandle")) {
                    continue;
                }

                // Fragments on different types get their own counts. If the field is selected more than once for the
                // same type, prefer the arguments of the selection that isn't aliased.
                $key = $plan->handle . '|' . ($this->_fragmentTypeNamesByPlan[$plan] ?? '');
                if (isset($countPlans[$key]) && $plan->alias !== $plan->handle) {
                    continue;
                }

                $countPlans[$key] = new EagerLoadPlan([
                    'handle' => $plan->handle,
                    'alias' => $plan->handle,
                    'criteria' => $plan->criteria,
                    'count' => true,
                    'when' => $plan->when,
                    'configureQuery' => $plan->configureQuery,
                ]);
            }

            // Count the elements that no selection covers, limited to the elements the schema allows the field to
            // return. (Selections within fragments only cover the fragments' types.)
            $whens = array_map(fn (EagerLoadPlan $plan): ?Closure => $plan->when, array_values($countPlans));
            if (!in_array(null, $whens, true)) {
                array_push($countPlans, ...$this->_countOnlyPlans(
                    $countedHandle,
                    $context,
                    $fragmentEntity,
                    $elementType,
                    $whens === [] ? null : function (Element $element) use ($whens): bool {
                        foreach ($whens as $when) {
                            if ($when($element)) {
                                return false;
                            }
                        }
                        return true;
                    },
                ));
            }

            array_push($plans, ...array_values($countPlans));
        }

        // Ensure each eager-loading plan is limited to fetching elements enabled by the current schema
        $allowedSiteIds = array_map(fn (Site $site): ?int => $site->id, GqlHelper::getAllowedSites());
        $maxResults = $isMutation ? Craft::$app->getConfig()->getGeneral()->maxGraphqlResults : 0;
        $historyPlans = [];
        foreach ($plans as $index => $plan) {
            $plan->siteIds = is_array($plan->siteIds) ? array_intersect($plan->siteIds, $allowedSiteIds) : $allowedSiteIds;
            if (!$isMutation || $plan->count || !$parentNode instanceof FieldNode) {
                continue;
            }

            if ($elementType === Entry::class && in_array($plan->handle, ['parent', 'currentRevision'], true)) {
                if (!$resolvingSingle && ($plan->alias !== $plan->handle || $plan->criteria || $plan->configureQuery)) {
                    unset($plans[$index]);
                    continue;
                }
                if ($plan->handle === 'parent' && GqlHelper::canQueryInactiveElements()) {
                    $plan->criteria += ['status' => null];
                }
            }

            // Let GraphQL combine overlapping fragments for the entry's actual type before loading history.
            if (in_array($plan->handle, ['drafts', 'revisions'], true)) {
                if (isset($historyPlans[$plan->alias])) {
                    unset($plans[$historyPlans[$plan->alias]], $plans[$index]);
                    continue;
                }
                $historyPlans[$plan->alias] = $index;
            }

            $limit = $plan->criteria['limit'] ?? $maxResults;
            if (isset($plan->criteria['limit']) && $limit <= 0) {
                $plan->criteria['id'] = ['and', 1, 2];
            } elseif ($maxResults > 0) {
                $plan->criteria['limit'] = min($limit, $maxResults);
            }

            $orderBy = $plan->criteria['orderBy'] ?? null;
            if (!$orderBy && !empty($plan->criteria['fixedOrder'])) {
                $ids = array_values(array_filter((array)($plan->criteria['id'] ?? []), is_numeric(...)));
                if ($ids === []) {
                    $plan->criteria['id'] = ['and', 1, 2];
                } else {
                    $plan->criteria['orderBy'] = new FixedOrderExpression('elements.id', $ids, Craft::$app->getDb());
                }
            }
            if (is_string($orderBy) && in_array(strtolower(trim($orderBy)), ['rand()', 'random()'], true)) {
                $plan->criteria['orderBy'] = new Expression(Craft::$app->getDb()->getIsMysql() ? 'RAND()' : 'RANDOM()');
            }
        }

        if ($isMutation && $parentNode instanceof FieldNode && ($user = GqlHelper::getSchemaUser())) {
            foreach ($plans as $plan) {
                if (!in_array($plan->handle, ['drafts', 'revisions', 'ancestors', 'children', 'descendants'], true)) {
                    continue;
                }

                $when = $plan->when;
                $sectionPlan = clone $plan;
                $sectionPlan->when = fn (Element $source): bool => $source instanceof Entry
                    && $source->sectionId && (!$when || $when($source));
                $sectionPlan->criteria['editable'] = true;
                $plans[] = $sectionPlan;

                $plan->when = fn (Element $source): bool => (!$when || $when($source))
                    && (!$source instanceof Entry || ($source->fieldId && Craft::$app->getElements()->canView($source, $user)));
            }
        }

        return array_values($plans);
    }

    /**
     * Returns the count-only plans for a `_count` field whose field isn’t selected.
     *
     * When the handle is built into one element type but also resolves to a custom field, elements of that type count
     * the built-in elements, and other elements count the custom field’s elements that the schema allows.
     *
     * @param string|null $elementType The type of the elements the field is counted on, if it's known
     * @return EagerLoadPlan[]
     */
    private function _countOnlyPlans(string $handle, string $context, ?GqlInlineFragmentInterface $fragmentEntity, ?string $elementType, ?Closure $when = null): array
    {
        $criteria = $this->_countedFieldCriteria($handle, $context, $fragmentEntity);
        $builtInFor = $this->_builtInHandleElementType($handle);

        // Within a fragment whose layout has the field, the plan gets the fragment's prefix, so it counts that field
        if (
            $fragmentEntity instanceof FieldLayoutProviderInterface &&
            !str_contains($handle, ':') &&
            $fragmentEntity->getFieldLayout()->getFieldByHandle($handle) instanceof EagerLoadingFieldInterface
        ) {
            $builtInFor = null;
        }

        // Built-in relations the schema doesn't define count nothing. They still get a plan, so `_count` doesn't fall back
        // to a count stored under the element's provider-prefixed handle.
        if ($builtInFor !== null && !$this->_isSpecialNodeInSchema($handle, $builtInFor === ElementInterface::class ? null : $builtInFor)) {
            $nothing = new EagerLoadPlan([
                'handle' => $handle,
                'alias' => $handle,
                'criteria' => ['id' => ['and', 1, 2]],
                'count' => true,
                'when' => $when,
            ]);

            if ($builtInFor === ElementInterface::class || ($elementType !== null && is_a($elementType, $builtInFor, true))) {
                return [$nothing];
            }

            $nothing->when = fn (Element $element): bool => $element instanceof $builtInFor && ($when === null || $when($element));

            return [
                $nothing,
                new EagerLoadPlan([
                    'handle' => $handle,
                    'alias' => $handle,
                    'criteria' => $criteria,
                    'count' => true,
                    'when' => fn (Element $element): bool => !$element instanceof $builtInFor && ($when === null || $when($element)),
                ]),
            ];
        }

        if ($builtInFor === null || $builtInFor === ElementInterface::class || $criteria === []) {
            return [new EagerLoadPlan([
                'handle' => $handle,
                'alias' => $handle,
                'criteria' => $criteria,
                'count' => true,
                'when' => $when,
            ])];
        }

        return [
            new EagerLoadPlan([
                'handle' => $handle,
                'alias' => $handle,
                'count' => true,
                'when' => fn (Element $element): bool => $element instanceof $builtInFor && ($when === null || $when($element)),
            ]),
            new EagerLoadPlan([
                'handle' => $handle,
                'alias' => $handle,
                'criteria' => $criteria,
                'count' => true,
                'when' => fn (Element $element): bool => !$element instanceof $builtInFor && ($when === null || $when($element)),
            ]),
        ];
    }

    /**
     * Returns the element type that resolves a handle itself rather than as a custom field, if any.
     *
     * `ElementInterface` means every element type does, such as for `drafts`.
     *
     * @return class-string<ElementInterface>|null
     */
    private function _builtInHandleElementType(string $handle): ?string
    {
        return match (true) {
            str_contains($handle, ':') => null,
            in_array($handle, ['photo', 'addresses'], true) => User::class,
            in_array($handle, ['author', 'authors'], true) => Entry::class,
            $handle === 'uploader' => Asset::class,
            in_array($handle, ['owner', 'primaryOwner'], true) => NestedElementInterface::class,
            isset($this->_getKnownSpecialEagerLoadNodes()[$handle]) => ElementInterface::class,
            default => null,
        };
    }

    /**
     * Returns the criteria the active schema enforces for the elements a `_count` field counts.
     *
     * The handle is resolved like `craft\base\Element::eagerLoadingMap()` resolves it, through every field layout,
     * so layout handle overrides and provider-prefixed handles get their field's criteria too. If it could resolve to
     * fields with different criteria, nothing is counted.
     */
    private function _countedFieldCriteria(string $handle, string $context, ?GqlInlineFragmentInterface $fragmentEntity): array
    {
        // Within a fragment whose layout has the field, the plan gets the fragment's prefix, so it counts that field
        if ($fragmentEntity instanceof FieldLayoutProviderInterface && !str_contains($handle, ':')) {
            $layoutField = $fragmentEntity->getFieldLayout()->getFieldByHandle($handle);
            if ($layoutField instanceof EagerLoadingFieldInterface) {
                return $this->_argumentManager->prepareArguments($this->_enforceSchemaArguments($layoutField, []));
            }
        }

        return $this->_countedFieldCriteriaByHandle["$context:$handle"] ??= $this->_resolveCountedFieldCriteria($handle, $context);
    }

    /**
     * Resolves the criteria for a `_count` field outside a fragment whose layout has the field.
     */
    private function _resolveCountedFieldCriteria(string $handle, string $context): array
    {
        if (str_contains($handle, ':')) {
            [$providerHandle, $fieldHandle] = explode(':', $handle, 2);
        } else {
            $providerHandle = null;
            $fieldHandle = $handle;
        }

        // Element types resolve their own handles, such as `drafts` or users’ `photo`, before custom fields
        $builtInFor = $this->_builtInHandleElementType($handle);
        $fields = [];
        if ($providerHandle === null && $builtInFor !== ElementInterface::class && isset($this->_eagerLoadableFieldsByContext[$context][$handle])) {
            $fields[] = $this->_eagerLoadableFieldsByContext[$context][$handle];
        }
        $layouts = Craft::$app->getFields()->getAllLayouts();

        // Layouts only know their provider once it has loaded them, so load them the way `eagerLoadingMap()` does
        if ($providerHandle !== null) {
            $elementTypes = [];
            foreach ($layouts as $fieldLayout) {
                if ($fieldLayout->provider === null && is_string($fieldLayout->type) && is_subclass_of($fieldLayout->type, ElementInterface::class)) {
                    $elementTypes[$fieldLayout->type] = true;
                }
            }
            foreach (array_keys($elementTypes) as $elementType) {
                $elementType::fieldLayouts(null);
            }
        }

        foreach ($layouts as $fieldLayout) {
            if ($builtInFor === ElementInterface::class || ($builtInFor !== null && is_string($fieldLayout->type) && is_a($fieldLayout->type, $builtInFor, true))) {
                continue;
            }
            if ($providerHandle === null || $fieldLayout->provider?->getHandle() === $providerHandle) {
                $layoutField = $fieldLayout->getFieldByHandle($fieldHandle);
                if ($layoutField instanceof EagerLoadingFieldInterface) {
                    $fields[] = $layoutField;
                }
            }
        }

        $criteria = null;
        foreach ($fields as $field) {
            $fieldCriteria = $this->_argumentManager->prepareArguments($this->_enforceSchemaArguments($field, []));
            if ($criteria !== null && $fieldCriteria != $criteria) {
                return ['id' => ['and', 1, 2]];
            }
            $criteria = $fieldCriteria;
        }

        // A provider-prefixed handle can only resolve to a custom field
        if ($criteria === null && $providerHandle !== null) {
            return ['id' => ['and', 1, 2]];
        }

        return $criteria ?? [];
    }

    /**
     * Adds the criteria the active schema enforces for a field’s eager-loaded elements to the given arguments.
     */
    private function _enforceSchemaArguments(FieldInterface $field, array $arguments): array
    {
        $additionalArguments = $field->getEagerLoadingGqlConditions();

        // Load additional requirements enforced by schema, enforcing permissions to see content
        if ($additionalArguments === null) {
            // If `false` was returned, make sure nothing is returned by setting a constraint that always fails.
            $arguments = ['id' => ['and', 1, 2]];
        } else {
            if ($field instanceof BaseRelationField) {
                $this->_resolveScopedHandleArguments($field, $arguments, $additionalArguments);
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
        if ($field instanceof EagerLoadingFieldInterface) {
            $arguments = $this->_argumentManager->prepareArguments($arguments);
        }

        return $arguments;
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
     * @param iterable<Node> $nodes
     * @param array<int|string, Node> $selections
     */
    private function _collectSelections(iterable $nodes, array &$selections, ?ObjectType $concreteType): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof FieldNode && !$node instanceof InlineFragmentNode && !$node instanceof FragmentSpreadNode) {
                continue;
            }
            if (isset($node->directives[0])) {
                $variables = $this->_resolveInfo->variableValues;
                $skip = Values::getDirectiveValues(Directive::skipDirective(), $node, $variables);
                $include = Values::getDirectiveValues(Directive::includeDirective(), $node, $variables);
                if (($skip['if'] ?? false) || !($include['if'] ?? true)) {
                    continue;
                }
            }

            $fragment = $node instanceof FragmentSpreadNode ? $this->_fragments[$node->name->value] : $node;
            if (!$fragment instanceof FieldNode && ($concreteType || !$fragment->typeCondition)) {
                if ($concreteType && $fragment->typeCondition && $fragment->typeCondition->name->value !== $concreteType->name) {
                    $schema = $this->_resolveInfo->schema;
                    $condition = $schema->getType($fragment->typeCondition->name->value);
                    if ((!$condition instanceof InterfaceType && !$condition instanceof UnionType) || !$schema->isSubType($condition, $concreteType)) {
                        continue;
                    }
                }
                $this->_collectSelections($fragment->selectionSet->selections, $selections, $concreteType);
            } elseif ($node instanceof FieldNode && $node->selectionSet) {
                $key = $node->alias->value ?? $node->name->value;
                if (($selections[$key] ?? null) instanceof FieldNode && $selections[$key]->selectionSet) {
                    $field = clone $selections[$key];
                    $field->selectionSet = clone $field->selectionSet;
                    $field->selectionSet->selections = $field->selectionSet->selections->merge($node->selectionSet->selections);
                    $selections[$key] = $field;
                } else {
                    $selections[$key] = $node;
                }
            } else {
                $selections[] = $node;
            }
        }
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
                $this->_entryTypesByGqlTypeName[GqlEntityRegistry::prefixTypeName(Entry::gqlTypeName($entryType))] = $entryType;
            }
        }
        return $this->_entryTypesByGqlTypeName[$name] ?? null;
    }
}
