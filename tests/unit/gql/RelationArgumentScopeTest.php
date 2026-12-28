<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Entries;
use craft\gql\ArgumentManager;
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\test\TestCase;
use RuntimeException;

/**
 * Tests that `relatedToEntries` criteria only match entries the active schema can read.
 */
class RelationArgumentScopeTest extends TestCase
{
    private EntryType $entryType;
    private Entries $field;
    private Entries $otherField;
    private Section $articles;
    private Section $secret;
    private Entry $article;
    private Entry $secretEntry;

    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getGql()->flushCaches();
        Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = false;

        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $this->field = new Entries([
            'name' => 'Relation Scope Test Field',
            'handle' => 'relationScopeTestField',
        ]);
        if (!Craft::$app->getFields()->saveField($this->field)) {
            throw new RuntimeException('Could not save field.');
        }

        // A relation field that the entry type’s field layout doesn’t have
        $this->otherField = new Entries([
            'name' => 'Relation Scope Test Other Field',
            'handle' => 'relationScopeTestOtherField',
        ]);
        if (!Craft::$app->getFields()->saveField($this->otherField)) {
            throw new RuntimeException('Could not save field.');
        }

        $this->entryType = new EntryType();
        $this->entryType->name = 'Relation Scope Test Type';
        $this->entryType->handle = 'relationScopeTestType';
        $this->entryType->hasTitleField = true;
        $fieldLayout = new FieldLayout(['type' => Entry::class]);
        $tab = new FieldLayoutTab(['name' => 'Content']);
        $tab->setLayout($fieldLayout);
        $tab->setElements([new EntryTitleField(), new CustomField($this->field)]);
        $fieldLayout->setTabs([$tab]);
        $this->entryType->setFieldLayout($fieldLayout);
        if (!Craft::$app->getEntries()->saveEntryType($this->entryType)) {
            throw new RuntimeException('Could not save entry type.');
        }

        $this->articles = $this->_makeSection('relationScopeTestArticles', $siteId);
        $this->secret = $this->_makeSection('relationScopeTestSecret', $siteId);

        $this->article = $this->_makeEntry($this->articles, 'Article', $siteId);
        $this->secretEntry = $this->_makeEntry($this->secret, 'Secret', $siteId);

        Db::insert(Table::RELATIONS, [
            'fieldId' => $this->field->id,
            'sourceId' => $this->article->id,
            'targetId' => $this->secretEntry->id,
            'sortOrder' => 1,
        ]);
    }

    protected function _after(): void
    {
        Craft::$app->getEntries()->deleteSection($this->articles);
        Craft::$app->getEntries()->deleteSection($this->secret);
        Craft::$app->getEntries()->deleteEntryType($this->entryType);
        Craft::$app->getFields()->deleteField($this->field);
        Craft::$app->getFields()->deleteField($this->otherField);

        parent::_after();
    }

    public function testCriteriaMatchReadableEntries(): void
    {
        self::assertSame([$this->article->id], $this->_queryArticlesRelatedToSecret([
            "sections.{$this->articles->uid}:read",
            "sections.{$this->secret->uid}:read",
        ]));
    }

    public function testCriteriaIgnoreEntriesOutsideTheSchema(): void
    {
        self::assertSame([], $this->_queryArticlesRelatedToSecret([
            "sections.{$this->articles->uid}:read",
        ]));
    }

    /**
     * Tests that arguments GraphQL can’t validate are refused. The entry type defines the field, but the entry
     * interface it’s selected on doesn’t.
     */
    #[DataProvider('unvalidatedArgumentsProvider')]
    public function testUnvalidatedArgumentsAreRefused(string $selection): void
    {
        $response = $this->_queryArticles($selection);

        self::assertArrayNotHasKey('data', $response);
        self::assertStringContainsString('can’t have arguments', (string) ($response['errors'][0]['message'] ?? ''));
    }

    public static function unvalidatedArgumentsProvider(): array
    {
        return [
            'on a field the type doesn’t define' => [
                'relationScopeTestField(relatedToEntries: { a: { andWhere: "not valid SQL (" } }) { id }',
            ],
            'within a field the type doesn’t define' => [
                'relationScopeTestField { children(andWhere: "not valid SQL (") { id } }',
            ],
            // `prev` isn’t eager-loaded, so the fields within it get a condition builder of their own
            'within a field that isn’t eager-loaded' => [
                'prev { relationScopeTestField { children(andWhere: "not valid SQL (") { id } } }',
            ],
        ];
    }

    public function testFieldsOutsideTheTypeStillResolveWithoutArguments(): void
    {
        $response = $this->_queryArticles('relationScopeTestField { id }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            ['id' => $this->article->id, 'relationScopeTestField' => [['id' => $this->secretEntry->id]]],
        ], $response['data']['entries']);
    }

    /**
     * Tests that fields an object type doesn’t define are still skipped, along with the fields within them. The
     * schema can’t read any volumes, so its `Query` type doesn’t define `assets`.
     */
    public function testFieldsThatObjectTypesDontDefineAreSkipped(): void
    {
        $response = $this->_queryArticles('title', 'assets(limit: 1) { url(width: 100) }');

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertSame(['entries'], array_keys($response['data']));
    }

    /**
     * Tests that arguments on a field an object type doesn’t define never reach a query. GraphQL doesn’t resolve
     * the field, so its arguments aren’t refused, but eager loading still finds the field by its handle.
     *
     * The criteria are in an object rather than a list, as GraphQL throws a `TypeError` for a list whose type it
     * doesn’t know.
     */
    public function testArgumentsOnFieldsThatObjectTypesDontDefineAreIgnored(): void
    {
        $response = $this->_queryArticles(<<<'GQL'
... on relationScopeTestType_Entry {
  relationScopeTestOtherField(relatedToEntries: { a: { andWhere: "not valid SQL (" } }) {
    children(andWhere: "not valid SQL (") { id }
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([['id' => $this->article->id]], $response['data']['entries']);
    }

    /**
     * Tests that GraphQL validates the arguments of a field selected on a type that defines it, so relation
     * criteria can only have the keys their input type defines.
     */
    #[DataProvider('undefinedCriteriaProvider')]
    public function testCriteriaOnDefinedFieldsAreValidated(string $query, array $variables): void
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, $query, $variables);

        self::assertNull($response['data'] ?? null);
        self::assertStringContainsString('andWhere', (string) ($response['errors'][0]['message'] ?? ''));
    }

    public static function undefinedCriteriaProvider(): array
    {
        return [
            'in the query' => [
                '{ entries { ... on relationScopeTestType_Entry { relationScopeTestField(relatedToEntries: [{ andWhere: "not valid SQL (" }]) { id } } } }',
                [],
            ],
            'in a variable' => [
                'query($criteria: [EntryRelationCriteriaInput]) { entries { ... on relationScopeTestType_Entry { relationScopeTestField(relatedToEntries: $criteria) { id } } } }',
                ['criteria' => [['andWhere' => 'not valid SQL (']]],
            ],
        ];
    }

    public function testArgumentsOnDefinedFieldsStillApply(): void
    {
        $response = $this->_queryArticles(<<<GQL
... on relationScopeTestType_Entry {
  matching: relationScopeTestField(id: {$this->secretEntry->id}) { id }
  other: relationScopeTestField(id: {$this->article->id}) { id }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));
        self::assertEquals([
            ['id' => $this->article->id, 'matching' => [['id' => $this->secretEntry->id]], 'other' => []],
        ], $response['data']['entries']);
    }

    public function testCriteriaCantCallQueryBuilderMethods(): void
    {
        Craft::$app->getGql()->setActiveSchema(new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]));

        // The handler only passes the criteria that the relation's input type defines to the resolver
        $arguments = (new ArgumentManager())->prepareArguments([
            'relatedToEntries' => [['andWhere' => 'not valid SQL (', 'section' => 'relationScopeTestSecret']],
        ]);

        self::assertEquals(['and', ['element' => Entry::find()->sectionId($this->secret->id)->ids()]], $arguments['relatedTo']);
    }

    /**
     * Runs a query for the articles with the given selection, on a schema that can read both sections.
     */
    private function _queryArticles(string $selection, string $rootSelection = ''): array
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => [
                "sections.{$this->articles->uid}:read",
                "sections.{$this->secret->uid}:read",
            ],
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        return Craft::$app->getGql()->executeQuery($schema, "{ entries(section: \"relationScopeTestArticles\") { id $selection } $rootSelection }");
    }

    /**
     * @param string[] $scope
     * @return int[]
     */
    private function _queryArticlesRelatedToSecret(array $scope): array
    {
        $schema = new GqlSchema([
            'name' => 'Relation Scope Test Schema',
            'scope' => $scope,
        ]);

        Craft::$app->getGql()->setActiveSchema($schema);

        $response = Craft::$app->getGql()->executeQuery($schema, <<<GQL
{
  entries(section: "relationScopeTestArticles", relatedToEntries: [{ section: "relationScopeTestSecret" }]) {
    id
  }
}
GQL);

        self::assertArrayNotHasKey('errors', $response, json_encode($response['errors'] ?? []));

        return array_map(fn (array $entry): int => (int)$entry['id'], $response['data']['entries']);
    }

    private function _makeSection(string $handle, int $siteId): Section
    {
        $section = new Section();
        $section->name = $handle;
        $section->handle = $handle;
        $section->type = Section::TYPE_CHANNEL;
        $section->enableVersioning = false;
        $section->propagationMethod = PropagationMethod::All;
        $section->setEntryTypes([$this->entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $siteId,
                'enabledByDefault' => true,
                'hasUrls' => false,
            ]),
        ]);

        if (!Craft::$app->getEntries()->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    private function _makeEntry(Section $section, string $title, int $siteId): Entry
    {
        $entry = new Entry();
        $entry->sectionId = $section->id;
        $entry->typeId = $this->entryType->id;
        $entry->title = $title;
        $entry->siteId = $siteId;

        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new RuntimeException("Could not save entry \"$title\".");
        }

        return $entry;
    }
}
