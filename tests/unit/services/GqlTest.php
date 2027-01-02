<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Table;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\errors\GqlException;
use craft\events\ExecuteGqlQueryEvent;
use craft\events\RegisterGqlDirectivesEvent;
use craft\events\RegisterGqlMutationsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\fs\Local;
use craft\gql\GqlEntityRegistry;
use craft\gql\interfaces\elements\User as UserInterface;
use craft\gql\TypeLoader;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\CategoryGroup;
use craft\models\EntryType;
use craft\models\GqlSchema;
use craft\models\GqlToken;
use craft\models\Section;
use craft\models\TagGroup;
use craft\models\UserGroup;
use craft\services\Categories;
use craft\services\Entries;
use craft\services\Globals;
use craft\services\Gql;
use craft\services\Tags;
use craft\services\UserGroups;
use craft\services\Volumes;
use craft\test\mockclasses\gql\MockDirective;
use craft\test\mockclasses\gql\MockType;
use craft\test\TestCase;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Schema;
use UnitTester;
use yii\base\Event;
use yii\base\Exception;
use yii\caching\CacheInterface;
use yii\caching\TagDependency;

class GqlTest extends TestCase
{
    protected UnitTester $tester;

    protected function _before(): void
    {
        Craft::$app->getGql()->flushCaches();
        $gql = Craft::$app->getGql();
        $gql->setActiveSchema(new GqlSchema());

        // NO CACHING
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;
    }

    protected function _after(): void
    {
    }

    /**
     * Test getting active schema errors out if none set
     */
    public function testCreatingSchemaFail(): void
    {
        $this->expectExceptionMessage('No schema is active.');
        $this->expectException(GqlException::class);

        $gqlService = Craft::$app->getGql();
        $gqlService->setActiveSchema(null);
        $gqlService->getActiveSchema();
    }

    /**
     * Test schema creation.
     */
    public function testCreatingSchemaSuccess(): void
    {
        $schema = Craft::$app->getGql()->getSchemaDef();
        self::assertInstanceOf(Schema::class, $schema);
    }

    /**
     * Test adding custom queries to schema
     */
    public function testRegisteringQuery(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function (RegisterGqlQueriesEvent $event): void {
            $event->queries['mockQuery'] = [
                'type' => [],
                'args' => [],
                'resolve' => [],
            ];
        });

        $queries = Craft::$app->getGql()->getSchemaDef()->getQueryType()->getFields();
        self::assertArrayHasKey('mockQuery', $queries);
    }

    /**
     * Test adding custom mutations to schema
     */
    public function testRegisteringMutation(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_MUTATIONS, function (RegisterGqlMutationsEvent $event): void {
            $event->mutations['mockMutation'] = [
                'type' => [],
                'args' => [],
                'resolve' => [],
            ];
        });

        $queries = Craft::$app->getGql()->getSchemaDef()->getMutationType()->getFields();
        self::assertArrayHasKey('mockMutation', $queries);
    }

    /**
     * Test schema validation by adding an invalid query.
     */
    public function testValidatingSchema(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function (RegisterGqlQueriesEvent $event): void {
            $event->queries['mockQuery'] = [
                'type' => 'no bueno',
            ];
        });

        $this->expectException(GqlException::class);
        Craft::$app->getGql()->getSchemaDef(null, true);
    }

    public function testEmptyAddressQuery(): void
    {
        $schema = new GqlSchema(['scope' => ['usergroups.solo:read']]);
        $result = Craft::$app->getGql()->executeQuery($schema, '{ address { id } addresses { id } addressCount }');

        self::assertSame(['data' => ['address' => null, 'addresses' => [], 'addressCount' => 0]], $result);
    }

    public function testQueryUserOnSolo(): void
    {
        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Solo;
        try {
            $user = User::find()->admin(true)->one();
            $schema = new GqlSchema(['scope' => ['usergroups.solo:read']]);
            $result = Craft::$app->getGql()->executeQuery($schema, "{ user(id: $user->id) { id } }");

            self::assertSame(['data' => ['user' => ['id' => (string)$user->id]]], $result);
        } finally {
            Craft::$app->edition = $edition;
        }
    }

    /**
     * Test if it's possible to execute a query
     */
    public function testExecuteQuery(): void
    {
        $gql = Craft::$app->getGql();
        $schema = $gql->getPublicSchema();
        $result = $gql->executeQuery($schema, '{ping}');
        self::assertEquals(['data' => ['ping' => 'pong']], $result);
    }

    /**
     * Test query events
     *
     * @throws Exception
     */
    public function testQueryEvents(): void
    {
        $gql = Craft::$app->getGql();
        $schema = $gql->getPublicSchema();

        Event::on(Gql::class, Gql::EVENT_BEFORE_EXECUTE_GQL_QUERY, function (ExecuteGqlQueryEvent $event): void {
            $event->result = ['data' => 'override'];
        });

        $result = $gql->executeQuery($schema, '{ping}');
        self::assertEquals(['data' => 'override'], $result);

        Event::on(Gql::class, Gql::EVENT_AFTER_EXECUTE_GQL_QUERY, function (ExecuteGqlQueryEvent $event): void {
            $event->result = ['data' => 'different override'];
        });

        $result = $gql->executeQuery($schema, '{ping}');
        self::assertEquals(['data' => 'different override'], $result);
    }

    /**
     * Test whether querying fills caches, if caching enabled.
     *
     * @throws \Exception
     */
    public function testQueryingFillsCache(): void
    {
        $cache = [];
        $cacheKey = 'testKey';

        $gql = $this->make(Craft::$app->getGql(), [
            'setCachedResult' => function ($key, $value) use (&$cache, $cacheKey): void {
                $cache[$cacheKey] = $value;
            },
        ]);

        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = true;

        $schema = $gql->getPublicSchema();

        self::assertArrayNotHasKey($cacheKey, $cache);
        $result = $gql->executeQuery($schema, '{ping}');
        self::assertEquals($cache[$cacheKey], $result);
    }

    public function testDisablingIntrospectionRejectsCachedQueries(): void
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $config->enableGraphqlCaching = true;
        $gql = Craft::$app->getGql();
        $schema = $gql->getPublicSchema();
        $query = '{ __schema { queryType { name } } }';

        $result = $gql->executeQuery($schema, $query);
        self::assertSame('Query', $result['data']['__schema']['queryType']['name']);

        $config->enableGraphqlIntrospection = false;
        try {
            $result = $gql->executeQuery($schema, $query);
            self::assertArrayNotHasKey('data', $result);
            self::assertStringContainsString('introspection is not allowed', (string) $result['errors'][0]['message']);
        } finally {
            $config->enableGraphqlIntrospection = true;
        }
    }

    /**
     * Test that results for session schemas are neither read from nor written to the cache
     */
    public function testSessionSchemasArentCached(): void
    {
        $reads = 0;
        $writes = 0;

        $gql = $this->make(Craft::$app->getGql(), [
            'getCachedResult' => function () use (&$reads): null {
                $reads++;
                return null;
            },
            'setCachedResult' => function () use (&$writes): void {
                $writes++;
            },
        ]);

        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = true;

        $schema = clone $gql->getPublicSchema();
        $schema->session = true;
        $gql->executeQuery($schema, '{ping}');
        self::assertSame(0, $reads);
        self::assertSame(0, $writes);

        $schema->session = false;
        $gql->executeQuery($schema, '{ping}');
        self::assertSame(1, $reads);
        self::assertSame(1, $writes);
    }

    /**
     * Test adding custom directives to schema
     */
    public function testRegisteringDirective(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_DIRECTIVES, function (RegisterGqlDirectivesEvent $event): void {
            $event->directives[] = MockDirective::class;
        });

        $directive = Craft::$app->getGql()->getSchemaDef()->getDirective(MockDirective::name());
        self::assertInstanceOf(Directive::class, $directive);
    }

    /**
     * Test adding custom types to schema
     */
    public function testRegisteringType(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function (RegisterGqlTypesEvent $event): void {
            $event->types[] = MockType::class;
        });

        // Simulate it being reference in the schema or being defined by a generator
        MockType::getType();

        $mockType = Craft::$app->getGql()->getSchemaDef()->getType(MockType::getName());
        self::assertInstanceOf(ScalarType::class, $mockType);
    }

    /**
     * Test if flushing works.
     */
    public function testFlushingCaches(): void
    {
        // Generate types by creating the interface.
        UserInterface::getType();
        $typeName = User::GQL_TYPE_NAME;

        self::assertNotFalse(GqlEntityRegistry::getEntity($typeName));
        self::assertInstanceOf(ObjectType::class, TypeLoader::loadType($typeName));

        Craft::$app->getGql()->flushCaches();

        self::assertFalse(GqlEntityRegistry::getEntity($typeName));
        $this->tester->expectThrowable(GqlException::class, function () use ($typeName): void {
            TypeLoader::loadType($typeName);
        });
    }

    /**
     * Test if token affects the schema.
     *
     * @throws GqlException
     * @throws Exception
     */
    public function testTokenAffectSchema(): void
    {
        $gqlService = Craft::$app->getGql();

        $gqlSchema = new GqlSchema(['id' => random_int(1, 1000), 'name' => 'Something', 'scope' => ['usergroups.everyone:read']]);
        $schema = $gqlService->getSchemaDef($gqlSchema);

        $gqlService->flushCaches();

        $gqlSchema = new GqlSchema(['id' => random_int(1, 1000), 'name' => 'Something', 'scope' => ['volumes.someVolume:read']]);
        self::assertNotEquals($schema, $gqlService->getSchemaDef($gqlSchema));
    }

    /**
     * Test if permission list is being generated
     */
    public function testPermissionListGenerated(): void
    {
        $typeA = new EntryType([
            'id' => 1,
            'uid' => 'entryTypeUid',
            'name' => 'Test entry type',
        ]);
        $typeB = new EntryType([
            'id' => 2,
            'uid' => 'entryTypeUid',
            'name' => 'Test entry type',
        ]);

        $sectionA = new Section([
            'id' => 1,
            'uid' => 'sectionUid',
            'name' => 'Test section',
            'type' => 'channel',
            'entryTypes' => [
                $typeA,
            ],
        ]);
        $sectionB = new Section([
            'id' => 2,
            'uid' => 'otherSectionUid',
            'name' => 'Other test section',
            'type' => 'single',
            'entryTypes' => [
                $typeB,
            ],
        ]);

        $entriesService = $this->make(Entries::class, [
            'getAllSections' => [
                $sectionA,
                $sectionB,
            ],
            'getAllEntryTypes' => [
                $typeA,
                $typeB,
            ],
        ]);

        $volumeService = $this->make(Volumes::class, [
            'getAllVolumes' => [
                new Local([
                    'id' => 1,
                    'name' => 'Test volume',
                    'uid' => 'volumeUid',
                ]),
            ],
        ]);

        $globalService = $this->make(Globals::class, [
            'getAllSets' => [
                new GlobalSet([
                    'id' => 1,
                    'name' => 'Test global',
                    'uid' => 'globalUid',
                ]),
            ],
        ]);
        $categoryService = $this->make(Categories::class, [
            'getAllGroups' => [
                new CategoryGroup([
                    'id' => 1,
                    'name' => 'Test category group',
                    'uid' => 'categoryGroupUid',
                ]),
            ],
        ]);
        $tagService = $this->make(Tags::class, [
            'getAllTagGroups' => [
                new TagGroup([
                    'id' => 1,
                    'name' => 'Test tag group',
                    'uid' => 'tagGroupUid',
                ]),
            ],
        ]);

        $userGroupService = $this->make(UserGroups::class, [
            'getAllGroups' => [
                new UserGroup([
                    'id' => 1,
                    'name' => 'Test user group',
                    'uid' => 'userGroupUid',
                ]),
            ],
        ]);

        Craft::$app->set('entries', $entriesService);
        Craft::$app->set('volumes', $volumeService);
        Craft::$app->set('globals', $globalService);
        Craft::$app->set('categories', $categoryService);
        Craft::$app->set('tags', $tagService);
        Craft::$app->set('userGroups', $userGroupService);

        $edition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        $allSchemaComponents = Craft::$app->getGql()->getAllSchemaComponents();

        self::assertNotEmpty($allSchemaComponents);
        self::assertArrayHasKey('queries', $allSchemaComponents);
        self::assertArrayHasKey('mutations', $allSchemaComponents);

        self::assertNotEmpty($allSchemaComponents['queries']['Entries'] ?? []);
        self::assertNotEmpty($allSchemaComponents['queries']['Assets'] ?? []);
        self::assertNotEmpty($allSchemaComponents['queries']['Global Sets'] ?? []);
        self::assertNotEmpty($allSchemaComponents['queries']['Users'] ?? []);
        self::assertNotEmpty($allSchemaComponents['queries']['Categories'] ?? []);
        self::assertNotEmpty($allSchemaComponents['queries']['Tags'] ?? []);

        self::assertNotEmpty($allSchemaComponents['mutations']['Entries'] ?? []);
        self::assertNotEmpty($allSchemaComponents['mutations']['Assets'] ?? []);
        self::assertNotEmpty($allSchemaComponents['mutations']['Global Sets'] ?? []);
        self::assertNotEmpty($allSchemaComponents['mutations']['Categories'] ?? []);
        self::assertNotEmpty($allSchemaComponents['mutations']['Tags'] ?? []);

        Craft::$app->edition = $edition;
    }

    /**
     * Test all sorts of ways to invalidate GraphQL cache.
     */
    public function testInvalidatingCache(): void
    {
        $gql = Craft::$app->getGql();
        $gql->invalidateCaches();

        $cacheKey = 'testKey';
        $cacheValue = ['testValue'];
        $gql->setCachedResult($cacheKey, $cacheValue);

        $schema = new GqlSchema([
            'name' => StringHelper::randomString(15),
            'scope' => [],
        ]);

        self::assertEquals($cacheValue, $gql->getCachedResult($cacheKey));

        // Make sure saving a schema invalidates caches
        $gql->saveSchema($schema);
        self::assertNull($gql->getCachedResult($cacheKey));
        $gql->deleteSchemaById($schema->id);
    }

    public function testCachedResultCollectsCacheInfo(): void
    {
        $gql = Craft::$app->getGql();
        $cache = Craft::$app->getCache();
        $cacheKey = 'testCachedResultCollectsCacheInfo';
        $cacheValue = ['testValue'];
        $this->assertInstanceOf(CacheInterface::class, $cache);

        $cache->set($cacheKey, $cacheValue);
        self::assertNull($gql->getCachedResult($cacheKey));

        $gql->setCachedResult($cacheKey, $cacheValue, new TagDependency([
            'tags' => ['testTag'],
        ]), 60);

        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        $cachedResult = $gql->getCachedResult($cacheKey);
        [$dependency, $duration] = $elements->stopCollectingCacheInfo();

        self::assertSame($cacheValue, $cachedResult);
        self::assertInstanceOf(TagDependency::class, $dependency);
        self::assertContains('testTag', $dependency->tags);
        self::assertContains(Gql::CACHE_TAG, $dependency->tags);
        self::assertNotNull($duration);
        self::assertGreaterThan(0, $duration);
        self::assertLessThanOrEqual(60, $duration);
    }

    /**
     * Test all Gql Token operations.
     *
     * @throws Exception
     */
    public function testTokenOperations(): void
    {
        $gql = Craft::$app->getGql();

        Craft::$app->getDb()->createCommand()
            ->truncateTable(Table::GQLTOKENS)
            ->execute();

        $accessToken = StringHelper::randomString();
        $tokenName = StringHelper::randomString(15);

        $token = new GqlToken([
            'name' => $tokenName,
            'accessToken' => $accessToken,
            'enabled' => true,
        ]);

        $gql->saveToken($token);

        // Test fetching token
        self::assertEquals($gql->getTokenById($token->id)->uid, $token->uid);
        self::assertEquals($gql->getTokenByUid($token->uid)->id, $token->id);
        self::assertEquals($gql->getTokenByAccessToken($token->accessToken)->id, $token->id);
        self::assertEquals($gql->getTokenByName($token->name)->id, $token->id);

        // Test fetching all tokens
        $allSchemas = $gql->getTokens();
        self::assertNotEmpty($allSchemas);

        // Test fetching public schema creates public token
        $publicToken = $gql->getPublicToken();
        self::assertEquals(GqlToken::PUBLIC_TOKEN, $publicToken->accessToken);

        // Test deleting
        $gql->deleteTokenById($token->id);
        self::assertNull($gql->getTokenById($token->id));
    }

    /**
     * Test all Gql Schema operations.
     *
     * @throws Exception
     */
    public function testSchemaOperations(): void
    {
        $gql = Craft::$app->getGql();
        $gql->invalidateCaches();

        $schemaUid = StringHelper::UUID();
        $schema = new GqlSchema([
            'name' => StringHelper::randomString(15),
            'scope' => [],
            'uid' => $schemaUid,
        ]);

        $gql->saveSchema($schema);
        $schemaId = Db::idByUid(Table::GQLSCHEMAS, $schemaUid);

        // Test fetching schema
        self::assertEquals($gql->getSchemaById($schemaId)->uid, $schemaUid);
        self::assertEquals($gql->getSchemaByUid($schemaUid)->id, $schemaId);

        // Test fetching all schemas
        $allSchemas = Craft::$app->getGql()->getSchemas();
        self::assertNotEmpty($allSchemas);

        // Test deleting
        $gql->deleteSchemaById($schemaId);
        self::assertNull($gql->getSchemaById($schemaId));
    }
}
