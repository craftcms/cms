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
use craft\db\Table;
use craft\elements\Address as AddressElement;
use craft\elements\Asset as AssetElement;
use craft\elements\Category as CategoryElement;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry as EntryElement;
use craft\elements\GlobalSet as GlobalSetElement;
use craft\elements\Tag as TagElement;
use craft\elements\User as UserElement;
use craft\enums\PropagationMethod;
use craft\errors\GqlException;
use craft\gql\ArgumentManager;
use craft\gql\base\ElementResolver;
use craft\gql\resolvers\elements\Address as AddressResolver;
use craft\gql\resolvers\elements\Asset as AssetResolver;
use craft\gql\resolvers\elements\Category as CategoryResolver;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\gql\resolvers\elements\GlobalSet as GlobalSetResolver;
use craft\gql\resolvers\elements\Tag as TagResolver;
use craft\gql\resolvers\elements\User as UserResolver;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\records\CategoryGroup;
use craft\records\Element;
use craft\records\EntryType;
use craft\records\GlobalSet;
use craft\records\Section;
use craft\records\Structure;
use craft\records\TagGroup;
use craft\records\UserGroup;
use craft\records\Volume;
use craft\services\Entries;
use craft\test\TestCase;
use ReflectionClass;
use ReflectionMethod;
use UnitTester;
use yii\db\Query as YiiQuery;

class PrepareQueryTest extends TestCase
{
    protected UnitTester $tester;

    private Volume $_volume;
    private Structure $_structure;
    private CategoryGroup $_categoryGroup;
    private Section $_section;
    private EntryType $_entryType;
    private Element $_element;
    private GlobalSet $_globalSet;
    private TagGroup $_tagGroup;
    private UserGroup $_userGroup;


    protected function _before(): void
    {
        // Mock the GQL token
        $this->tester->mockMethods(
            Craft::$app,
            'gql',
            [
                'getActiveSchema' => $this->make(GqlSchema::class, [
                    'scope' => [
                        'volumes.' . self::VOLUME_UID . ':read',
                        'categorygroups.' . self::CATEGORY_GROUP_UID . ':read',
                        'sections.' . self::SECTION_UID . ':read',
                        'globalsets.' . self::GLOBAL_SET_UID . ':read',
                        'taggroups.' . self::TAG_GROUP_UID . ':read',
                        'usergroups.' . self::USER_GROUP_UID . ':read',
                    ],
                ]),
            ]
        );

        $this->_setupAssets();
        $this->_setupCategories();
        $this->_setupEntries();
        $this->_setupGlobals();
        $this->_setupTags();
        $this->_setupUsers();
    }

    protected function _after(): void
    {
        $this->_volume->delete();
        $this->_structure->delete();
        $this->_categoryGroup->delete();
        $this->_section->delete();
        $this->_entryType->delete();
        $this->_element->delete();
        $this->_globalSet->delete();
        $this->_tagGroup->delete();
        $this->_userGroup->delete();

        Craft::$app->set('entries', new Entries());
    }

    public const VOLUME_UID = 'volume-uid--------------------------';
    public const CATEGORY_GROUP_UID = 'categoryGroup-uid-------------------';
    public const SECTION_UID = 'section-uid-------------------------';
    public const ENTRY_TYPE_UID = 'entryType-uid-----------------------';
    public const GLOBAL_SET_UID = 'globalSet-uid-----------------------';
    public const TAG_GROUP_UID = 'tagGroup-uid------------------------';
    public const USER_GROUP_UID = 'userGroup-uid-----------------------';

    /**
     * Test relational field query preparation
     *
     * @param class-string $resolverClass The resolver class to test
     * @param array $preparationArguments The arguments to pass to the `prepareQuery` method
     * @param callable $testFunction The test function to determine the result.
     * @param callable|null $testLoader The callable that will set up the test conditions
     */
    #[DataProvider('relationalFieldQueryPreparationProvider')]
    public function testRelationalFieldQueryPreparation(string $resolverClass, array $preparationArguments, callable $testFunction, ?callable $testLoader = null): void
    {
        // Set up the test
        if ($testLoader) {
            $testLoader();
        }

        // Call the `prepareQuery` method.
        $result = call_user_func_array([$resolverClass, 'prepareQuery'], $preparationArguments);

        // Test if results valid
        self::assertTrue($testFunction($result));
    }

    /**
     * Entries from a field that wasn’t eager-loaded are limited to the schema’s sections (or nested entries within
     * them), whatever the arguments are.
     */
    public function testFieldEntriesAreLimitedToSchemaSections(): void
    {
        $section = Craft::$app->getEntries()->getSectionByUid(self::SECTION_UID);
        $result = EntryResolver::prepareQuery((object)['field' => EntryElement::find()], ['fieldId' => 5], 'field');

        self::assertSame('or', $result->where[0]);
        self::assertEquals(['in', 'entries.sectionId', [$section->id]], $result->where[1]);
    }

    /**
     * A field’s nested entries aren’t, as they don’t belong to a section.
     */
    public function testNestedFieldEntriesAreNotLimitedToSchemaSections(): void
    {
        $result = EntryResolver::prepareQuery((object)['field' => EntryElement::find()->fieldId(5)], ['fieldId' => null], 'field');

        self::assertNull($result->where);
    }

    /**
     * Arguments can only set query params, whichever resolver applies them and wherever they came from.
     */
    #[DataProvider('illegalArgumentProvider')]
    public function testArgumentsOnlySetParams(string $resolverClass, string $argument, mixed $value): void
    {
        $this->expectException(GqlException::class);
        $resolverClass::prepareRootQuery([$argument => $value]);
    }

    public static function illegalArgumentProvider(): array
    {
        $arguments = [
            'query builder method' => ['andWhere', '1=0'],
            'query builder method in another case' => ['ANDWHERE', '1=0'],
            'Yii query method' => ['addOrderBy', 'id'],
            'execution method' => ['count', 'id'],
            'element query execution method' => ['ids', 'db'],
            'element query method that isn’t a param' => ['setCachedResult', []],
            'component method' => ['attachBehaviors', ['foo' => ['class' => 'yii\\base\\Behavior']]],
            'behavior method' => ['attach', 'foo'],
            'magic method' => ['__construct', 'foo'],
            'eager-loading param' => ['with', 'foo'],
            'eager-loading method' => ['andWith', 'foo'],
            'unsafe orderBy' => ['orderBy', '(SELECT 1)'],
            'unsafe orderBy in another case' => ['OrderBy', '(SELECT 1)'],
        ];

        $cases = [];

        foreach (self::_elementResolverClasses() as $type => $resolverClass) {
            foreach ($arguments as $name => [$argument, $value]) {
                $cases["$type: $name"] = [$resolverClass, $argument, $value];
            }
        }

        // The name entry queries give `NestedElementQueryTrait::__set()`, which requires a property name and a value
        $cases['entry: method that requires two values'] = [EntryResolver::class, 'nestedTraitSet', 'foo'];

        return $cases;
    }

    /**
     * The illegal arguments are tried on every element resolver in `src/gql/resolvers/elements/`, so make sure that
     * finds the resolvers it’s known to have.
     */
    public function testEveryElementResolverIsFound(): void
    {
        self::assertSame([], array_diff([
            AddressResolver::class,
            AssetResolver::class,
            CategoryResolver::class,
            EntryResolver::class,
            GlobalSetResolver::class,
            TagResolver::class,
            UserResolver::class,
        ], self::_elementResolverClasses()));
    }

    /**
     * Arguments can call an element query’s public methods that return the query, or that don’t declare a return
     * type, unless Yii’s query class has them too or they require more than one value. Most of those are params.
     * This pins the rest, for each core element query:
     *
     * - `limit()`, `offset()` and `orderBy()` are the only methods of Yii’s query class that arguments can call.
     * - `extraFields()` and `toArray()` don’t declare a return type. They come from Yii’s `ArrayableTrait`, and are
     *   harmless, as they only read the query.
     *
     * If a new method shows up here, decide whether arguments should be able to call it before adding it to the list.
     *
     * @param class-string<ElementInterface> $elementType
     * @param string[] $expectedUntypedMethods The methods without a return type that arguments can call
     */
    #[DataProvider('elementTypeProvider')]
    public function testArgumentsOnlyCallKnownMethods(string $elementType, array $expectedUntypedMethods): void
    {
        $query = $elementType::find();
        $paramName = new ReflectionMethod(ElementResolver::class, 'paramName');
        $yiiMethods = [];
        $untypedMethods = [];

        foreach ((new ReflectionClass($query))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $paramName->invoke(null, $query, $method->getName());

            if ($name === null) {
                continue;
            }

            if (method_exists(YiiQuery::class, $name)) {
                $yiiMethods[] = $name;
            } elseif (!$method->hasReturnType()) {
                $untypedMethods[] = $name;
            }
        }

        sort($yiiMethods);
        sort($untypedMethods);

        self::assertSame(['limit', 'offset', 'orderBy'], $yiiMethods);
        self::assertSame($expectedUntypedMethods, $untypedMethods);
    }

    public static function elementTypeProvider(): array
    {
        return [
            'address' => [AddressElement::class, ['extraFields', 'toArray']],
            'asset' => [AssetElement::class, ['extraFields', 'toArray']],
            'category' => [CategoryElement::class, ['extraFields', 'toArray']],
            'content block' => [ContentBlockElement::class, ['extraFields', 'toArray']],
            'entry' => [EntryElement::class, ['extraFields', 'toArray']],
            'global set' => [GlobalSetElement::class, ['extraFields', 'toArray']],
            'tag' => [TagElement::class, ['extraFields', 'toArray']],
            'user' => [UserElement::class, ['extraFields', 'toArray']],
        ];
    }

    /**
     * Relation arguments only pass their resolver the criteria that their input type defines. A resolver would refuse
     * `andWhere` rather than ignore it, and without either check the query would fail.
     */
    #[DataProvider('relationArgumentProvider')]
    public function testRelationCriteriaOnlySetParams(string $argument): void
    {
        $arguments = (new ArgumentManager())->prepareArguments([
            $argument => [['andWhere' => 'not valid SQL (', 'limit' => 1]],
        ]);

        self::assertArrayNotHasKey($argument, $arguments);
        self::assertSame('and', $arguments['relatedTo'][0]);
        self::assertIsArray($arguments['relatedTo'][1]['element']);
    }

    public static function relationArgumentProvider(): array
    {
        return [
            ['relatedToAssets'],
            ['relatedToCategories'],
            ['relatedToEntries'],
            ['relatedToTags'],
            ['relatedToUsers'],
        ];
    }

    public static function relationalFieldQueryPreparationProvider(): array
    {
        /**
         * Tests:
         * 1) Eager-loaded field (if applicable)
         * 2) Arguments applied as passed
         * 3) `andWhere` limitation applied
         */

        return [
            // Assets
            [
                AssetResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                AssetResolver::class, [null, ['volumeId' => 2, 'folderId' => 5]], fn ($result): bool => $result->volumeId == 2 && $result->folderId == 5,
            ],
            [
                AssetResolver::class, [null, []], fn ($result): bool => $result->where[0] === 'in' && !empty($result->where[2]),
            ],

            // Category
            [
                CategoryResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                CategoryResolver::class, [null, ['groupId' => 2]], fn ($result): bool => $result->groupId == 2,
            ],
            [
                CategoryResolver::class, [null, []], fn ($result): bool => $result->where[0] === 'in' && !empty($result->where[2]),
            ],

            // Entries
            [
                EntryResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                EntryResolver::class, [null, ['sectionId' => 2, 'typeId' => 5]], fn ($result): bool => $result->sectionId == 2 && $result->typeId == 5,
            ],
            [
                EntryResolver::class, [null, []], function ($result): bool {
                    $section = Craft::$app->getEntries()->getSectionByUid(self::SECTION_UID);
                    return $result->where === ['or', ['in', 'entries.sectionId', [$section->id]]];
                },
            ],

            // Global Sets
            [
                GlobalSetResolver::class, [null, ['handle' => 'foo']], fn ($result): bool => $result->handle == 'foo',
            ],
            [
                GlobalSetResolver::class,
                [null, ['limit' => 1, 'orderBy' => 'dateCreated desc', 'notAParam' => null]],
                fn ($result): bool => $result->limit === 1 && $result->orderBy === ['dateCreated' => SORT_DESC],
            ],
            [
                GlobalSetResolver::class, [null, []], fn ($result): bool => $result->where[0] === 'in' && !empty($result->where[2]),
            ],

            // Tags
            [
                TagResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                TagResolver::class, [null, ['groupId' => 2]], fn ($result): bool => $result->groupId == 2,
            ],
            [
                TagResolver::class, [null, []], fn ($result): bool => $result->where[0] === 'in' && !empty($result->where[2]),
            ],

            // Users
            [
                UserResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                UserResolver::class, [null, []], fn ($result): bool => !empty($result->groupId),
            ],
        ];
    }

    /**
     * Returns the element resolver classes in `src/gql/resolvers/elements/`, indexed by a readable name such as
     * `global set`.
     *
     * Data providers can run before the app is bootstrapped, so the directory is found from a class’s file.
     *
     * @return array<string,string>
     */
    private static function _elementResolverClasses(): array
    {
        $dir = dirname((new ReflectionClass(ElementResolver::class))->getFileName(), 2) . '/resolvers/elements';
        $resolverClasses = [];

        foreach (glob("$dir/*.php") ?: [] as $file) {
            $name = basename($file, '.php');
            $resolverClass = "craft\\gql\\resolvers\\elements\\$name";

            // Resolvers that aren’t for element queries, such as `ContentBlock`, don’t apply arguments
            if (is_subclass_of($resolverClass, ElementResolver::class)) {
                $resolverClasses[strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', $name))] = $resolverClass;
            }
        }

        return $resolverClasses;
    }

    private function _setupAssets(): void
    {
        $this->_volume = new Volume([
            'uid' => self::VOLUME_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
            'fs' => 'fake',
        ]);

        $this->_volume->save();

        $volumesService = Craft::$app->getVolumes();

        $this->tester->mockCraftMethods('volumes', [
            'getVolumeByUid' => function ($uid) use ($volumesService) {
                if ($uid === self::VOLUME_UID) {
                    return new \craft\models\Volume([
                        'id' => $this->_volume->id,
                        'uid' => self::VOLUME_UID,
                        'name' => $this->_volume->name,
                        'handle' => $this->_volume->handle,
                    ]);
                }
                return $volumesService->getVolumeByUid($uid);
            },
        ]);
    }

    private function _setupCategories(): void
    {
        $this->_structure = new Structure();
        $this->_structure->save();

        $this->_categoryGroup = new CategoryGroup([
            'uid' => self::CATEGORY_GROUP_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
            'structureId' => $this->_structure->id,
        ]);

        $this->_categoryGroup->save();

        $categoriesService = Craft::$app->getCategories();

        $this->tester->mockCraftMethods('categories', [
            'getGroupByUid' => function ($uid) use ($categoriesService) {
                if ($uid === self::CATEGORY_GROUP_UID) {
                    return new \craft\models\CategoryGroup([
                        'id' => $this->_categoryGroup->id,
                        'uid' => self::CATEGORY_GROUP_UID,
                        'name' => $this->_categoryGroup->name,
                        'handle' => $this->_categoryGroup->handle,
                        'structureId' => $this->_structure->id,
                    ]);
                }
                return $categoriesService->getGroupByUid($uid);
            },
        ]);
    }

    private function _setupEntries(): void
    {
        $this->_entryType = new EntryType([
            'uid' => self::ENTRY_TYPE_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
            'hasTitleField' => false,
        ]);
        $this->_entryType->save();

        $this->_section = new Section([
            'uid' => self::SECTION_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
            'type' => 'channel',
            'enableVersioning' => true,
            'propagationMethod' => PropagationMethod::All->value,
        ]);
        $this->_section->save();
        Craft::$app->set('entries', new Entries());

        Db::insert(Table::SECTIONS_ENTRYTYPES, [
            'sectionId' => $this->_section->id,
            'typeId' => $this->_entryType->id,
            'sortOrder' => 1,
        ]);
    }

    private function _setupGlobals(): void
    {
        $this->_element = new Element([
            'type' => StringHelper::randomString(),
            'enabled' => true,
            'archived' => false,
        ]);
        $this->_element->save();

        $this->_globalSet = new GlobalSet([
            'uid' => self::GLOBAL_SET_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
            'id' => $this->_element->id,
        ]);
        $this->_globalSet->save();
    }

    private function _setupTags(): void
    {
        $this->_tagGroup = new TagGroup([
            'uid' => self::TAG_GROUP_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
        ]);

        $this->_tagGroup->save();

        $tagsService = Craft::$app->getTags();

        $this->tester->mockCraftMethods('tags', [
            'getTagGroupByUid' => function ($uid) use ($tagsService) {
                if ($uid === self::TAG_GROUP_UID) {
                    return new \craft\models\TagGroup([
                        'id' => $this->_tagGroup->id,
                        'uid' => self::TAG_GROUP_UID,
                        'name' => $this->_tagGroup->name,
                        'handle' => $this->_tagGroup->handle,
                    ]);
                }
                return $tagsService->getTagGroupByUid($uid);
            },
        ]);
    }

    private function _setupUsers(): void
    {
        $this->_userGroup = new UserGroup([
            'uid' => self::USER_GROUP_UID,
            'name' => StringHelper::randomString(),
            'handle' => StringHelper::randomString(),
        ]);

        $this->_userGroup->save();
    }
}
