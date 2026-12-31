<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\gql\ArgumentManager;
use craft\gql\handlers\RelatedCategories;
use craft\gql\handlers\RelatedTags;
use craft\gql\resolvers\elements\Asset as AssetResolver;
use craft\gql\resolvers\elements\Category as CategoryResolver;
use craft\gql\resolvers\elements\Entry as EntryResolver;
use craft\gql\resolvers\elements\GlobalSet as GlobalSetResolver;
use craft\gql\resolvers\elements\Tag as TagResolver;
use craft\gql\resolvers\elements\User as UserResolver;
use craft\models\GqlSchema;
use craft\records\CategoryGroup;
use craft\records\Element;
use craft\records\EntryType;
use craft\records\GlobalSet;
use craft\records\Structure;
use craft\records\TagGroup;
use craft\records\UserGroup;
use craft\records\Volume;
use craft\services\Entries;
use craft\test\TestCase;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Queries\AssetQuery;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Element\Queries\UserQuery;
use CraftCms\Cms\Gql\Exceptions\GqlException;
use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Resolvers\ElementResolver;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Str;
use CraftCms\Yii2Adapter\Element\Queries\CategoryQuery;
use CraftCms\Yii2Adapter\Element\Queries\GlobalSetQuery;
use CraftCms\Yii2Adapter\Element\Queries\TagQuery;
use Illuminate\Support\Facades\DB;
use UnitTester;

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
        $schema = $this->make(GqlSchema::class, [
            'scope' => [
                'volumes.' . self::VOLUME_UID . ':read',
                'categorygroups.' . self::CATEGORY_GROUP_UID . ':read',
                'sections.' . self::SECTION_UID . ':read',
                'globalsets.' . self::GLOBAL_SET_UID . ':read',
                'taggroups.' . self::TAG_GROUP_UID . ':read',
                'usergroups.' . self::USER_GROUP_UID . ':read',
            ],
        ]);

        // Mock the GQL token on both the Yii2 component and the Laravel container
        $this->tester->mockMethods(
            Craft::$app,
            'gql',
            [
                'getActiveSchema' => $schema,
            ]
        );
        app(Gql::class)->setActiveSchema($schema);

        $this->_setupAssets();
        $this->_setupCategories();
        $this->_setupEntries();
        $this->_setupGlobals();
        $this->_setupTags();
        $this->_setupUsers();
    }

    protected function _after(): void
    {
        app(Gql::class)->setActiveSchema(null);

        $this->_volume->delete();
        $this->_structure->delete();
        $this->_categoryGroup->delete();
        Sections::deleteSection($this->_section);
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
     * @param string $resolverClass The resolver class to test
     * @phpstan-param class-string $resolverClass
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
        $this->assertTrue($testFunction($result));
    }

    /**
     * Arguments can only set query params, whichever resolver applies them and wherever they came from.
     *
     * @phpstan-param class-string $resolverClass
     * @dataProvider elementResolverProvider
     */
    public function testArgumentsOnlySetParams(string $resolverClass): void
    {
        foreach (['whereRaw', 'WhereRaw', 'orderByRaw', 'delete', 'pluck', 'with', 'notAParam'] as $argument) {
            $refused = false;

            try {
                $resolverClass::prepareRootQuery([$argument => 'not valid SQL (']);
            } catch (GqlException) {
                $refused = true;
            }

            $this->assertTrue($refused, "The `$argument` argument wasn’t refused.");
        }
    }

    /**
     * Every element resolver, so a new one is covered as soon as it’s added. Each resolver tries all of the
     * arguments in one test rather than a test per argument, which keeps the suite within Postgres’s connection limit.
     */
    public static function elementResolverProvider(): array
    {
        $cases = [];

        foreach (glob(dirname(__DIR__, 3) . '/legacy/gql/resolvers/elements/*.php') as $path) {
            $type = basename($path, '.php');
            $resolverClass = "craft\\gql\\resolvers\\elements\\$type";

            if (is_subclass_of($resolverClass, ElementResolver::class)) {
                $cases[$type] = [$resolverClass];
            }
        }

        return $cases;
    }

    /**
     * Relation arguments only pass their resolver the criteria that their input type defines. A resolver would refuse
     * `whereRaw` rather than ignore it, and without either check the query would fail.
     *
     * @phpstan-param class-string $handlerClass
     * @dataProvider relationArgumentProvider
     */
    public function testRelationCriteriaOnlySetParams(string $argument, string $handlerClass): void
    {
        $argumentManager = new ArgumentManager();
        $handler = new $handlerClass();
        $handler->setArgumentManager($argumentManager);
        $argumentManager->setHandler($argument, $handler);

        $arguments = $argumentManager->prepareArguments([
            $argument => [['whereRaw' => 'not valid SQL (', 'limit' => 1]],
        ]);

        $this->assertArrayNotHasKey($argument, $arguments);
        $this->assertSame('and', $arguments['relatedTo'][0]);
        $this->assertArrayHasKey('element', $arguments['relatedTo'][1]);
    }

    public static function relationArgumentProvider(): array
    {
        return [
            ['relatedToCategories', RelatedCategories::class],
            ['relatedToTags', RelatedTags::class],
        ];
    }

    public function relationalFieldQueryPreparationProvider(): array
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
                AssetResolver::class, [null, ['volumeId' => 2, 'folderId' => 5]], fn (AssetQuery $result): bool => $result->volumeId == 2 && $result->folderId == 5,
            ],
            [
                AssetResolver::class, [null, []], fn (AssetQuery $result): bool => (
                    $result->getQuery()->wheres[0]['type'] === 'In' &&
                    $result->getQuery()->wheres[0]['column'] === 'assets.volumeId' &&
                    $result->getQuery()->wheres[0]['values'] === []
                ),
            ],

            // Category
            [
                CategoryResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                CategoryResolver::class, [null, ['groupId' => 2]], fn (CategoryQuery $result): bool => $result->groupId == 2,
            ],
            [
                CategoryResolver::class, [null, []], fn (CategoryQuery $result): bool => (
                    $result->getQuery()->wheres[0]['type'] === 'In' &&
                    $result->getQuery()->wheres[0]['column'] === 'categories.groupId'
                ),
            ],

            // Entries
            [
                EntryResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                EntryResolver::class, [null, ['sectionId' => 2, 'typeId' => 5]], fn (EntryQuery $result): bool => $result->sectionId == 2 && $result->typeId == 5,
            ],
            [
                EntryResolver::class, [null, []], function (EntryQuery $result): bool {
                    $section = Sections::getSectionByUid(self::SECTION_UID);
                    return (
                        $result->getQuery()->wheres[0]['type'] === 'Nested' &&
                        $result->getQuery()->wheres[0]['query']->wheres[0]['type'] === 'In' &&
                        $result->getQuery()->wheres[0]['query']->wheres[0]['column'] === 'entries.sectionId' &&
                        $result->getQuery()->wheres[0]['query']->wheres[0]['values'] === [$section->id]
                    );
                },
            ],

            // Global Sets
            [
                GlobalSetResolver::class, [null, ['handle' => 'foo']], fn (GlobalSetQuery $result): bool => $result->handle == 'foo',
            ],
            [
                GlobalSetResolver::class, [null, []], fn (GlobalSetQuery $result): bool => (
                    $result->getQuery()->wheres[0]['type'] === 'In' &&
                    $result->getQuery()->wheres[0]['column'] === 'globalsets.uid'
                ),
            ],

            // Tags
            [
                TagResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                TagResolver::class, [null, ['groupId' => 2]], fn (TagQuery $result): bool => $result->groupId == 2,
            ],
            [
                TagResolver::class, [null, []], fn (TagQuery $result): bool => (
                    $result->getQuery()->wheres[0]['type'] === 'In' &&
                    $result->getQuery()->wheres[0]['column'] === 'tags.groupId'
                ),
            ],

            // Users
            [
                UserResolver::class, [(object)['field' => ['foo', 'bar']], [], 'field'], fn ($result): bool => $result === ['foo', 'bar'],
            ],
            [
                UserResolver::class, [null, []], fn (UserQuery $result): bool => !empty($result->groupId),
            ],
        ];
    }

    private function _setupAssets(): void
    {
        $this->_volume = new Volume([
            'uid' => self::VOLUME_UID,
            'name' => Str::random(),
            'handle' => Str::random(),
            'disk' => 'fake',
        ]);

        $this->_volume->save();

        $volumesService = Craft::$app->getVolumes();

        $this->tester->mockCraftMethods('volumes', [
            'getVolumeByUid' => function ($uid) use ($volumesService) {
                if ($uid === self::VOLUME_UID) {
                    return new \CraftCms\Cms\Asset\Data\Volume([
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
            'name' => Str::random(),
            'handle' => Str::random(),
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
            'name' => Str::random(),
            'handle' => Str::random(),
            'hasTitleField' => false,
        ]);
        $this->_entryType->save();

        $this->_section = new Section([
            'name' => Str::random(),
            'handle' => Str::random(),
            'type' => SectionType::Channel,
            'enableVersioning' => true,
            'propagationMethod' => PropagationMethod::All,
            'uid' => self::SECTION_UID,
            'siteSettings' => [
                1 => new SectionSiteSettings(['siteId' => 1]),
            ],
        ]);
        Sections::saveSection($this->_section, false);
        Craft::$app->set('entries', new Entries());

        DB::table(Table::SECTIONS_ENTRYTYPES)->insert([
            'sectionId' => $this->_section->id,
            'typeId' => $this->_entryType->id,
            'sortOrder' => 1,
        ]);
    }

    private function _setupGlobals(): void
    {
        $this->_element = new Element([
            'type' => Str::random(),
            'enabled' => true,
            'archived' => false,
        ]);
        $this->_element->save();

        $this->_globalSet = new GlobalSet([
            'uid' => self::GLOBAL_SET_UID,
            'name' => Str::random(),
            'handle' => Str::random(),
            'id' => $this->_element->id,
        ]);
        $this->_globalSet->save();
    }

    private function _setupTags(): void
    {
        $this->_tagGroup = new TagGroup([
            'uid' => self::TAG_GROUP_UID,
            'name' => Str::random(),
            'handle' => Str::random(),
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
            'name' => Str::random(),
            'handle' => Str::random(),
        ]);

        $this->_userGroup->save();
    }
}
