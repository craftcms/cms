<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Asset as AssetElement;
use craft\elements\Category as CategoryElement;
use craft\elements\Entry as EntryElement;
use craft\elements\Tag as TagElement;
use craft\elements\User as UserElement;
use craft\enums\Color;
use craft\gql\base\ObjectType;
use craft\gql\interfaces\elements\Asset as AssetInterface;
use craft\gql\interfaces\elements\Category as CategoryInterface;
use craft\gql\interfaces\elements\Entry as EntryInterface;
use craft\gql\interfaces\elements\Tag as TagInterface;
use craft\gql\interfaces\elements\User as UserInterface;
use craft\gql\queries\Settings as SettingsQuery;
use craft\gql\types\elements\Asset as AssetGqlType;
use craft\gql\types\elements\Category as CategoryGqlType;
use craft\gql\types\elements\Entry as EntryGqlType;
use craft\gql\types\elements\Tag as TagGqlType;
use craft\gql\types\elements\User as UserGqlType;
use craft\gql\types\EntryType as EntryTypeGqlType;
use craft\gql\types\Section as SectionGqlType;
use craft\gql\types\Site as SiteGqlType;
use craft\helpers\Gql as GqlHelper;
use craft\models\CategoryGroup;
use craft\models\EntryType;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Site;
use craft\models\TagGroup;
use craft\models\UserGroup;
use craft\models\Volume;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\UserFixture;
use crafttests\fixtures\UserGroupsFixture;
use GraphQL\Type\Definition\ResolveInfo;
use UnitTester;

class SettingsComponentsTest extends TestCase
{
    protected UnitTester $tester;

    /**
     * @var array<string,object> The original app components that have been mocked, indexed by component ID
     */
    private array $originalComponents = [];

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'assets' => [
                'class' => AssetFixture::class,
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
        // Restore the mocked components before the fixtures are unloaded, as that runs garbage collection
        foreach ($this->originalComponents as $id => $component) {
            Craft::$app->set($id, $component);
        }
        $this->originalComponents = [];

        Craft::$app->getGql()->flushCaches();
    }

    private function mockComponent(string $id, array $params): void
    {
        $this->originalComponents[$id] ??= Craft::$app->get($id);
        $this->tester->mockMethods(Craft::$app, $id, $params);
    }

    /**
     * Test that the settings components are registered alongside the existing element components.
     */
    public function testSchemaComponents(): void
    {
        $this->mockComponent('entries', [
            'getAllSections' => [new Section(['uid' => 'section-uid', 'name' => 'Section', 'type' => Section::TYPE_CHANNEL])],
            'getSectionsByType' => [],
            'getAllEntryTypes' => [new EntryType(['uid' => 'entrytype-uid', 'name' => 'Entry Type'])],
        ]);
        $this->mockComponent('volumes', [
            'getAllVolumes' => [new Volume(['uid' => 'volume-uid', 'name' => 'Volume'])],
        ]);
        $this->mockComponent('userGroups', [
            'getAllGroups' => [new UserGroup(['uid' => 'usergroup-uid', 'name' => 'User Group'])],
        ]);
        $this->mockComponent('categories', [
            'getAllGroups' => [new CategoryGroup(['uid' => 'categorygroup-uid', 'name' => 'Category Group'])],
        ]);
        $this->mockComponent('tags', [
            'getAllTagGroups' => [new TagGroup(['uid' => 'taggroup-uid', 'name' => 'Tag Group'])],
        ]);

        $components = Craft::$app->getGql()->getAllSchemaComponents();
        $queries = array_merge(...array_values($components['queries']));
        $mutations = array_merge(...array_values($components['mutations']));

        foreach (['sites', 'sections', 'entrytypes', 'volumes', 'usergroups', 'categorygroups', 'taggroups'] as $type) {
            self::assertArrayHasKey("settings.$type:read", $queries);
        }

        foreach (array_keys($mutations) as $component) {
            self::assertStringStartsNotWith('settings.', $component);
        }
    }

    /**
     * Test that the settings fields are only available when their component is included in the schema.
     */
    #[DataProvider('conditionalFieldDataProvider')]
    public function testConditionalFields(callable $getFields, string $fieldName, string $component): void
    {
        $gql = Craft::$app->getGql();

        $gql->flushCaches();
        $gql->setActiveSchema(new GqlSchema(['scope' => ['usergroups.everyone:read']]));
        self::assertArrayNotHasKey($fieldName, $getFields());

        $gql->flushCaches();
        $gql->setActiveSchema(new GqlSchema(['scope' => ['usergroups.everyone:read', "$component:read"]]));
        self::assertArrayHasKey($fieldName, $getFields());
    }

    /**
     * Test resolving the settings fields on elements and settings types.
     */
    #[DataProvider('resolverDataProvider')]
    public function testResolvers(string $gqlTypeClass, callable $getSource, string $fieldName, callable $expected): void
    {
        $source = $getSource($this);
        /** @var ObjectType $type */
        $type = $this->make($gqlTypeClass);
        $resolveInfo = $this->make(ResolveInfo::class, ['fieldName' => $fieldName]);

        self::assertSame($expected($source), $type->resolveWithDirectives($source, [], null, $resolveInfo));
    }

    /**
     * Test that a user’s groups are limited to the groups the schema can query users in.
     */
    public function testUserGroupsAreScoped(): void
    {
        $group1 = new UserGroup(['uid' => 'group-1-uid', 'handle' => 'group1']);
        $group2 = new UserGroup(['uid' => 'group-2-uid', 'handle' => 'group2']);
        $user = $this->make(UserElement::class, [
            'getGroups' => [$group1, $group2],
        ]);
        $resolveInfo = $this->make(ResolveInfo::class, ['fieldName' => 'groups']);
        $type = $this->make(UserGqlType::class);
        $gql = Craft::$app->getGql();

        $gql->setActiveSchema(new GqlSchema(['scope' => ['settings.usergroups:read', 'usergroups.group-1-uid:read']]));
        self::assertSame([$group1], $type->resolveWithDirectives($user, [], null, $resolveInfo));

        $gql->setActiveSchema(new GqlSchema(['scope' => ['settings.usergroups:read', 'usergroups.everyone:read']]));
        self::assertSame([$group1, $group2], $type->resolveWithDirectives($user, [], null, $resolveInfo));
    }

    /**
     * Test that a full schema validates and can be queried for the settings fields.
     */
    public function testQueryingSettingsFields(): void
    {
        $gql = Craft::$app->getGql();
        $schema = GqlHelper::createFullAccessSchema();
        $gql->flushCaches();
        $gql->getSchemaDef($schema, true);

        $result = $gql->executeQuery($schema, <<<GQL
{
  entries(section: "test1", limit: 1) {
    ... on EntryInterface {
      site { handle language baseUrl }
      section { handle type entryTypes { handle } }
      type { handle color }
    }
  }
  assets(limit: 1) {
    ... on AssetInterface { volume { handle } }
  }
  users(limit: 1) {
    ... on UserInterface { groups { handle } }
  }
}
GQL, debugMode: true);

        self::assertArrayNotHasKey('errors', $result, json_encode($result['errors'] ?? null));
        self::assertSame('test1', $result['data']['entries'][0]['section']['handle'] ?? null);
        self::assertSame('channel', $result['data']['entries'][0]['section']['type'] ?? null);
        self::assertNotEmpty($result['data']['entries'][0]['section']['entryTypes'] ?? null);
        self::assertNotEmpty($result['data']['entries'][0]['type']['handle'] ?? null);
        self::assertNotEmpty($result['data']['entries'][0]['site']['handle'] ?? null);
        self::assertNotEmpty($result['data']['assets'][0]['volume']['handle'] ?? null);
        self::assertIsArray($result['data']['users'][0]['groups'] ?? null);
    }

    /**
     * Test the top-level settings queries.
     */
    public function testTopLevelQueries(): void
    {
        $gql = Craft::$app->getGql();
        $schema = GqlHelper::createFullAccessSchema();
        // Category and tag groups don't have fixtures, so their components wouldn't be offered
        $schema->scope[] = 'settings.categorygroups:read';
        $schema->scope[] = 'settings.taggroups:read';
        $gql->flushCaches();

        $result = $gql->executeQuery($schema, <<<GQL
{
  sites { handle enabled }
  site(handle: "testSite1") { handle }
  sections(handle: "test1") { handle }
  section(handle: "missing") { handle }
  entryTypes { handle }
  volumes(handle: ["testVolume1", "testVolume2", "testVolume4"]) { handle }
  userGroups(handle: ["group1", "group2"]) { handle }
  userGroup(uid: "usergroup-1000-------------------uid") { handle }
  categoryGroups { handle }
  tagGroups { handle }
}
GQL, debugMode: true);

        self::assertArrayNotHasKey('errors', $result, json_encode($result['errors'] ?? null));
        $data = $result['data'];
        self::assertContains('testSite1', array_column($data['sites'], 'handle'));
        self::assertContainsOnly('bool', array_column($data['sites'], 'enabled'));
        self::assertSame(['handle' => 'testSite1'], $data['site']);
        self::assertSame([['handle' => 'test1']], $data['sections']);
        self::assertNull($data['section']);
        self::assertNotEmpty($data['entryTypes']);
        self::assertSame(['testVolume1', 'testVolume4'], array_column($data['volumes'], 'handle')); // testVolume2 is soft-deleted
        self::assertSame(['group1', 'group2'], array_column($data['userGroups'], 'handle'));
        self::assertSame(['handle' => 'group1'], $data['userGroup']);
        self::assertSame([], $data['categoryGroups']);
        self::assertSame([], $data['tagGroups']);
    }

    /**
     * Test that disabled sites are only returned by the `sites` query if the schema can query elements in them.
     */
    public function testDisabledSitesRequireSiteComponent(): void
    {
        $enabledSite = new Site(['uid' => 'enabled-site-uid', 'handle' => 'enabledSite', 'enabled' => true]);
        $disabledSite = new Site(['uid' => 'disabled-site-uid', 'handle' => 'disabledSite', 'enabled' => false]);
        $this->mockComponent('sites', [
            'getAllSites' => [$enabledSite, $disabledSite],
        ]);
        $gql = Craft::$app->getGql();

        $gql->setActiveSchema(new GqlSchema(['scope' => ['settings.sites:read']]));
        self::assertSame([$enabledSite], SettingsQuery::getQueries()['sites']['resolve'](null, []));

        $gql->setActiveSchema(new GqlSchema(['scope' => ['settings.sites:read', 'sites.disabled-site-uid:read']]));
        self::assertSame([$enabledSite, $disabledSite], SettingsQuery::getQueries()['sites']['resolve'](null, []));
    }

    /**
     * Test that the top-level settings queries are only available when their component is included in the schema.
     */
    public function testTopLevelQueriesRequireComponents(): void
    {
        $gql = Craft::$app->getGql();
        $queryNames = [
            'sites' => ['sites', 'site'],
            'sections' => ['sections', 'section'],
            'entrytypes' => ['entryTypes', 'entryType'],
            'volumes' => ['volumes', 'volume'],
            'usergroups' => ['userGroups', 'userGroup'],
            'categorygroups' => ['categoryGroups', 'categoryGroup'],
            'taggroups' => ['tagGroups', 'tagGroup'],
        ];

        $gql->setActiveSchema(new GqlSchema(['scope' => ['usergroups.everyone:read']]));
        self::assertSame([], SettingsQuery::getQueries());

        foreach ($queryNames as $component => $names) {
            $gql->setActiveSchema(new GqlSchema(['scope' => ["settings.$component:read"]]));
            self::assertSame($names, array_keys(SettingsQuery::getQueries()));
        }
    }

    public static function conditionalFieldDataProvider(): array
    {
        return [
            [fn(): array => EntryInterface::getFieldDefinitions(), 'site', 'settings.sites'],
            [fn(): array => EntryInterface::getFieldDefinitions(), 'section', 'settings.sections'],
            [fn(): array => EntryInterface::getFieldDefinitions(), 'type', 'settings.entrytypes'],
            [fn(): array => AssetInterface::getFieldDefinitions(), 'volume', 'settings.volumes'],
            [fn(): array => UserInterface::getFieldDefinitions(), 'groups', 'settings.usergroups'],
            [fn(): array => CategoryInterface::getFieldDefinitions(), 'group', 'settings.categorygroups'],
            [fn(): array => TagInterface::getFieldDefinitions(), 'group', 'settings.taggroups'],
            [fn(): array => SectionGqlType::getFieldDefinitions(), 'entryTypes', 'settings.entrytypes'],
        ];
    }

    public static function resolverDataProvider(): array
    {
        $section = new Section(['handle' => 'news']);
        $entryType = new EntryType(['handle' => 'article', 'color' => Color::Red]);
        $volume = new Volume(['handle' => 'images']);
        $categoryGroup = new CategoryGroup(['handle' => 'topics']);
        $tagGroup = new TagGroup(['handle' => 'keywords']);
        $site = new Site(['handle' => 'default', 'baseUrl' => 'https://example.test/']);

        return [
            [EntryGqlType::class, fn(self $test) => $test->make(EntryElement::class, ['getSection' => $section]), 'section', fn(): Section => $section],
            [EntryGqlType::class, fn(self $test) => $test->make(EntryElement::class, ['getType' => $entryType]), 'type', fn(): EntryType => $entryType],
            [EntryGqlType::class, fn(self $test) => $test->make(EntryElement::class, ['getSite' => $site]), 'site', fn(): Site => $site],
            [AssetGqlType::class, fn(self $test) => $test->make(AssetElement::class, ['getVolume' => $volume]), 'volume', fn(): Volume => $volume],
            [CategoryGqlType::class, fn(self $test) => $test->make(CategoryElement::class, ['getGroup' => $categoryGroup]), 'group', fn(): CategoryGroup => $categoryGroup],
            [TagGqlType::class, fn(self $test) => $test->make(TagElement::class, ['getGroup' => $tagGroup]), 'group', fn(): TagGroup => $tagGroup],
            [SectionGqlType::class, fn(self $test) => $test->make(Section::class, ['getEntryTypes' => [$entryType]]), 'entryTypes', fn(): array => [$entryType]],
            [SectionGqlType::class, fn(): Section => $section, 'handle', fn(): string => 'news'],
            [EntryTypeGqlType::class, fn(): EntryType => $entryType, 'color', fn(): string => 'red'],
            [SiteGqlType::class, fn(): Site => $site, 'baseUrl', fn(): string => 'https://example.test/'],
            [SiteGqlType::class, fn(): Site => $site, 'enabled', fn(): bool => true],
        ];
    }
}
