<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\db\EagerLoadPlan;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\Addresses;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fields\Users;
use craft\gql\ArgumentManager;
use craft\gql\directives\Transform as TransformDirective;
use craft\gql\ElementQueryConditionBuilder;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\GqlSchema;
use craft\models\ImageTransform;
use craft\test\TestCase;
use crafttests\fixtures\GqlSchemasFixture;
use crafttests\fixtures\SectionsFixture;
use crafttests\fixtures\UserFixture;
use crafttests\fixtures\UserGroupsFixture;
use crafttests\fixtures\VolumesFixture;
use Exception;
use GraphQL\Error\Error;
use GraphQL\Error\SyntaxError;
use GraphQL\Language\AST\ArgumentNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Language\Source;
use GraphQL\Language\Visitor;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\FieldArgument;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use GraphQL\Type\Schema;
use UnitTester;
use yii\base\InvalidArgumentException;

class ExtractEagerLoadingParameterTest extends TestCase
{
    protected UnitTester $tester;

    protected function _before(): void
    {
        $gqlService = Craft::$app->getGql();
        $schema = $gqlService->getSchemaById(1000);
        $gqlService->setActiveSchema($schema);

        $this->tester->mockMethods(
            Craft::$app,
            'fields',
            [
                'getAllFields' => [
                    $this->make(Entries::class, [
                        'handle' => 'entryField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => ['sectionId' => [5], 'typeId' => [2]],
                    ]),
                    $this->make(Assets::class, [
                        'handle' => 'assetField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => ['volumeId' => [5, 7]],
                    ]),
                    $this->make(Matrix::class, [
                        'handle' => 'matrixField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Matrix::class, [
                        'handle' => 'previewMatrixField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => ['withProvisionalDrafts' => false],
                    ]),
                    $this->make(Matrix::class, [
                        'handle' => 'blocksField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                        'getGqlFragmentEntityByName' => function (string $fragmentName) {
                            if ($fragmentName !== 'block_Entry') {
                                throw new InvalidArgumentException("Invalid fragment name: $fragmentName");
                            }
                            return $this->make(EntryType::class, [
                                'handle' => 'block',
                                'getFieldLayout' => $this->make(FieldLayout::class, ['getFieldByHandle' => null]),
                            ]);
                        },
                    ]),
                    $this->make(Entries::class, [
                        'handle' => 'entriesInMatrix',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Entries::class, [
                        'handle' => 'linkedEntriesThroughMatrix',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Assets::class, [
                        'handle' => 'image',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Link::class, [
                        'handle' => 'linkField',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Entries::class, [
                        'handle' => 'entry',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => [],
                    ]),
                    $this->make(Assets::class, [
                        'handle' => 'neverAllowed',
                        'context' => 'global',
                        'getEagerLoadingGqlConditions' => null,
                    ]),
                ],
                // Layouts that give fields handles other than their global ones
                'getAllLayouts' => array_map(fn (array $layoutFields) => $this->make(FieldLayout::class, [
                    'provider' => isset($layoutFields['provider']) ? $this->make(EntryType::class, ['handle' => $layoutFields['provider']]) : null,
                    'type' => $layoutFields['type'] ?? Entry::class,
                    'getFieldByHandle' => fn (string $handle) => $layoutFields['fields'][$handle] ?? null,
                ]), [
                    ['provider' => 'rename', 'fields' => [
                        'renamedImages' => $this->make(Assets::class, ['handle' => 'renamedImages', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['volumeId' => [5, 7]]]),
                        'mixed' => $this->make(Assets::class, ['handle' => 'mixed', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['volumeId' => [5, 7]]]),
                    ]],
                    ['provider' => 'other', 'fields' => [
                        'mixed' => $this->make(Entries::class, ['handle' => 'mixed', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [5], 'typeId' => [2]]]),
                    ]],
                    // Only users resolve `photo` before custom fields
                    ['provider' => 'photos', 'fields' => [
                        'photo' => $this->make(Assets::class, ['handle' => 'photo', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['volumeId' => [3]]]),
                    ]],
                    ['type' => User::class, 'fields' => [
                        'photo' => $this->make(Assets::class, ['handle' => 'photo', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['volumeId' => [9]]]),
                        'owner' => $this->make(Entries::class, ['handle' => 'owner', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [5], 'typeId' => [2]]]),
                    ]],
                ]),
            ]
        );
    }

    public function _fixtures(): array
    {
        return [
            'gqlTokens' => [
                'class' => GqlSchemasFixture::class,
            ],
            'volumes' => [
                'class' => VolumesFixture::class,
            ],
            'sections' => [
                'class' => SectionsFixture::class,
            ],
            'userGroups' => [
                'class' => UserGroupsFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
        ];
    }

    protected function _after(): void
    {
    }

    /**
     * Test eager loading parameter extraction from a query string
     *
     * @param string $query The query string
     * @param array $variables Query variables
     * @param array $expectedParameters The expected eager-loading parameters.
     * @param string $returnType The return type of the GQL query
     * @throws SyntaxError
     */
    #[DataProvider('eagerLoadingParameterExtractionProvider')]
    public function testEagerLoadingParameterExtraction(string $query, array $variables, array $expectedParameters, string $returnType): void
    {
        $this->tester->mockMethods(Craft::$app, 'imageTransforms', [
            'getTransformByHandle' => fn (string $handle): ImageTransform => new ImageTransform(['handle' => $handle]),
        ]);

        $documentNode = Parser::parse(new Source($query ?: '', 'GraphQL'));
        $resolveInfo = $this->_buildResolveInfo($documentNode, $variables, $returnType);

        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $resolveInfo,
            'argumentManager' => new ArgumentManager(),
        ]);
        $extractedConditions = $conditionBuilder->extractQueryConditions();

        self::assertEquals($expectedParameters, $extractedConditions);
    }

    /**
     * Test that custom fields named like element attributes such as `drafts` keep behaving like custom fields within
     * Matrix and root entry type fragments, and only the attributes skip the entry type's eager-loading prefix, and
     * that fields in those fragments are resolved by their layout handles.
     *
     * @param string $query The query string
     * @param array $expectedNestedPlans The expected eager-loading plans within the Matrix field
     * @param array|null $expectedPlans The expected top-level eager-loading plans, if the query doesn't select the Matrix field
     * @throws SyntaxError
     * @param bool $canQueryDrafts Whether the schema can query drafts
     */
    #[DataProvider('customFieldsNamedLikeAttributesProvider')]
    public function testCustomFieldsNamedLikeAttributes(string $query, array $expectedNestedPlans, ?array $expectedPlans = null, bool $canQueryDrafts = true): void
    {
        // The `drafts` attribute is only eager-loaded for schemas that can query drafts
        $gqlService = Craft::$app->getGql();
        $gqlService->setActiveSchema(new GqlSchema([
            'scope' => [...$gqlService->getSchemaById(1000)->scope, ...($canQueryDrafts ? ['elements.drafts:read'] : [])],
        ]));

        $draftsField = $this->make(Entries::class, [
            'id' => 101,
            'handle' => 'drafts',
            'context' => 'global',
            'getEagerLoadingGqlConditions' => ['sectionId' => [5]],
        ]);
        $relatedField = $this->make(Entries::class, [
            'id' => 102,
            'handle' => 'related',
            'context' => 'global',
            'getEagerLoadingGqlConditions' => [],
        ]);
        $overriddenField = clone $relatedField;
        $overriddenField->handle = 'drafts';
        $renamedField = clone $relatedField;
        $renamedField->handle = 'relatedItems';
        $layoutFields = [
            'custom' => ['drafts' => $draftsField],
            'override' => ['drafts' => $overriddenField],
            'rename' => ['relatedItems' => $renamedField],
            'collision' => ['blocks' => $this->make(PlainText::class, ['id' => 103, 'handle' => 'blocks', 'context' => 'global'])],
            'link' => ['website' => $this->make(Link::class, ['id' => 106, 'handle' => 'website', 'context' => 'global'])],
            'secret' => [
                'drafts' => $this->make(Entries::class, ['id' => 104, 'handle' => 'drafts', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [9]]]),
                'authors' => $this->make(Entries::class, ['id' => 105, 'handle' => 'authors', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [9]]]),
            ],
            'plain' => [],
            'generated' => [],
        ];
        $entryTypes = array_map(fn (string $handle) => $this->make(EntryType::class, [
            'handle' => $handle,
            'getFieldLayout' => $this->make(FieldLayout::class, [
                'type' => Entry::class,
                'getFieldByHandle' => fn (string $fieldHandle) => $layoutFields[$handle][$fieldHandle] ?? null,
                'getGeneratedFields' => $handle === 'generated' ? [['uid' => 'abc', 'handle' => 'drafts', 'template' => '']] : [],
            ]),
        ]), array_combine(array_keys($layoutFields), array_keys($layoutFields)));

        $this->tester->mockMethods(Craft::$app, 'entries', [
            'getAllEntryTypes' => array_values($entryTypes),
        ]);
        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllLayouts' => array_map(fn (EntryType $entryType): FieldLayout => $entryType->getFieldLayout(), array_values($entryTypes)),
            'getAllFields' => [
                $draftsField,
                $relatedField,
                $this->make(Matrix::class, [
                    'handle' => 'blocks',
                    'context' => 'global',
                    'getEagerLoadingGqlConditions' => [],
                    'getGqlFragmentEntityByName' => fn (string $fragmentName) => $entryTypes[preg_replace('/_Entry$/', '', $fragmentName)]
                        ?? throw new InvalidArgumentException("Invalid fragment name: $fragmentName"),
                ]),
            ],
        ]);

        $documentNode = Parser::parse(new Source($query, 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], 'EntryInterface'),
            'argumentManager' => new ArgumentManager(),
        ]);

        self::assertEquals([
            'with' => $expectedPlans ?? [
                new EagerLoadPlan(['handle' => 'blocks', 'alias' => 'blocks', 'nested' => $expectedNestedPlans, 'siteIds' => []]),
            ],
        ], $conditionBuilder->extractQueryConditions());
    }

    /**
     * Test that relation field arguments naming a volume, section, or entry type narrow the related
     * elements within what the schema allows, rather than being replaced by it.
     *
     * @param string $field The relation field
     * @param string $arguments The field’s arguments
     * @param string $idParam The element query param the arguments resolve to
     * @param array|null $expectedIds The IDs the eager-loading query should be limited to, or `null` if it should find nothing
     * @throws SyntaxError
     */
    #[DataProvider('relationFieldScopingArgumentsProvider')]
    public function testRelationFieldScopingArguments(string $field, string $arguments, string $idParam, ?array $expectedIds): void
    {
        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllFields' => [
                $this->make(Assets::class, [
                    'handle' => 'assets',
                    'context' => 'global',
                    'getEagerLoadingGqlConditions' => ['volumeId' => [1000]],
                ]),
                $this->make(Entries::class, [
                    'handle' => 'entries',
                    'context' => 'global',
                    'getEagerLoadingGqlConditions' => ['sectionId' => [1000], 'typeId' => [1000]],
                ]),
            ],
        ]);

        $documentNode = Parser::parse(new Source("{ entry { $field($arguments) { id }}}", 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], 'EntryInterface'),
            'argumentManager' => new ArgumentManager(),
        ]);
        $plan = $conditionBuilder->extractQueryConditions()['with'][0];

        // Configure the query the way the eager-loader does
        $elementType = ['assets' => Asset::class, 'entries' => Entry::class][$field];
        $query = Craft::configure($elementType::find(), $plan->criteria);

        if ($expectedIds === null) {
            self::assertSame(['and', 1, 2], $query->id);
        } else {
            self::assertNull($query->id);
            self::assertEquals($expectedIds, $query->$idParam);
        }
    }

    /**
     * Test that a Users field’s `group` argument keeps its `and` and `not` operators when the schema limits user groups,
     * since users can belong to several groups.
     *
     * @param string $arguments The field’s arguments
     * @param string[] $expectedUsernames The usernames of the users the eager-loading query should find
     * @param int[] $allowedGroupIds The IDs of the user groups the schema allows
     * @throws SyntaxError
     */
    #[DataProvider('userRelationFieldGroupArgumentsProvider')]
    public function testUserRelationFieldGroupArguments(string $arguments, array $expectedUsernames, array $allowedGroupIds = [1000, 1001]): void
    {
        $usersService = Craft::$app->getUsers();
        $usersService->assignUserToGroups(User::find()->username('user1')->status(null)->one()->id, [1000, 1001]);
        $usersService->assignUserToGroups(User::find()->username('user2')->status(null)->one()->id, [1000]);
        $usersService->assignUserToGroups(User::find()->username('user3')->status(null)->one()->id, [1001]);

        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllFields' => [
                $this->make(Users::class, [
                    'handle' => 'users',
                    'context' => 'global',
                    'getEagerLoadingGqlConditions' => ['groupId' => $allowedGroupIds],
                ]),
            ],
        ]);

        $documentNode = Parser::parse(new Source("{ entry { users($arguments) { id }}}", 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], 'EntryInterface'),
            'argumentManager' => new ArgumentManager(),
        ]);
        $plan = $conditionBuilder->extractQueryConditions()['with'][0];

        $usernames = Craft::configure(User::find()->status(null), $plan->criteria)->orderBy('username')->select('username')->column();
        self::assertSame($expectedUsernames, $usernames);
    }

    /**
     * Test that `_count` counts the elements of every type when the counted field is only selected within a fragment.
     */
    public function testCountsCoverElementsOutsideFragments(): void
    {
        $relatedField = $this->make(Entries::class, [
            'id' => 101,
            'handle' => 'related',
            'context' => 'global',
            'getEagerLoadingGqlConditions' => ['sectionId' => [5]],
        ]);
        $entryTypes = array_map(fn (string $handle) => $this->make(EntryType::class, [
            'handle' => $handle,
            'getFieldLayout' => $this->make(FieldLayout::class, [
                'getFieldByHandle' => fn (string $fieldHandle) => $fieldHandle === 'related' ? $relatedField : null,
                'getGeneratedFields' => [],
            ]),
        ]), ['news' => 'news', 'blog' => 'blog']);

        $this->tester->mockMethods(Craft::$app, 'entries', [
            'getAllEntryTypes' => array_values($entryTypes),
        ]);
        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllFields' => [$relatedField],
            'getAllLayouts' => array_map(fn (EntryType $entryType): \craft\models\FieldLayout => $entryType->getFieldLayout(), array_values($entryTypes)),
        ]);

        $documentNode = Parser::parse(new Source('{ entries { _count(field: "related") ... on news_Entry { related { id } }}}', 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], '[EntryInterface]'),
            'argumentManager' => new ArgumentManager(),
        ]);
        $countPlans = array_filter($conditionBuilder->extractQueryConditions()['with'], fn (EagerLoadPlan $plan): bool => $plan->count);

        foreach (['news_Entry', 'blog_Entry'] as $typeName) {
            $element = $this->make(Entry::class, ['getGqlTypeName' => $typeName]);
            $plans = array_values(array_filter($countPlans, fn (EagerLoadPlan $plan): bool => $plan->when === null || ($plan->when)($element)));
            self::assertCount(1, $plans, "$typeName elements get one count");
            self::assertSame([5], $plans[0]->criteria['sectionId'] ?? null, "$typeName counts are limited by the schema");
        }
    }

    /**
     * Test that fields the type they’re selected on doesn’t define are eager-loaded with the conditions the schema
     * enforces, but without their arguments, as GraphQL doesn’t validate them, and that `_count` doesn’t use them either.
     * Nor does GraphQL validate the fields within them, until a fragment names a type again.
     */
    public function testUndefinedFieldsAreEagerLoadedWithoutArguments(): void
    {
        $query = <<<'GQL'
{
  entries {
    entryField(status: null, relatedToEntries: [{andWhere: "1=1"}]) {
      title
      entryField(limit: 3, relatedToEntries: [{andWhere: "1=1"}]) { title }
      ... on articles_articles_Entry {
        assetField(limit: 4) { title }
      }
      ...nestedAssets
    }
    _count(field: "entryField")
    ... on articles_articles_Entry {
      assetField(limit: 2) { title }
      entryField(trashed: true) { title }
    }
  }
}

fragment nestedAssets on articles_articles_Entry {
  assetField(limit: 5) {
    entryField(limit: 6) { title }
  }
}
GQL;
        $documentNode = Parser::parse(new Source($query, 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], '[EntryInterface]', [
                'EntryInterface' => ['title', '_count'],
                'articles_articles_Entry' => ['title', '_count', 'assetField'],
                // The type of `assetField`
                'Field' => ['title'],
            ]),
            'argumentManager' => new ArgumentManager(),
        ]);
        $plans = $conditionBuilder->extractQueryConditions()['with'];

        $schemaCriteria = ['sectionId' => [5], 'typeId' => [2]];
        self::assertEquals([
            ['entryField', false, $schemaCriteria],
            ['assetField', false, ['limit' => 2, 'volumeId' => [5, 7]]],
            ['entryField', false, $schemaCriteria],
            ['entryField', true, $schemaCriteria],
            ['entryField', true, $schemaCriteria],
        ], array_map(fn (EagerLoadPlan $plan): array => [$plan->handle, $plan->count, $plan->criteria], $plans));

        $summarize = function (array $plans) use (&$summarize): array {
            return array_map(fn (EagerLoadPlan $plan): array => [$plan->handle, $plan->criteria, $summarize($plan->nested)], $plans);
        };
        self::assertEquals([
            ['entryField', $schemaCriteria, []],
            ['assetField', ['limit' => 4, 'volumeId' => [5, 7]], []],
            ['assetField', ['limit' => 5, 'volumeId' => [5, 7]], [
                ['entryField', $schemaCriteria, []],
            ]],
        ], $summarize($plans[0]->nested));
    }

    /**
     * Test that eager-loaded fields only get the arguments they define. Fields that are resolved one element at a time
     * get a condition builder of their own, and GraphQL might not have validated the fields within them.
     */
    public function testEagerLoadedFieldsOnlyGetTheArgumentsTheyDefine(): void
    {
        $documentNode = Parser::parse(new Source('{ entries { children(limit: 2, status: null, trashed: true, elementType: "User") { title } _count(field: {a: "children"}) } }', 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, [], '[EntryInterface]', [
                'EntryInterface' => ['title', '_count', 'children' => ['limit']],
            ]),
            'argumentManager' => new ArgumentManager(),
        ]);

        self::assertEquals(
            [['children', false, ['limit' => 2]]],
            array_map(fn (EagerLoadPlan $plan): array => [$plan->handle, $plan->count, $plan->criteria], $conditionBuilder->extractQueryConditions()['with']),
        );
    }

    /**
     * Test that eager-loaded fields get values of the types their arguments define, in the order they were written, and
     * that a single value for a list argument stays as it was written.
     */
    public function testArgumentsAreCoercedToTheirTypes(): void
    {
        $plans = $this->_plansWithTypedArguments('{ entries { children(slug: "foo, bar", limit: 2) { id } } }');

        self::assertSame(['slug' => 'foo, bar', 'limit' => 2], $plans[0]->criteria);
    }

    /**
     * Test that variables within a list are replaced with their values.
     */
    public function testVariablesWithinListsAreResolved(): void
    {
        $plans = $this->_plansWithTypedArguments('query ($slug: String) { entries { children(slug: ["foo", $slug]) { id } } }', ['slug' => 'bar']);

        self::assertSame(['slug' => ['foo', 'bar']], $plans[0]->criteria);
    }

    /**
     * Test that an argument is left out if its variable has no value, as it is when GraphQL resolves the field.
     */
    public function testArgumentsWhoseVariablesHaveNoValueAreLeftOut(): void
    {
        $plans = $this->_plansWithTypedArguments('query ($slug: [String], $limit: Int) { entries { children(slug: $slug, limit: $limit) { id } } }', ['limit' => 2]);

        self::assertSame(['limit' => 2], $plans[0]->criteria);
    }

    /**
     * Test that values that aren’t of the types that fields and the `@transform` directive define for their arguments
     * are refused.
     */
    #[DataProvider('argumentsOfOtherTypesProvider')]
    public function testArgumentsOfOtherTypesAreRefused(string $query, string $expectedMessage): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->_plansWithTypedArguments($query);
    }

    public static function argumentsOfOtherTypesProvider(): array
    {
        return [
            'object for an integer' => ['{ entries { children(limit: {a: 1}) { id } } }', 'Argument "limit" has invalid value {a: 1}.'],
            'string for an integer' => ['{ entries { children(limit: "2") { id } } }', 'Argument "limit" has invalid value "2".'],
            'string for an integer of the transform directive' => ['{ entries { assetField @transform(width: "wide") { id } } }', 'Argument "width" has invalid value "wide".'],
        ];
    }

    /**
     * Returns the eager-loading plans for a query for entries, whose `children` field defines typed arguments.
     *
     * @return EagerLoadPlan[]
     * @throws SyntaxError
     */
    private function _plansWithTypedArguments(string $query, array $variables = []): array
    {
        $documentNode = Parser::parse(new Source($query, 'GraphQL'));
        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $this->_buildResolveInfo($documentNode, $variables, '[EntryInterface]', [
                'EntryInterface' => ['assetField', 'children' => ['limit' => Type::int(), 'slug' => Type::listOf(Type::string())]],
            ]),
            'argumentManager' => new ArgumentManager(),
        ]);

        return $conditionBuilder->extractQueryConditions()['with'];
    }

    public static function userRelationFieldGroupArgumentsProvider(): array
    {
        return [
            'users in a group' => ['group: "group1"', ['user1', 'user2']],
            'users outside a group' => ['group: ["not", "group2"]', ['user2']],
            'users in both groups' => ['group: ["and", "group1", "group2"]', ['user1']],
            'users in another group' => ['group: "group3"', []],
            'users in a nonexistent group' => ['group: "nonexistent"', []],
            'users in a group when the schema’s groups were deleted' => ['group: "group1"', [], []],
        ];
    }

    public static function relationFieldScopingArgumentsProvider(): array
    {
        return [
            'assets in an allowed volume' => ['assets', 'volume: "testVolume1"', 'volumeId', [1000]],
            'assets in another volume' => ['assets', 'volume: "testVolume4"', 'volumeId', null],
            'assets outside another volume' => ['assets', 'volume: ["not", "testVolume4"]', 'volumeId', [1000]],
            'assets outside the allowed volume' => ['assets', 'volume: ["not", "testVolume1"]', 'volumeId', null],
            'assets in two volumes at once' => ['assets', 'volume: ["and", "testVolume1", "testVolume4"]', 'volumeId', null],
            'entries in an allowed section' => ['entries', 'section: "test1"', 'sectionId', [1000]],
            'entries in another section' => ['entries', 'section: "test2"', 'sectionId', null],
            'entries of another type' => ['entries', 'type: "nonexistent"', 'typeId', null],
        ];
    }

    public static function customFieldsNamedLikeAttributesProvider(): array
    {
        return [
            'aliased custom field' => [
                '{ entry { blocks { ... on custom_Entry { first: drafts(id: 1) { id } second: drafts(id: 2) { id } }}}}',
                [
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'first', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'second', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'aliased custom field in a nested interface fragment' => [
                '{ entry { blocks { ... on custom_Entry { ... on EntryInterface { first: drafts(id: 1) { id } second: drafts(id: 2) { id } } }}}}',
                [
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'first', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'second', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'drafts attribute in an interface fragment beside a custom field elsewhere' => [
                '{ entry { blocks { ... on EntryInterface { drafts { id } }}}}',
                [
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'field with an overridden handle' => [
                '{ entry { blocks { ... on override_Entry { drafts { id } }}}}',
                [
                    new EagerLoadPlan([
                        'handle' => 'override:drafts', 'alias' => 'override:drafts', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'field with an overridden handle in a root fragment' => [
                '{ entry { ... on override_Entry { drafts { id } }}}',
                [],
                [
                    new EagerLoadPlan([
                        'handle' => 'override:drafts', 'alias' => 'override:drafts', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'field with a layout handle that differs from its global handle in a root fragment' => [
                '{ entry { ... on rename_Entry { relatedItems { id } }}}',
                [],
                [
                    new EagerLoadPlan([
                        'handle' => 'rename:relatedItems', 'alias' => 'rename:relatedItems', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'field in a named fragment nested in a root fragment on the same type' => [
                '{ entry { ... on rename_Entry { ...RenameFields }}} fragment RenameFields on rename_Entry { relatedItems { id } }',
                [],
                [
                    new EagerLoadPlan([
                        'handle' => 'rename:relatedItems', 'alias' => 'rename:relatedItems', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'count of a field selected in a root fragment' => [
                '{ entry { _count(field: "drafts") ... on custom_Entry { drafts { id } }}}',
                [],
                [
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'custom:drafts', 'alias' => 'custom:drafts', 'criteria' => ['sectionId' => [5]], 'count' => true, 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'count' => true, 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'count of an attribute selected in fragments on different types' => [
                '{ entry { _count(field: "drafts") ... on plain_Entry { drafts(id: 1) { id } } ... on rename_Entry { drafts(id: 2) { id } }}}',
                [],
                [
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 1, 'sectionId' => [5]], 'count' => true, 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['id' => 2, 'sectionId' => [5]], 'count' => true, 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'criteria' => [], 'count' => true, 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
            'count of a field with a built-in handle in a root fragment' => [
                '{ entry { ... on secret_Entry { _count(field: "drafts") }}}',
                [],
                [new EagerLoadPlan(['handle' => 'secret:drafts', 'alias' => 'secret:drafts', 'count' => true, 'criteria' => ['sectionId' => [9]], 'siteIds' => []])],
            ],
            'count of a field with an entry type’s built-in handle in a root fragment' => [
                '{ entry { ... on secret_Entry { _count(field: "authors") }}}',
                [],
                [new EagerLoadPlan(['handle' => 'secret:authors', 'alias' => 'secret:authors', 'count' => true, 'criteria' => ['sectionId' => [9]], 'siteIds' => []])],
            ],
            // A custom field with the handle doesn't make a schema that can't query drafts eager-load (or count) them
            "drafts attribute beside a custom field elsewhere, for a schema that can't query drafts" => [
                '{ entry { _count(field: "drafts") drafts(title: "x*") { id } }}',
                [],
                [self::countsNothing('drafts')],
                false,
            ],
            "drafts attribute beside a custom field elsewhere in a fragment, for a schema that can't query drafts" => [
                '{ entry { blocks { ... on plain_Entry { _count(field: "drafts") drafts(title: "x*") { id } }}}}',
                [self::countsNothing('drafts')],
                null,
                false,
            ],
            'count of a built-in handle that a global field also has' => [
                '{ entry { _count(field: "drafts") }}',
                [],
                [new EagerLoadPlan(['handle' => 'drafts', 'alias' => 'drafts', 'count' => true, 'siteIds' => []])],
            ],
            'count of a built-in handle in a root fragment' => [
                '{ entry { ... on plain_Entry { _count(field: "authors") }}}',
                [],
                [new EagerLoadPlan(['handle' => 'authors', 'alias' => 'authors', 'count' => true, 'siteIds' => []])],
            ],
            'count of a built-in handle in a Matrix fragment' => [
                '{ entry { blocks { ... on plain_Entry { _count(field: "owner") }}}}',
                [new EagerLoadPlan(['handle' => 'owner', 'alias' => 'owner', 'count' => true, 'siteIds' => []])],
            ],
            'field with a layout handle that matches another field’s global handle in a root fragment' => [
                '{ entry { ... on collision_Entry { blocks }}}',
                [],
                [],
            ],
            'Link field in a root fragment' => [
                '{ entry { ... on link_Entry { website { url } }}}',
                [],
                [],
            ],
            'Link field in a Matrix fragment' => [
                '{ entry { blocks { ... on link_Entry { website { url } }}}}',
                [],
            ],
            'aliased drafts attribute beside a custom field elsewhere' => [
                '{ entry { revisions: drafts { id } }}',
                [],
                [new EagerLoadPlan(['handle' => 'drafts', 'alias' => 'drafts', 'criteria' => ['sectionId' => [5]], 'siteIds' => []])],
            ],
            'generated field' => [
                '{ entry { blocks { ... on generated_Entry { drafts }}}}',
                [],
            ],
            'drafts attribute beside a custom field elsewhere' => [
                '{ entry { blocks { ... on plain_Entry { drafts { id } }}}}',
                [
                    new EagerLoadPlan([
                        'handle' => 'drafts', 'alias' => 'drafts', 'when' => function (): void {
                        }, 'siteIds' => [],
                    ]),
                ],
            ],
        ];
    }

    /**
     * Schema-enforced criteria must take precedence over client-supplied arguments, so that aliases such as `section`
     * or `volume` can’t replace the enforced `sectionId`/`volumeId` when the criteria are applied to the query.
     *
     * @param class-string<ElementInterface> $elementType
     * @throws SyntaxError
     */
    #[DataProvider('enforcedCriteriaOrderProvider')]
    public function testEnforcedCriteriaAreAppliedLast(string $query, string $elementType): void
    {
        $documentNode = Parser::parse(new Source($query, 'GraphQL'));
        $resolveInfo = $this->_buildResolveInfo($documentNode, [], 'EntryInterface');

        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $resolveInfo,
            'argumentManager' => new ArgumentManager(),
        ]);
        $extractedConditions = $conditionBuilder->extractQueryConditions();

        /** @var EagerLoadPlan $plan */
        $plan = $extractedConditions['with'][0];

        // Configure the query the way the eager-loader does. The aliases name sections, types, and volumes the schema
        // doesn’t allow, so it must find nothing.
        $elementQuery = Craft::configure($elementType::find(), $plan->criteria);
        self::assertSame(['and', 1, 2], $elementQuery->id);
    }

    public static function enforcedCriteriaOrderProvider(): array
    {
        return [
            // Allowed ID first, then a section handle that would otherwise replace `sectionId`
            ['{ entry { entryField (sectionId: [5], section: "test2") { title }}}', Entry::class],
            // Same, with the entry type alias
            ['{ entry { entryField (typeId: [2], type: "other", sectionId: [5]) { title }}}', Entry::class],
            // Assets: allowed volume ID first, then a volume handle
            ['{ entry { assetField (volumeId: [5], volume: ["testVolume4"]) { filename }}}', Asset::class],
            // The alias alone
            ['{ entry { entryField (section: "test2") { title }}}', Entry::class],
        ];
    }

    public static function eagerLoadingParameterExtractionProvider(): array
    {
        $complexGql = <<<'GQL'
{
  entries {
    id
    title
    dateCreated
    neverAllowed {
      title
    }    
    ... on articles_articles_Entry {
      matrixField {
        ... on articleBody_quote_BlockType {
          quote
          author
        }
        ... on articleBody_articleSegment_BlockType {
          im: image (volumeId: 2) {
            filename
          }
          text
        }
        ... on articleBody_imageBlock_BlockType {
          im: image (volumeId: 2) {
            filename
          }
          caption
        }
        ... on articleBody_linkedEntries_BlockType {
          entriesInMatrix (id: 80) {
            title
            ... on articles_news_Entry {
                linkedEntriesThroughMatrix (id: 99) {
                    title
                }
            }
          }
        }
      }
      entryField {
        title
      }
      assetField (volumeId: [5, 1]) {
        title
      }
    }
  }
}
GQL;

        $complexResult = [
            'with' => [
                new EagerLoadPlan(['handle' => 'neverAllowed', 'alias' => 'neverAllowed', 'criteria' => ['id' => ['and', 1, 2]], 'siteIds' => []]),
                new EagerLoadPlan([
                    'handle' => 'matrixField', 'alias' => 'matrixField', 'when' => function (): void {
                    }, 'nested' => [
                        new EagerLoadPlan([
                            'handle' => 'image', 'alias' => 'im', 'criteria' => ['volumeId' => 2], 'when' => function (): void {
                            }, 'siteIds' => [],
                        ]),
                        new EagerLoadPlan([
                            'handle' => 'image', 'alias' => 'im', 'criteria' => ['volumeId' => 2], 'when' => function (): void {
                            }, 'siteIds' => [],
                        ]),
                        new EagerLoadPlan([
                            'handle' => 'entriesInMatrix', 'alias' => 'entriesInMatrix', 'criteria' => ['id' => 80], 'when' => function (): void {
                            }, 'nested' => [
                                new EagerLoadPlan([
                                    'handle' => 'linkedEntriesThroughMatrix', 'alias' => 'linkedEntriesThroughMatrix', 'when' => function (): void {
                                    }, 'criteria' => ['id' => 99], 'siteIds' => [],
                                ]),
                            ], 'siteIds' => [],
                        ]),
                    ], 'siteIds' => [],
                ]),
                new EagerLoadPlan([
                    'handle' => 'entryField', 'alias' => 'entryField', 'when' => function (): void {
                    }, 'criteria' => ['sectionId' => [5], 'typeId' => [2]], 'siteIds' => [],
                ]),
                new EagerLoadPlan([
                    'handle' => 'assetField', 'alias' => 'assetField', 'when' => function (): void {
                    }, 'criteria' => ['volumeId' => [5]], 'siteIds' => [],
                ]),
            ],
        ];

        $assetGql = <<<'GQL'
{
    asset @transform(handle: "someHandle") {
        url @transform(handle: "twoHandles")
        width(handle: "threeHandles")
        some: url(height: 800)
        assetField @transform(width: 400, height: 400) {
            url (width: 400)
            width (handle: "whammy")
        }
    }
}
GQL;

        $assetResult = [
            'withTransforms' => [
                'someHandle',
                'twoHandles',
                'threeHandles',
                ['height' => 800],
            ],
            'with' => [
                new EagerLoadPlan([
                    'handle' => 'assetField', 'alias' => 'assetField', 'criteria' => [
                        'withTransforms' => [
                            ['width' => 400, 'height' => 400],
                            ['width' => 400],
                            'whammy',
                        ], 'volumeId' => [5, 7],
                    ], 'siteIds' => [],
                ]),
            ],
        ];

        return [
            [
                '{ user { photo { id }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'photo', 'alias' => 'photo', 'siteIds' => []])]],
                'UserInterface',
            ],
            [
                '{ entry { assetField { localized { id }}}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'assetField', 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []])]],
                'UserInterface',
            ],
            [
                '{ entry { entryField { photo }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'entryField', 'alias' => 'entryField', 'criteria' => ['sectionId' => [5], 'typeId' => [2]], 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ entry { localized { title } alias: localized { title }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'localized', 'alias' => 'localized', 'siteIds' => []]), new EagerLoadPlan(['handle' => 'localized', 'alias' => 'alias', 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ user { ph: photo { id }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'photo', 'alias' => 'photo', 'siteIds' => []])]],
                '[UserInterface]',
            ],
            [
                '{entry { author { ph: photo { id }}}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'author', 'alias' => 'author', 'nested' => [new EagerLoadPlan(['handle' => 'photo', 'alias' => 'photo', 'siteIds' => []])], 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{entry { author { photo { id }}}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'author', 'alias' => 'author', 'nested' => [new EagerLoadPlan(['handle' => 'photo', 'alias' => 'photo', 'siteIds' => []])], 'siteIds' => []])]],

                'EntryInterface',
            ],
            [
                '{ entry { assetField (volumeId: 4) { filename }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'assetField', 'alias' => 'assetField', 'criteria' => ['id' => ['and', 1, 2]], 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ entry { previewMatrixField (withProvisionalDrafts: true) { id }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'previewMatrixField', 'alias' => 'previewMatrixField', 'criteria' => ['withProvisionalDrafts' => false], 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ entry { localized { id }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'localized', 'alias' => 'localized', 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ entry { parent { id }}}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'parent', 'alias' => 'parent', 'siteIds' => []])]],
                'EntryInterface',
            ],
            [
                '{ entries { _count(field: "assetField") assetField { filename }}}',
                [],
                ['with' => [
                    new EagerLoadPlan(['handle' => 'assetField', 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []]),
                    new EagerLoadPlan(['handle' => 'assetField', 'count' => true, 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []]),
                ]],
                '[EntryInterface]',
            ],
            [
                '{ entries { linkField { url entry { title } } aliased: linkField { label } } }',
                [],
                ['with' => []],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "renamedImages") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'renamedImages', 'count' => true, 'alias' => 'renamedImages', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "rename:renamedImages") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'rename:renamedImages', 'count' => true, 'alias' => 'rename:renamedImages', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "photo") }}',
                [],
                // Users count their own photos, and other elements count the custom field's assets
                ['with' => [
                    new EagerLoadPlan(['handle' => 'photo', 'count' => true, 'alias' => 'photo', 'when' => function (): void {
                    }, 'siteIds' => []]),
                    new EagerLoadPlan(['handle' => 'photo', 'count' => true, 'alias' => 'photo', 'criteria' => ['volumeId' => [3]], 'when' => function (): void {
                    }, 'siteIds' => []]),
                ]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "owner") }}',
                [],
                // Nested elements count their owners, and other elements count the custom field's entries
                ['with' => [
                    new EagerLoadPlan(['handle' => 'owner', 'count' => true, 'alias' => 'owner', 'when' => function (): void {
                    }, 'siteIds' => []]),
                    new EagerLoadPlan(['handle' => 'owner', 'count' => true, 'alias' => 'owner', 'criteria' => ['sectionId' => [5], 'typeId' => [2]], 'when' => function (): void {
                    }, 'siteIds' => []]),
                ]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "unknown:renamedImages") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'unknown:renamedImages', 'count' => true, 'alias' => 'unknown:renamedImages', 'criteria' => ['id' => ['and', 1, 2]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "mixed") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'mixed', 'count' => true, 'alias' => 'mixed', 'criteria' => ['id' => ['and', 1, 2]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "assetField") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'assetField', 'count' => true, 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "assetField") foo: assetField { filename }}}',
                [],
                ['with' => [
                    new EagerLoadPlan(['handle' => 'assetField', 'alias' => 'foo', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []]),
                    new EagerLoadPlan(['handle' => 'assetField', 'count' => true, 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []]),
                ]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "entryField") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'entryField', 'count' => true, 'alias' => 'entryField', 'criteria' => ['sectionId' => [5], 'typeId' => [2]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { _count(field: "neverAllowed") }}',
                [],
                ['with' => [new EagerLoadPlan(['handle' => 'neverAllowed', 'count' => true, 'alias' => 'neverAllowed', 'criteria' => ['id' => ['and', 1, 2]], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            [
                '{ entries { assetField { filename }}}',
                [],
                [
                    'with' => [new EagerLoadPlan(['handle' => 'assetField', 'alias' => 'assetField', 'criteria' => ['volumeId' => [5, 7]], 'siteIds' => []])],
                ],
                '[EntryInterface]',
            ],
            [
                'query entries ($childSlug: [String]) {
                    entries  {
                        drafts(orderBy: "desc") {
                            id
                        }
                        children(type: "child", slug: $childSlug) {
                            id
                            title
                            slug
                        }
                    }
                }',
                ['childSlug' => ['slugslug', 'slugger']],
                [
                    // The schema can't query drafts, so `drafts` isn't eager-loaded
                    'with' => [new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'criteria' => ['type' => 'child', 'slug' => ['slugslug', 'slugger']], 'siteIds' => []])],
                ],
                '[EntryInterface]',
            ],
            // Variables within lists (https://github.com/craftcms/cms/issues/21641)
            [
                'query entries ($first: String, $second: String) {
                    entries {
                        children(slug: [$first, "slugger", $second]) {
                            id
                        }
                    }
                }',
                ['first' => 'slugslug', 'second' => 'sluggest'],
                [
                    'with' => [new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'criteria' => ['slug' => ['slugslug', 'slugger', 'sluggest']], 'siteIds' => []])],
                ],
                '[EntryInterface]',
            ],
            [
                'query entries ($first: String, $null: String, $unset: String) {
                    entries {
                        children(slug: [$first, $null, $unset]) {
                            id
                        }
                    }
                }',
                ['first' => 'slugslug', 'null' => null],
                [
                    'with' => [new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'criteria' => ['slug' => ['slugslug', null, null]], 'siteIds' => []])],
                ],
                '[EntryInterface]',
            ],
            [$complexGql, [], $complexResult, 'EntryInterface'],
            [$assetGql, [], $assetResult, 'AssetInterface'],
        ];
    }

    /**
     * Test that the drafts and revisions of nested entries are eager-loaded without an entry type prefix.
     */
    #[DataProvider('nestedDraftsAndRevisionsProvider')]
    public function testNestedDraftsAndRevisions(string $query): void
    {
        // `drafts` and `revisions` are only eager-loaded for schemas that can query them
        $gqlService = Craft::$app->getGql();
        $gqlService->setActiveSchema(new GqlSchema([
            'scope' => [...$gqlService->getSchemaById(1000)->scope, 'elements.drafts:read', 'elements.revisions:read'],
        ]));

        $this->testEagerLoadingParameterExtraction($query, [], [
            'with' => [
                new EagerLoadPlan([
                    'handle' => 'blocksField', 'alias' => 'blocksField', 'nested' => [
                        new EagerLoadPlan([
                            'handle' => 'drafts', 'alias' => 'drafts', 'when' => function (): void {
                            }, 'siteIds' => [],
                        ]),
                        new EagerLoadPlan([
                            'handle' => 'revisions', 'alias' => 'revisions', 'when' => function (): void {
                            }, 'siteIds' => [],
                        ]),
                    ], 'siteIds' => [],
                ]),
            ],
        ], 'EntryInterface');
    }

    public static function nestedDraftsAndRevisionsProvider(): array
    {
        return [
            ['{ entry { blocksField { ... on EntryInterface { drafts { id } revisions { id } }}}}'],
            ['{ entry { blocksField { ... on block_Entry { drafts { id } revisions { id } }}}}'],
        ];
    }

    /**
     * Test that fields queried on a union of entry types, such as a section's entries query, are resolved as entries'
     * fields, so a custom field named like a built-in relation of another element type gets the field's schema scope.
     */
    #[DataProvider('unionOfEntryTypesProvider')]
    public function testUnionOfEntryTypes(Type $memberType): void
    {
        $usersField = $this->make(Users::class, ['id' => 110, 'handle' => 'contacts', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['groupId' => [5]]]);
        $fieldLayout = $this->make(FieldLayout::class, [
            'getFieldByHandle' => fn (string $handle) => $handle === 'addresses' ? $usersField : null,
            'getGeneratedFields' => [],
        ]);
        $fieldLayout->provider = $this->make(EntryType::class, ['handle' => 'news', 'getFieldLayout' => $fieldLayout]);

        $this->tester->mockMethods(Craft::$app, 'entries', [
            'getAllEntryTypes' => [$fieldLayout->provider],
        ]);
        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllLayouts' => [],
            'getAllFields' => [],
        ]);

        // GraphQL doesn’t validate fields selected on a union outside of a fragment, so they don’t get their arguments
        $documentNode = Parser::parse(new Source('{ newsEntries { _count(field: "addresses") addresses(email: "x*") { id }}}', 'GraphQL'));
        $resolveInfo = $this->_buildResolveInfo($documentNode, [], 'EntryInterface');
        $resolveInfo->returnType = Type::listOf(new UnionType(['name' => 'news_SectionEntryUnion', 'types' => [$memberType]]));

        $conditionBuilder = Craft::createObject([
            'class' => ElementQueryConditionBuilder::class,
            'resolveInfo' => $resolveInfo,
            'argumentManager' => new ArgumentManager(),
        ]);

        self::assertEquals([
            'with' => [
                new EagerLoadPlan(['handle' => 'addresses', 'alias' => 'addresses', 'criteria' => ['groupId' => [5]], 'siteIds' => []]),
            ],
        ], $conditionBuilder->extractQueryConditions());
    }

    public static function unionOfEntryTypesProvider(): array
    {
        return [
            'entry type' => [new ObjectType(['name' => 'news_Entry', 'fields' => []])],
            'type implementing the entry interface' => [new ObjectType([
                'name' => 'other_Thing',
                'fields' => [],
                'interfaces' => [new InterfaceType(['name' => 'EntryInterface', 'fields' => []])],
            ])],
        ];
    }

    /**
     * Test that custom fields named like built-in relations of other element types, such as `author` on assets, are
     * still eager-loaded and counted within what the schema allows when the schema can't query users.
     */
    #[DataProvider('customFieldsNamedLikeBuiltInRelationsProvider')]
    public function testCustomFieldsNamedLikeBuiltInRelations(string $query, array $expectedParameters, string $returnType): void
    {
        // The schema can't query users, but it can query the user photo volume
        $gqlService = Craft::$app->getGql();
        $gqlService->setActiveSchema(new GqlSchema([
            'scope' => [...$gqlService->getSchemaById(1001)->scope, 'volumes.' . Craft::$app->getProjectConfig()->get('users.photoVolumeUid') . ':read'],
        ]));

        $this->tester->mockMethods(Craft::$app, 'fields', [
            'getAllLayouts' => [],
            'getAllFields' => [
                $this->make(Entries::class, ['id' => 101, 'handle' => 'author', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [5]]]),
                $this->make(Entries::class, ['id' => 102, 'handle' => 'uploader', 'context' => 'global', 'getEagerLoadingGqlConditions' => ['sectionId' => [5]]]),
                $this->make(Assets::class, ['id' => 103, 'handle' => 'images', 'context' => 'global', 'getEagerLoadingGqlConditions' => []]),
                $this->make(Entries::class, ['id' => 104, 'handle' => 'relatedEntries', 'context' => 'global', 'getEagerLoadingGqlConditions' => []]),
                $this->make(Addresses::class, ['id' => 105, 'handle' => 'contactAddresses', 'context' => 'global', 'getEagerLoadingGqlConditions' => []]),
            ],
        ]);

        $this->testEagerLoadingParameterExtraction($query, [], $expectedParameters, $returnType);
    }

    public static function customFieldsNamedLikeBuiltInRelationsProvider(): array
    {
        // The selected field, and its count
        $plans = fn (string $handle): array => [
            new EagerLoadPlan(['handle' => $handle, 'alias' => $handle, 'criteria' => ['id' => 1, 'sectionId' => [5]], 'siteIds' => []]),
            new EagerLoadPlan(['handle' => $handle, 'alias' => $handle, 'criteria' => ['id' => 1, 'sectionId' => [5]], 'count' => true, 'siteIds' => []]),
        ];

        return [
            'author on assets' => [
                '{ assets { _count(field: "author") author(id: 1) { id }}}',
                ['with' => $plans('author')],
                '[AssetInterface]',
            ],
            'author on related assets' => [
                '{ entries { images { _count(field: "author") author(id: 1) { id }}}}',
                ['with' => [new EagerLoadPlan(['handle' => 'images', 'alias' => 'images', 'nested' => $plans('author'), 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            'author on the children of related assets' => [
                '{ entries { images { children { _count(field: "author") author(id: 1) { id }}}}}',
                ['with' => [new EagerLoadPlan(['handle' => 'images', 'alias' => 'images', 'nested' => [
                    new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'nested' => $plans('author'), 'siteIds' => []]),
                ], 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            'author on addresses' => [
                '{ entries { contactAddresses { _count(field: "author") author(id: 1) { id }}}}',
                ['with' => [new EagerLoadPlan(['handle' => 'contactAddresses', 'alias' => 'contactAddresses', 'nested' => $plans('author'), 'siteIds' => []])]],
                '[EntryInterface]',
            ],
            'uploader on entries' => [
                '{ entries { _count(field: "uploader") uploader(id: 1) { id }}}',
                ['with' => $plans('uploader')],
                '[EntryInterface]',
            ],
            // On the element types that have them, the built-in relations are still left out
            'author on entries' => [
                '{ entries { _count(field: "author") author(id: 1) { id }}}',
                ['with' => [self::countsNothing('author')]],
                '[EntryInterface]',
            ],
            'author on the children of related entries' => [
                '{ assets { relatedEntries { children { _count(field: "author") author(id: 1) { id }}}}}',
                ['with' => [new EagerLoadPlan(['handle' => 'relatedEntries', 'alias' => 'relatedEntries', 'nested' => [
                    new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'nested' => [self::countsNothing('author')], 'siteIds' => []]),
                ], 'siteIds' => []])]],
                '[AssetInterface]',
            ],
            'uploader on user photos' => [
                '{ users { photo { _count(field: "uploader") uploader(id: 1) { id }}}}',
                ['with' => [new EagerLoadPlan(['handle' => 'photo', 'alias' => 'photo', 'nested' => [self::countsNothing('uploader')], 'siteIds' => []])]],
                '[UserInterface]',
            ],
            'uploader on assets' => [
                '{ assets { _count(field: "uploader") uploader(id: 1) { id }}}',
                ['with' => [self::countsNothing('uploader')]],
                '[AssetInterface]',
            ],
        ];
    }

    /**
     * Test that arguments on special nodes that the schema doesn’t define don’t filter the eager-loaded or counted elements.
     */
    #[DataProvider('specialNodesOutsideSchemaProvider')]
    public function testSpecialNodesOutsideSchema(string $query, array $expectedParameters, string $returnType): void
    {
        // Schema 1001 can't query users, drafts, or revisions
        $gqlService = Craft::$app->getGql();
        $gqlService->setActiveSchema($gqlService->getSchemaById(1001));

        $this->testEagerLoadingParameterExtraction($query, [], $expectedParameters, $returnType);
    }

    /**
     * Returns a count plan that matches nothing, as built-in relations the schema doesn't define get.
     */
    private static function countsNothing(string $handle): EagerLoadPlan
    {
        return new EagerLoadPlan(['handle' => $handle, 'alias' => $handle, 'criteria' => ['id' => ['and', 1, 2]], 'count' => true, 'siteIds' => []]);
    }

    public static function specialNodesOutsideSchemaProvider(): array
    {
        return [
            [
                '{ entries { _count(field: "author") authorsCount: _count(field: "authors") author(email: "x*", admin: true) { id }}}',
                ['with' => [self::countsNothing('author'), self::countsNothing('authors')]],
                '[EntryInterface]',
            ],
            [
                '{ assets { _count(field: "uploader") uploader(email: "x*") { id }}}',
                ['with' => [self::countsNothing('uploader')]],
                '[AssetInterface]',
            ],
            [
                '{ entries { _count(field: "drafts") drafts(title: "x*") { id draftCreator(email: "x*") { id }} revisions(title: "x*") { id revisionCreator(email: "x*") { id }} currentRevision(title: "x*") { id }}}',
                ['with' => [self::countsNothing('drafts')]],
                '[EntryInterface]',
            ],
            [
                // `photo` is only defined for schemas that can query the user photo volume
                '{ users { _count(field: "photo") photo(filename: "x*") { id }}}',
                ['with' => [self::countsNothing('photo')]],
                '[UserInterface]',
            ],
            [
                // Special nodes that every schema defines are still eager-loaded and counted
                '{ entries { _count(field: "children") children(title: "x*") { id }}}',
                ['with' => [
                    new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'criteria' => ['title' => 'x*'], 'siteIds' => []]),
                    new EagerLoadPlan(['handle' => 'children', 'alias' => 'children', 'criteria' => ['title' => 'x*'], 'count' => true, 'siteIds' => []]),
                ]],
                '[EntryInterface]',
            ],
        ];
    }

    /**
     * Mock the ResolveInfo variable.
     *
     * @param array<string,array<int|string,string|array<int|string,string|Type>>> $typeFields The fields that GraphQL types define, indexed by type name.
     * @throws Exception
     */
    private function _buildResolveInfo(DocumentNode $documentNode, array $variables, string $returnType, array $typeFields = []): ResolveInfo
    {
        $fragments = [];

        foreach ($documentNode->definitions as $definition) {
            if ($definition->kind === NodeKind::FRAGMENT_DEFINITION) {
                /** @var FragmentDefinitionNode $definition */
                $fragments[$definition->name->value] = $definition;
            }
        }

        $list = false;

        if (preg_match('/\[([a-z_]+)\]/i', $returnType, $matches)) {
            $returnType = $matches[1];
            $list = true;
        }

        // Fields that don’t list their arguments define every argument in the document
        $argumentNames = [];
        Visitor::visit($documentNode, [
            NodeKind::ARGUMENT => function (ArgumentNode $node) use (&$argumentNames): void {
                $argumentNames[$node->name->value] = true;
            },
        ]);
        $argumentNames = array_keys($argumentNames);

        $type = $this->_objectType($returnType, $typeFields, $argumentNames);
        $transformDirective = TransformDirective::create();

        /** @var OperationDefinitionNode|FragmentDefinitionNode $definition */
        $definition = $documentNode->definitions[0];

        return $this->make(ResolveInfo::class, [
            'fragments' => $fragments,
            'fieldNodes' => new \ArrayObject([$definition->selectionSet->selections[0]]),
            'fieldName' => 'mockField',
            'variableValues' => $variables,
            'returnType' => $list ? Type::listOf($type) : $type,
            'schema' => $this->make(Schema::class, [
                'getType' => fn (string $name): ObjectType => $this->_objectType($name, $typeFields, $argumentNames),
                'getDirective' => fn (string $name): ?Directive => $name === 'transform' ? $transformDirective : null,
            ]),
        ]);
    }

    /**
     * @param array<string,array<int|string,string|array<int|string,string|Type>>> $typeFields The fields that GraphQL types define, indexed by type name.
     * A field is either its name, or its name as the key of the arguments it defines. An argument is either its name, or
     * its name as the key of its type. Other types define every field, other fields define every argument in the
     * document, and other arguments accept any value.
     * @param string[] $argumentNames The names of the arguments in the document
     */
    private function _objectType(string $name, array $typeFields, array $argumentNames): ObjectType
    {
        return $this->make(ObjectType::class, [
            'name' => $name,
            'findField' => function (string $fieldName) use ($name, $typeFields, $argumentNames): ?FieldDefinition {
                $fields = $typeFields[$name] ?? null;
                $arguments = $fields[$fieldName] ?? null;

                if ($fields !== null && $arguments === null && !in_array($fieldName, $fields, true)) {
                    return null;
                }

                // A scalar that takes literals as they’re written
                $anything = new CustomScalarType(['name' => 'Anything']);
                $args = [];
                foreach ($arguments ?? $argumentNames as $key => $value) {
                    $args[] = new FieldArgument($value instanceof Type ? ['name' => $key, 'type' => $value] : ['name' => $value, 'type' => $anything]);
                }

                return $this->make(FieldDefinition::class, [
                    'name' => $fieldName,
                    'args' => $args,
                    'getType' => fn (): ObjectType => $this->_objectType('Field', $typeFields, $argumentNames),
                ]);
            },
        ]);
    }
}
